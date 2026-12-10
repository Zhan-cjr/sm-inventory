<?php

namespace App\Services;

use App\Models\Account;
use App\Models\JournalEntry;
use App\Models\JournalEntryLine;
use App\Models\Transaction;

class AccountingService
{
    private static array $coaIdCache = [];

    /**
     * Resolve COA account IDs by code for an organization using request + 10-min Redis cache.
     * Stores plain [code => id] array (Laravel 13 Cache safe).
     */
    private function getCoaAccountIds(?string $organizationId): array
    {
        if (!$organizationId) {
            return [];
        }

        if (isset(self::$coaIdCache[$organizationId])) {
            return self::$coaIdCache[$organizationId];
        }

        $cacheKey = 'accounting:coa_ids:v1:' . $organizationId;
        $map = \Illuminate\Support\Facades\Cache::remember($cacheKey, 600, function () use ($organizationId) {
            $defaults = [
                '4120' => ['name' => 'Pendapatan Layanan (Service)', 'type' => 'revenue', 'description' => 'Pendapatan dari layanan/PPOB', 'is_active' => true],
                '5130' => ['name' => 'Harga Pokok Layanan/PPOB', 'type' => 'expense', 'description' => 'Harga pokok untuk layanan atau produk digital PPOB', 'is_active' => true],
                '1150' => ['name' => 'Saldo Deposit PPOB', 'type' => 'asset', 'description' => 'Saldo deposit pada provider PPOB (Digiflazz, dll)', 'is_active' => true],
            ];

            $existing = Account::where('organization_id', $organizationId)
                ->whereIn('account_code', ['1110', '4110', '4130', '5110', '1140', '2120', '4120', '5130', '1150'])
                ->pluck('id', 'account_code')
                ->all();

            foreach ($defaults as $code => $attrs) {
                if (!isset($existing[$code])) {
                    $acc = Account::firstOrCreate(
                        ['organization_id' => $organizationId, 'account_code' => $code],
                        $attrs
                    );
                    $existing[$code] = $acc->id;
                }
            }

            return $existing;
        });

        return self::$coaIdCache[$organizationId] = $map;
    }

    /**
     * Otomatis mencatat jurnal akuntansi saat transaksi selesai
     */
    public function recordTransactionJournal(Transaction $transaction)
    {
        // 1. Dapatkan COA yang sesuai (cached per org)
        $coa = $this->getCoaAccountIds($transaction->organization_id);
        $kasAccount = isset($coa['1110']) ? (object) ['id' => $coa['1110']] : null;
        $pendapatanAccount = isset($coa['4110']) ? (object) ['id' => $coa['4110']] : null;
        $diskonAccount = isset($coa['4130']) ? (object) ['id' => $coa['4130']] : null;
        $hppAccount = isset($coa['5110']) ? (object) ['id' => $coa['5110']] : null;
        $persediaanAccount = isset($coa['1140']) ? (object) ['id' => $coa['1140']] : null;
        $pajakAccount = isset($coa['2120']) ? (object) ['id' => $coa['2120']] : null;
        $pendapatanLayananAccount = isset($coa['4120']) ? (object) ['id' => $coa['4120']] : null;
        $hppLayananAccount = isset($coa['5130']) ? (object) ['id' => $coa['5130']] : null;
        $saldoPpobAccount = isset($coa['1150']) ? (object) ['id' => $coa['1150']] : null;

        // Jika akun penting tidak ada, lewati pencatatan jurnal
        if (!$kasAccount || !$pendapatanAccount) {
            return false;
        }

        // Cek jika Jurnal sudah pernah dibuat (untuk mencegah ganda di SyncController)
        $existingJournal = JournalEntry::where('journalable_id', $transaction->id)
            ->where('journalable_type', Transaction::class)
            ->first();
            
        if ($existingJournal) {
            return false;
        }

        // 2. Buat Header Jurnal
        $journal = JournalEntry::create([
            'organization_id' => $transaction->organization_id,
            'branch_id' => $transaction->branch_id,
            'reference_number' => 'JV-' . $transaction->receipt_number,
            'entry_date' => $transaction->transaction_date,
            'description' => 'Penjualan Kasir POS: ' . $transaction->receipt_number,
            'status' => 'posted',
            'created_by' => $transaction->cashier_id,
            'journalable_id' => $transaction->id,
            'journalable_type' => Transaction::class,
        ]);

        // ── 3. DEBIT Kas & Diskon Poin ───────────────────────────────────────
        $pointPayment = 0.0;
        if (!empty($transaction->payment_details)) {
            $details = $transaction->payment_details;
            if (is_string($details)) $details = json_decode($details, true);
            if (is_array($details)) {
                $pointPayment = (float) collect($details)->where('method', 'POINT')->sum('amount');
            }
        } elseif (strtoupper($transaction->payment_method) === 'POINT') {
            $pointPayment = (float) $transaction->final_amount;
        }

        $cashReceived = (float) $transaction->final_amount - $pointPayment;

        if ($cashReceived > 0) {
            JournalEntryLine::create([
                'journal_entry_id' => $journal->id,
                'account_id'       => $kasAccount->id,
                'description'      => 'Kas masuk dari penjualan POS',
                'debit'            => $cashReceived,
                'credit'           => 0,
            ]);
        }

        if ($pointPayment > 0 && $diskonAccount) {
            JournalEntryLine::create([
                'journal_entry_id' => $journal->id,
                'account_id'       => $diskonAccount->id,
                'description'      => 'Diskon penukaran poin belanja POS',
                'debit'            => $pointPayment,
                'credit'           => 0,
            ]);
        }

        // ── 4. Kalkulasi Revenue & HPP (dua pass) ────────────────────────────
        // STRATEGI BULLETPROOF:
        // 1. Pass 1: hitung sumGross per kategori (setelah item-discount, sebelum global discount)
        // 2. Pass 2: alokasikan final_amount proporsional → dijamin sum(kredit) = final_amount
        // 3. Koreksi rounding pada item terakhir & koreksi akhir PPN

        $org           = \App\Models\Organization::find($transaction->organization_id);
        $taxRate       = (float) ($org?->tax_rate ?? 11);
        $taxMultiplier = 1 + ($taxRate / 100);
        $totalDiscount = max(0, (float)$transaction->total_amount - (float)$transaction->final_amount);

        $transaction->loadMissing(['items.product', 'items.service']);

        // PASS 1: kumpulkan data item
        $itemsData   = [];
        $sumGross    = 0.0;
        $cogsProduct = 0.0;
        $cogsService = 0.0;

        $batchCogsQuery = \Illuminate\Support\Facades\DB::table('stock_batch_deductions as sbd')
            ->join('stock_batches as sb', 'sbd.stock_batch_id', '=', 'sb.id')
            ->whereIn('sbd.transaction_item_id', $transaction->items->pluck('id'))
            ->select('sbd.transaction_item_id', \Illuminate\Support\Facades\DB::raw('SUM(sbd.quantity * sb.cost_price) as total_cogs'))
            ->groupBy('sbd.transaction_item_id')
            ->pluck('total_cogs', 'transaction_item_id');
            
        $stocksFallback = \App\Models\Stock::where('branch_id', $transaction->branch_id)
            ->whereIn('product_id', $transaction->items->pluck('product_id')->filter())
            ->get()->keyBy('product_id');

        foreach ($transaction->items as $item) {
            if ($item->is_assembly_component) continue;

            $itemGross = ((float)$item->unit_price - (float)($item->discount_per_item ?? 0))
                       * (float)$item->quantity;

            $isService = ($item->service_id !== null)
                      || ($item->product && !empty($item->product->ppob_sku));
            $isTaxable = $item->product && $item->product->is_taxable;

            $sumGross += $itemGross;

            if ($item->product) {
                if (isset($batchCogsQuery[$item->id])) {
                    $itemCogs = $batchCogsQuery[$item->id];
                } else {
                    $stock = $stocksFallback[$item->product_id] ?? null;
                    $fallbackPrice = $stock && $stock->cost_price_tax > 0 ? $stock->cost_price_tax :
                                     ($stock && $stock->cost_price > 0 ? $stock->cost_price :
                                     ($item->product->cost_price_tax > 0 ? $item->product->cost_price_tax : 
                                      $item->product->cost_price));

                    if (($item->product->ppob_trx_type ?? 'topup') === 'inq_pay' && !empty($item->product->ppob_sku)) {
                        $ppobTx = $transaction->ppobTransactions
                            ->firstWhere('buyer_sku_code', $item->product->ppob_sku);
                        if ($ppobTx && (float) $ppobTx->price > 0) {
                            $fallbackPrice = (float) $ppobTx->price;
                        }
                    }

                    $itemCogs = (float)$fallbackPrice * (float)$item->quantity;
                }
                
                if ($isService) {
                    $cogsService += $itemCogs;
                } else {
                    $cogsProduct += $itemCogs;
                }
            }

            $itemsData[] = compact('itemGross', 'isService', 'isTaxable');
        }

        if ($sumGross <= 0) {
            return true; // Tidak ada item → Kas sudah terdebit, selesai
        }

        // PASS 2: alokasikan final_amount proporsional ke setiap item
        $revenueProduct = 0.0;
        $revenueService = 0.0;
        $taxAmount      = 0.0;
        $allocated      = 0.0;
        $lastIdx        = count($itemsData) - 1;
        $finalAmount    = (float)$transaction->final_amount;

        foreach ($itemsData as $i => $d) {
            // Koreksi rounding: item terakhir mengambil sisa agar sum = final_amount persis
            $share = ($i === $lastIdx)
                ? round($finalAmount - $allocated, 2)
                : round($finalAmount * ($d['itemGross'] / $sumGross), 2);

            $allocated += $share;

            if ($d['isTaxable']) {
                $dpp     = round($share / $taxMultiplier, 2);
                $itemTax = $share - $dpp; // selisih pasti, tidak perlu double-round
                $taxAmount += $itemTax;
                $d['isService'] ? $revenueService += $dpp : $revenueProduct += $dpp;
            } else {
                $d['isService'] ? $revenueService += $share : $revenueProduct += $share;
            }
        }

        // Koreksi akhir: selisih pembulatan DPP bisa geser 1 sen, tambahkan ke produk/jasa
        $creditTotal = round($revenueProduct + $revenueService + $taxAmount, 2);
        $rounding    = round($finalAmount - $creditTotal, 2);
        if ($rounding != 0.0) {
            if ($revenueProduct > 0)     $revenueProduct = round($revenueProduct + $rounding, 2);
            elseif ($revenueService > 0) $revenueService = round($revenueService + $rounding, 2);
            else                         $taxAmount      = round($taxAmount + $rounding, 2);
        }

        // ── 5. KREDIT Pendapatan Produk ──────────────────────────────────────
        if ($revenueProduct > 0 && $pendapatanAccount) {
            JournalEntryLine::create([
                'journal_entry_id' => $journal->id,
                'account_id'       => $pendapatanAccount->id,
                'description'      => 'Pendapatan produk fisik',
                'debit'            => 0,
                'credit'           => $revenueProduct,
            ]);
        }

        // ── 6. KREDIT Pendapatan Jasa / PPOB ────────────────────────────────
        if ($revenueService > 0 && $pendapatanLayananAccount) {
            JournalEntryLine::create([
                'journal_entry_id' => $journal->id,
                'account_id'       => $pendapatanLayananAccount->id,
                'description'      => 'Pendapatan jasa / layanan',
                'debit'            => 0,
                'credit'           => $revenueService,
            ]);
        }

        // ── 7. KREDIT PPN Keluaran ───────────────────────────────────────────
        if ($taxAmount > 0) {
            // Jika akun PPN tidak ada, gabungkan ke pendapatan produk
            $taxAccount = $pajakAccount ?? $pendapatanAccount;
            if ($taxAccount) {
                JournalEntryLine::create([
                    'journal_entry_id' => $journal->id,
                    'account_id'       => $taxAccount->id,
                    'description'      => 'PPN Keluaran atas penjualan',
                    'debit'            => 0,
                    'credit'           => $taxAmount,
                ]);
            }
        }

        // ── 8. Diskon (self-balancing memo, tidak ganggu balance) ────────────
        // Dicatat hanya jika akun Diskon tersedia. Debit = Kredit → netting = 0.
        if ($totalDiscount > 0 && $diskonAccount) {
            JournalEntryLine::create([
                'journal_entry_id' => $journal->id,
                'account_id'       => $diskonAccount->id,
                'description'      => 'Diskon penjualan',
                'debit'            => $totalDiscount,
                'credit'           => $totalDiscount,
            ]);
        }

        // ── 9. HPP & Persediaan (Produk Fisik) ──────────────────────────────
        if ($cogsProduct > 0 && $hppAccount && $persediaanAccount) {
            JournalEntryLine::create([
                'journal_entry_id' => $journal->id,
                'account_id'       => $hppAccount->id,
                'description'      => 'HPP barang fisik terjual',
                'debit'            => round($cogsProduct, 2),
                'credit'           => 0,
            ]);
            JournalEntryLine::create([
                'journal_entry_id' => $journal->id,
                'account_id'       => $persediaanAccount->id,
                'description'      => 'Pengurangan persediaan barang fisik',
                'debit'            => 0,
                'credit'           => round($cogsProduct, 2),
            ]);
        }

        // ── 10. HPP & Deposit PPOB (Layanan Digital) ─────────────────────────
        if ($cogsService > 0 && $hppLayananAccount && $saldoPpobAccount) {
            JournalEntryLine::create([
                'journal_entry_id' => $journal->id,
                'account_id'       => $hppLayananAccount->id,
                'description'      => 'HPP Layanan/PPOB terjual',
                'debit'            => round($cogsService, 2),
                'credit'           => 0,
            ]);
            JournalEntryLine::create([
                'journal_entry_id' => $journal->id,
                'account_id'       => $saldoPpobAccount->id,
                'description'      => 'Pengurangan saldo deposit PPOB',
                'debit'            => 0,
                'credit'           => round($cogsService, 2),
            ]);
        }

        return true;
    }

    /**
     * Otomatis mencatat jurnal saat Penerimaan Barang (GR) selesai
     */
    public function recordGoodsReceiptJournal(\App\Models\GoodsReceipt $receipt)
    {
        // 1. Dapatkan COA yang sesuai
        $organizationId = $receipt->branch->organization_id ?? \App\Models\Organization::first()->id;

        $persediaanAccount = Account::where('organization_id', $organizationId)
            ->where('account_code', '1140')->first();
        $hutangAccount = Account::where('organization_id', $organizationId)
            ->where('account_code', '2110')->first();
            
        // Akun khusus untuk Konsinyasi
        $hutangKonsinyasiAccount = Account::firstOrCreate([
            'organization_id' => $organizationId,
            'account_code' => '2130' // Asumsi 2130 untuk Hutang Konsinyasi
        ], [
            'name' => 'Hutang Konsinyasi (Titipan)',
            'type' => 'liability',
            'description' => 'Nilai barang titipan supplier yang belum laku terjual',
            'is_active' => true,
        ]);

        $pajakAccount = Account::where('organization_id', $organizationId)
            ->where('account_code', '2120')->first();
        $kasAccount = Account::where('organization_id', $organizationId)
            ->where('account_code', '1110')->first();

        // Jika akun penting tidak ada, lewati
        if (!$persediaanAccount || (!$hutangAccount && !$hutangKonsinyasiAccount) || !$kasAccount) {
            return false;
        }

        $existingJournal = JournalEntry::where('journalable_id', $receipt->id)
            ->where('journalable_type', \App\Models\GoodsReceipt::class)
            ->first();
            
        if ($existingJournal) {
            $existingJournal->lines()->delete();
            $existingJournal->delete();
        }

        // 2. Buat Header Jurnal
        $journal = JournalEntry::create([
            'organization_id' => $organizationId,
            'branch_id' => $receipt->branch_id,
            'reference_number' => 'JV-' . $receipt->receipt_number,
            'entry_date' => $receipt->receipt_date ?? now(),
            'description' => 'Penerimaan Barang: ' . $receipt->receipt_number,
            'status' => 'posted',
            'created_by' => auth()->check() ? auth()->id() : null,
            'journalable_id' => $receipt->id,
            'journalable_type' => \App\Models\GoodsReceipt::class,
        ]);

        // Kalkulasi Pajak Masukan
        $taxAmount = $receipt->include_tax ? ($receipt->tax_amount ?? 0) : 0;
        $inventoryAmount = ($receipt->total_amount ?? 0) - $taxAmount;

        // 3. Catat Jurnal
        // DEBIT: Persediaan Barang Dagang
        JournalEntryLine::create([
            'journal_entry_id' => $journal->id,
            'account_id' => $persediaanAccount->id,
            'description' => 'Penambahan persediaan dari Penerimaan',
            'debit' => $inventoryAmount,
            'credit' => 0,
        ]);

        // DEBIT: Hutang Pajak / PPN Masukan
        if ($taxAmount > 0 && $pajakAccount) {
            JournalEntryLine::create([
                'journal_entry_id' => $journal->id,
                'account_id' => $pajakAccount->id,
                'description' => 'PPN Masukan atas pembelian',
                'debit' => $taxAmount,
                'credit' => 0,
            ]);
        } elseif ($taxAmount > 0) {
            // Jika akun pajak tidak ada, tambahkan kembali ke Persediaan
            $line = JournalEntryLine::where('journal_entry_id', $journal->id)
                ->where('account_id', $persediaanAccount->id)
                ->first();
            $line->debit += $taxAmount;
            $line->save();
        }

        // KREDIT: Hutang Usaha ATAU Kas/Bank ATAU Hutang Konsinyasi
        $isCash = in_array($receipt->payment_method ?? 'tempo', ['cash', 'transfer']);
        $isConsignment = $receipt->supplier && $receipt->supplier->is_consignment;
        
        $creditAccount = $hutangAccount;
        $description = 'Hutang pembelian barang';
        
        if ($isCash && !$isConsignment) {
            $creditAccount = $kasAccount;
            $description = 'Pembayaran langsung (Cash/Bank) pembelian barang';
        } elseif ($isConsignment) {
            $creditAccount = $hutangKonsinyasiAccount;
            $description = 'Penerimaan barang konsinyasi (titipan)';
        }

        JournalEntryLine::create([
            'journal_entry_id' => $journal->id,
            'account_id' => $creditAccount->id,
            'description' => $description,
            'debit' => 0,
            'credit' => $receipt->total_amount ?? 0,
        ]);

        return true;
    }

    /**
     * Otomatis mencatat jurnal saat Retur Pembelian (PRT) selesai
     */
    public function recordPurchaseReturnJournal(\App\Models\PurchaseReturn $return)
    {
        // 1. Dapatkan COA yang sesuai
        $organizationId = $return->branch->organization_id ?? \App\Models\Organization::first()->id;
        
        $persediaanAccount = Account::where('organization_id', $organizationId)
            ->where('account_code', '1140')->first();
        $hutangAccount = Account::where('organization_id', $organizationId)
            ->where('account_code', '2110')->first();
        $pajakAccount = Account::where('organization_id', $organizationId)
            ->where('account_code', '2120')->first();

        // Jika akun penting tidak ada, lewati
        if (!$persediaanAccount || (!$hutangAccount && $return->total_amount > 0)) {
            return false;
        }

        $existingJournal = JournalEntry::where('journalable_id', $return->id)
            ->where('journalable_type', \App\Models\PurchaseReturn::class)
            ->first();
            
        if ($existingJournal) {
            $existingJournal->lines()->delete();
            $existingJournal->delete();
        }

        // 2. Buat Header Jurnal
        $journal = JournalEntry::create([
            'organization_id' => $organizationId,
            'branch_id' => $return->branch_id,
            'reference_number' => 'JV-' . $return->return_number,
            'entry_date' => $return->return_date ?? now(),
            'description' => 'Retur Pembelian: ' . $return->return_number,
            'status' => 'posted',
            'created_by' => $return->created_by ?? (auth()->check() ? auth()->id() : null),
            'journalable_id' => $return->id,
            'journalable_type' => \App\Models\PurchaseReturn::class,
        ]);

        // Kalkulasi PPN berdasarkan Goods Receipt referensi (header atau per-item)
        $taxAmount = 0;
        $taxRate = (float) (\App\Models\Organization::find($organizationId)->tax_rate ?? 11);
        $taxMultiplier = 1 + ($taxRate / 100);

        $gr = $return->goodsReceipt;
        if ($gr && $gr->include_tax) {
            $dpp = round($return->total_amount / $taxMultiplier, 2);
            $taxAmount = $return->total_amount - $dpp;
        } else {
            $return->loadMissing(['items.goodsReceipt', 'items.product']);
            foreach ($return->items as $item) {
                $isTaxable = (bool) ($item->product?->is_taxable ?? true);
                $grIncludesTax = $item->goodsReceipt ? (bool) $item->goodsReceipt->include_tax : false;
                
                if ($isTaxable && $grIncludesTax) {
                    $itemDpp = round($item->subtotal / $taxMultiplier, 2);
                    $taxAmount += ($item->subtotal - $itemDpp);
                }
            }
        }

        $inventoryAmount = $return->total_amount - $taxAmount;

        // 3. Catat Jurnal (Kebalikan dari Penerimaan Barang)
        
        // DEBIT: Hutang Usaha (Hutang berkurang sebesar total nominal retur termasuk pajak)
        JournalEntryLine::create([
            'journal_entry_id' => $journal->id,
            'account_id' => $hutangAccount->id,
            'description' => 'Pengurangan hutang karena retur',
            'debit' => $return->total_amount ?? 0,
            'credit' => 0,
        ]);

        // KREDIT: Persediaan Barang Dagang (Stok berkurang sebesar nilai barang/DPP)
        JournalEntryLine::create([
            'journal_entry_id' => $journal->id,
            'account_id' => $persediaanAccount->id,
            'description' => 'Pengurangan persediaan karena retur',
            'debit' => 0,
            'credit' => $inventoryAmount,
        ]);

        // KREDIT: Hutang Pajak / PPN Masukan (PPN Masukan dikurangi/dikredit)
        if ($taxAmount > 0 && $pajakAccount) {
            JournalEntryLine::create([
                'journal_entry_id' => $journal->id,
                'account_id' => $pajakAccount->id,
                'description' => 'Penyesuaian PPN Masukan atas retur',
                'debit' => 0,
                'credit' => $taxAmount,
            ]);
        } elseif ($taxAmount > 0) {
            // Jika tidak ada akun pajak, kembalikan ke akun persediaan
            $line = JournalEntryLine::where('journal_entry_id', $journal->id)
                ->where('account_id', $persediaanAccount->id)
                ->first();
            $line->credit += $taxAmount;
            $line->save();
        }

        return true;
    }

    /**
     * Otomatis mencatat jurnal saat Pesanan E-Commerce selesai (COMPLETED)
     */
    public function recordEcommerceOrderJournal(\App\Models\EcommerceOrder $order)
    {
        // 1. Dapatkan COA yang sesuai
        $organizationId = $order->organization_id ?? \App\Models\Organization::first()->id;

        $kasAccount = Account::where('organization_id', $organizationId)->where('account_code', '1110')->first();
        $pendapatanAccount = Account::where('organization_id', $organizationId)->where('account_code', '4110')->first();
        $diskonAccount = Account::where('organization_id', $organizationId)->where('account_code', '4130')->first();
        $hppAccount = Account::where('organization_id', $organizationId)->where('account_code', '5110')->first();
        $persediaanAccount = Account::where('organization_id', $organizationId)->where('account_code', '1140')->first();
        $pajakAccount = Account::where('organization_id', $organizationId)->where('account_code', '2120')->first();

        // Jika akun penting tidak ada, lewati
        if (!$kasAccount || !$pendapatanAccount) {
            return false;
        }

        $existingJournal = JournalEntry::where('journalable_id', $order->id)
            ->where('journalable_type', \App\Models\EcommerceOrder::class)
            ->first();
            
        if ($existingJournal) {
            $existingJournal->lines()->delete();
            $existingJournal->delete();
        }

        // 2. Buat Header Jurnal
        $journal = JournalEntry::create([
            'organization_id' => $organizationId,
            'branch_id' => $order->branch_id,
            'reference_number' => 'JV-ECOMM-' . strtoupper(substr($order->id, 0, 8)),
            'entry_date' => $order->updated_at ?? now(),
            'description' => 'Penjualan E-Commerce: ' . strtoupper(substr($order->id, 0, 8)),
            'status' => 'posted',
            'created_by' => $order->processed_by ?? null,
            'journalable_id' => $order->id,
            'journalable_type' => \App\Models\EcommerceOrder::class,
        ]);

        // 3. Catat Jurnal Kas & Pendapatan
        // DEBIT: Kas (senilai final_amount yang dibayar customer)
        JournalEntryLine::create([
            'journal_entry_id' => $journal->id,
            'account_id' => $kasAccount->id,
            'description' => 'Kas masuk dari penjualan E-Commerce',
            'debit' => $order->total_amount,
            'credit' => 0,
        ]);

        // DEBIT: Diskon (Tukar Poin)
        $totalDiscount = $order->points_redeemed_discount ?? 0;
        if ($totalDiscount > 0 && $diskonAccount) {
            JournalEntryLine::create([
                'journal_entry_id' => $journal->id,
                'account_id' => $diskonAccount->id,
                'description' => 'Diskon tukar poin E-Commerce',
                'debit' => $totalDiscount,
                'credit' => 0,
            ]);
        }

        // Kalkulasi PPN Keluaran berdasarkan item
        $taxRate = (float) (\App\Models\Organization::first()?->tax_rate ?? 11);
        $taxMultiplier = 1 + ($taxRate / 100);
        $taxAmount = 0;
        $revenueAmount = 0;

        $grossTotal = $order->total_amount + $totalDiscount;

        foreach ($order->items as $item) {
            $itemGross = $item->subtotal;
            
            // Terapkan proporsi diskon poin ke item ini
            $itemProportion = $grossTotal > 0 ? ($itemGross / $grossTotal) : 0;
            $itemFinalDiscount = $totalDiscount * $itemProportion;
            $itemNet = $itemGross - $itemFinalDiscount;

            if ($item->product && $item->product->is_taxable) {
                $dpp = round($itemNet / $taxMultiplier, 2);
                $taxAmount += ($itemNet - $dpp);
                
                // Credit Gross Amount
                $grossDpp = $itemGross - ($itemNet - $dpp);
                $revenueAmount += $grossDpp;
            } else {
                $revenueAmount += $itemGross; // Credit gross amount
            }
        }

        // KREDIT: Pendapatan Penjualan
        JournalEntryLine::create([
            'journal_entry_id' => $journal->id,
            'account_id' => $pendapatanAccount->id,
            'description' => 'Pendapatan atas penjualan produk E-Commerce',
            'debit' => 0,
            'credit' => $revenueAmount,
        ]);

        // KREDIT: Hutang Pajak / PPN Keluaran
        if ($taxAmount > 0 && $pajakAccount) {
            JournalEntryLine::create([
                'journal_entry_id' => $journal->id,
                'account_id' => $pajakAccount->id,
                'description' => 'PPN Keluaran atas penjualan E-Commerce',
                'debit' => 0,
                'credit' => $taxAmount,
            ]);
        } elseif ($taxAmount > 0) {
            $line = JournalEntryLine::where('journal_entry_id', $journal->id)
                ->where('account_id', $pendapatanAccount->id)
                ->first();
            $line->credit += $taxAmount;
            $line->save();
        }

        // 4. Catat Harga Pokok Penjualan (HPP) & Persediaan
        $batchCogsQuery = \Illuminate\Support\Facades\DB::table('stock_batch_deductions as sbd')
            ->join('stock_batches as sb', 'sbd.stock_batch_id', '=', 'sb.id')
            ->whereIn('sbd.ecommerce_order_item_id', $order->items->pluck('id'))
            ->select('sbd.ecommerce_order_item_id', \Illuminate\Support\Facades\DB::raw('SUM(sbd.quantity * sb.cost_price) as total_cogs'))
            ->groupBy('sbd.ecommerce_order_item_id')
            ->pluck('total_cogs', 'ecommerce_order_item_id');

        $stocksFallback = \App\Models\Stock::where('branch_id', $order->branch_id)
            ->whereIn('product_id', $order->items->pluck('product_id')->filter())
            ->get()->keyBy('product_id');

        $cogs = $order->items->sum(function ($item) use ($batchCogsQuery, $stocksFallback) {
            if (!$item->product) return 0;
            if (isset($batchCogsQuery[$item->id])) {
                return $batchCogsQuery[$item->id];
            }
            $stock = $stocksFallback[$item->product_id] ?? null;
            $fallbackPrice = $stock && $stock->cost_price_tax > 0 ? $stock->cost_price_tax :
                             ($stock && $stock->cost_price > 0 ? $stock->cost_price :
                             ($item->product->cost_price_tax > 0 ? $item->product->cost_price_tax : 
                              $item->product->cost_price));
            return (float)$fallbackPrice * (float)$item->quantity;
        });

        if ($cogs > 0 && $hppAccount && $persediaanAccount) {
            JournalEntryLine::create([
                'journal_entry_id' => $journal->id,
                'account_id' => $hppAccount->id,
                'description' => 'HPP barang terjual E-Commerce',
                'debit' => $cogs,
                'credit' => 0,
            ]);

            JournalEntryLine::create([
                'journal_entry_id' => $journal->id,
                'account_id' => $persediaanAccount->id,
                'description' => 'Pengurangan persediaan barang E-Commerce',
                'debit' => 0,
                'credit' => $cogs,
            ]);
        }

        return true;
    }
    /**
     * Otomatis mencatat jurnal saat Penyesuaian Stok (Stock Adjustment / Opname) selesai
     */
    public function recordStockAdjustmentJournal(\App\Models\StockAdjustment $adjustment)
    {
        $organizationId = $adjustment->branch->organization_id ?? \App\Models\Organization::first()->id;

        $persediaanAccount = Account::where('organization_id', $organizationId)
            ->where('account_code', '1140')->first();
            
        // Buat akun selisih stok jika belum ada, sebagai bagian dari fitur Enterprise
        $bebanSelisihAccount = Account::firstOrCreate([
            'organization_id' => $organizationId,
            'account_code' => '5120'
        ], [
            'name' => 'Beban Penyesuaian Stok (Stock Discrepancy)',
            'type' => 'expense',
            'description' => 'Beban akibat barang hilang atau rusak dari opname',
            'is_active' => true,
        ]);

        $pendapatanSelisihAccount = Account::firstOrCreate([
            'organization_id' => $organizationId,
            'account_code' => '4210'
        ], [
            'name' => 'Pendapatan Lain-lain (Other Income)',
            'type' => 'revenue',
            'description' => 'Pendapatan dari surplus stok atau hal lainnya',
            'is_active' => true,
        ]);

        if (!$persediaanAccount) {
            return false;
        }

        $existingJournal = JournalEntry::where('journalable_id', $adjustment->id)
            ->where('journalable_type', \App\Models\StockAdjustment::class)
            ->first();
            
        if ($existingJournal) {
            $existingJournal->lines()->delete();
            $existingJournal->delete();
        }

        // Kalkulasi Total Plus dan Minus berdasarkan Harga Pokok
        $totalLoss = 0; // Barang hilang -> Beban
        $totalGain = 0; // Barang lebih -> Pendapatan

        foreach ($adjustment->items as $item) {
            $diff = $item->new_quantity - $item->previous_quantity;
            $cogs = $item->unit_cost > 0 ? $item->unit_cost : ($item->product->cost_price_tax > 0 ? $item->product->cost_price_tax : ($item->product->cost_price ?? 0));
            $value = abs($diff * $cogs);

            if ($diff < 0) {
                $totalLoss += $value;
            } elseif ($diff > 0) {
                $totalGain += $value;
            }
        }

        if ($totalLoss == 0 && $totalGain == 0) {
            return false; // Tidak ada perubahan finansial
        }

        $journal = JournalEntry::create([
            'organization_id' => $organizationId,
            'branch_id' => $adjustment->branch_id,
            'reference_number' => 'JV-' . $adjustment->adjustment_number,
            'entry_date' => $adjustment->adjustment_date ?? now(),
            'description' => 'Penyesuaian Stok: ' . $adjustment->adjustment_number,
            'status' => 'posted',
            'created_by' => $adjustment->recorded_by ?? (auth()->check() ? auth()->id() : null),
            'journalable_id' => $adjustment->id,
            'journalable_type' => \App\Models\StockAdjustment::class,
        ]);

        // Catat kerugian stok (Minus)
        if ($totalLoss > 0) {
            // DEBIT: Beban Selisih Stok
            JournalEntryLine::create([
                'journal_entry_id' => $journal->id,
                'account_id' => $bebanSelisihAccount->id,
                'description' => 'Kerugian penyesuaian stok (Barang Hilang/Rusak)',
                'debit' => $totalLoss,
                'credit' => 0,
            ]);

            // KREDIT: Persediaan
            JournalEntryLine::create([
                'journal_entry_id' => $journal->id,
                'account_id' => $persediaanAccount->id,
                'description' => 'Pengurangan persediaan karena penyesuaian',
                'debit' => 0,
                'credit' => $totalLoss,
            ]);
        }

        // Catat surplus stok (Plus)
        if ($totalGain > 0) {
            // DEBIT: Persediaan
            JournalEntryLine::create([
                'journal_entry_id' => $journal->id,
                'account_id' => $persediaanAccount->id,
                'description' => 'Penambahan persediaan karena penyesuaian',
                'debit' => $totalGain,
                'credit' => 0,
            ]);

            // KREDIT: Pendapatan Lain-lain
            JournalEntryLine::create([
                'journal_entry_id' => $journal->id,
                'account_id' => $pendapatanSelisihAccount->id,
                'description' => 'Surplus penyesuaian stok (Barang Lebih)',
                'debit' => 0,
                'credit' => $totalGain,
            ]);
        }

        return true;
    }

    /**
     * Otomatis mencatat jurnal saat Stok Opname selesai
     */
    public function recordStockOpnameJournal(\App\Models\StockOpnameSession $session)
    {
        $organizationId = $session->branch->organization_id ?? \App\Models\Organization::first()->id;

        $persediaanAccount = Account::where('organization_id', $organizationId)
            ->where('account_code', '1140')->first();
            
        $bebanSelisihAccount = Account::firstOrCreate([
            'organization_id' => $organizationId,
            'account_code' => '5120'
        ], [
            'name' => 'Beban Penyesuaian Stok (Stock Discrepancy)',
            'type' => 'expense',
            'description' => 'Beban akibat barang hilang atau rusak dari opname',
            'is_active' => true,
        ]);

        $pendapatanSelisihAccount = Account::firstOrCreate([
            'organization_id' => $organizationId,
            'account_code' => '4210'
        ], [
            'name' => 'Pendapatan Lain-lain (Other Income)',
            'type' => 'revenue',
            'description' => 'Pendapatan dari surplus stok atau hal lainnya',
            'is_active' => true,
        ]);

        if (!$persediaanAccount) {
            return false;
        }

        $existingJournal = JournalEntry::where('journalable_id', $session->id)
            ->where('journalable_type', \App\Models\StockOpnameSession::class)
            ->first();
            
        if ($existingJournal) {
            $existingJournal->lines()->delete();
            $existingJournal->delete();
        }

        $totalLoss = 0; 
        $totalGain = 0; 

        $productSummary = $session->getProductSummary();

        foreach ($productSummary as $summary) {
            $productId = $summary['product_id'];
            if (!$productId) continue;

            $diff = $summary['final_disc'];
            if ($diff == 0) continue;

            $product = \App\Models\Product::find($productId);
            $stock = \App\Models\Stock::where('product_id', $productId)->where('branch_id', $session->branch_id)->first();
            $cogs = ($stock && $stock->cost_price_tax > 0) ? $stock->cost_price_tax : ($product->cost_price_tax > 0 ? $product->cost_price_tax : ($product->cost_price ?? 0));
            $value = abs($diff * $cogs);

            if ($diff < 0) {
                $totalLoss += $value;
            } elseif ($diff > 0) {
                $totalGain += $value;
            }
        }

        if ($totalLoss == 0 && $totalGain == 0) {
            return false;
        }

        $journal = JournalEntry::create([
            'organization_id' => $organizationId,
            'branch_id' => $session->branch_id,
            'reference_number' => 'JV-' . $session->session_number,
            'entry_date' => $session->opname_date ?? now(),
            'description' => 'Stok Opname: ' . $session->session_number,
            'status' => 'posted',
            'created_by' => $session->approved_by ?? (auth()->check() ? auth()->id() : null),
            'journalable_id' => $session->id,
            'journalable_type' => \App\Models\StockOpnameSession::class,
        ]);

        if ($totalLoss > 0) {
            JournalEntryLine::create([
                'journal_entry_id' => $journal->id,
                'account_id' => $bebanSelisihAccount->id,
                'description' => 'Kerugian selisih stok opname (Barang Hilang)',
                'debit' => $totalLoss,
                'credit' => 0,
            ]);

            JournalEntryLine::create([
                'journal_entry_id' => $journal->id,
                'account_id' => $persediaanAccount->id,
                'description' => 'Pengurangan persediaan karena opname',
                'debit' => 0,
                'credit' => $totalLoss,
            ]);
        }

        if ($totalGain > 0) {
            JournalEntryLine::create([
                'journal_entry_id' => $journal->id,
                'account_id' => $persediaanAccount->id,
                'description' => 'Penambahan persediaan karena opname',
                'debit' => $totalGain,
                'credit' => 0,
            ]);

            JournalEntryLine::create([
                'journal_entry_id' => $journal->id,
                'account_id' => $pendapatanSelisihAccount->id,
                'description' => 'Surplus stok opname (Barang Lebih)',
                'debit' => 0,
                'credit' => $totalGain,
            ]);
        }

        return true;
    }

    /**
     * Otomatis mencatat jurnal saat Transfer Stok (Stock Transfer) selesai/diterima
     */
    public function recordStockTransferJournal(\App\Models\StockTransfer $transfer)
    {
        // Pastikan statusnya received
        if ($transfer->status !== 'received') {
            return false;
        }

        $organizationId = $transfer->fromBranch->organization_id ?? \App\Models\Organization::first()->id;

        $persediaanAccount = Account::where('organization_id', $organizationId)
            ->where('account_code', '1140')->first();
            
        // Akun Perantara (Clearing) Mutasi Antar Cabang
        $mutasiAccount = Account::firstOrCreate([
            'organization_id' => $organizationId,
            'account_code' => '3110'
        ], [
            'name' => 'Mutasi Antar Cabang',
            'type' => 'equity',
            'description' => 'Akun perantara untuk mutasi transfer barang antar cabang',
            'is_active' => true,
        ]);

        if (!$persediaanAccount) {
            return false;
        }

        // Hitung total nilai persediaan yang ditransfer berdasarkan HPP
        $totalValue = 0;
        foreach ($transfer->items as $item) {
            $cogs = $item->product->cost_price ?? 0;
            $totalValue += ($item->quantity * $cogs);
        }

        if ($totalValue <= 0) {
            return false;
        }

        $transfer->loadMissing('fromBranch', 'toBranch', 'items.product');
        $isLegacyDestination = (bool) ($transfer->toBranch?->is_legacy_system ?? false);
        $destBranchLabel = $transfer->toBranch?->name ?? 'Cabang Tujuan';

        // ============================================
        // 1. Jurnal untuk Cabang Asal (Pengurang Stok)
        // ============================================
        $existingJournalOut = JournalEntry::where('journalable_id', $transfer->id)
            ->where('journalable_type', \App\Models\StockTransfer::class)
            ->where('branch_id', $transfer->from_branch_id)
            ->first();

        if (!$existingJournalOut) {
            $journalOut = JournalEntry::create([
                'organization_id' => $organizationId,
                'branch_id' => $transfer->from_branch_id,
                'reference_number' => 'JV-TF-OUT-' . $transfer->reference_number,
                'entry_date' => $transfer->received_date ?? now(),
                'description' => 'Transfer Keluar Stok ke ' . $destBranchLabel . ($isLegacyDestination ? ' (Aplikasi Lama)' : '') . ': ' . $transfer->reference_number,
                'status' => 'posted',
                'created_by' => $transfer->received_by ?? (auth()->check() ? auth()->id() : null),
                'journalable_id' => $transfer->id,
                'journalable_type' => \App\Models\StockTransfer::class,
            ]);

            // DEBIT: Mutasi Antar Cabang
            JournalEntryLine::create([
                'journal_entry_id' => $journalOut->id,
                'account_id' => $mutasiAccount->id,
                'description' => 'Mutasi transfer keluar',
                'debit' => $totalValue,
                'credit' => 0,
            ]);

            // KREDIT: Persediaan Barang (Berkurang)
            JournalEntryLine::create([
                'journal_entry_id' => $journalOut->id,
                'account_id' => $persediaanAccount->id,
                'description' => 'Pengurangan persediaan transfer keluar',
                'debit' => 0,
                'credit' => $totalValue,
            ]);
        }

        // Cabang aplikasi lama tidak dikelola stok/jurnal masuknya di SM Inventory
        if ($isLegacyDestination) {
            return true;
        }

        // ============================================
        // 2. Jurnal untuk Cabang Tujuan (Penambah Stok)
        // ============================================
        $existingJournalIn = JournalEntry::where('journalable_id', $transfer->id)
            ->where('journalable_type', \App\Models\StockTransfer::class)
            ->where('branch_id', $transfer->to_branch_id)
            ->first();

        if (!$existingJournalIn) {
            $journalIn = JournalEntry::create([
                'organization_id' => $organizationId,
                'branch_id' => $transfer->to_branch_id,
                'reference_number' => 'JV-TF-IN-' . $transfer->reference_number,
                'entry_date' => $transfer->received_date ?? now(),
                'description' => 'Transfer Masuk Stok dari Cabang Asal: ' . $transfer->reference_number,
                'status' => 'posted',
                'created_by' => $transfer->received_by ?? (auth()->check() ? auth()->id() : null),
                'journalable_id' => $transfer->id,
                'journalable_type' => \App\Models\StockTransfer::class,
            ]);

            // DEBIT: Persediaan Barang (Bertambah)
            JournalEntryLine::create([
                'journal_entry_id' => $journalIn->id,
                'account_id' => $persediaanAccount->id,
                'description' => 'Penambahan persediaan transfer masuk',
                'debit' => $totalValue,
                'credit' => 0,
            ]);

            // KREDIT: Mutasi Antar Cabang
            JournalEntryLine::create([
                'journal_entry_id' => $journalIn->id,
                'account_id' => $mutasiAccount->id,
                'description' => 'Mutasi transfer masuk',
                'debit' => 0,
                'credit' => $totalValue,
            ]);
        }

        return true;
    }

    /**
     * Otomatis mencatat jurnal saat Pengeluaran/Expense dibuat
     */
    public function recordExpenseJournal(\App\Models\Expense $expense)
    {
        $organizationId = $expense->organization_id ?? \App\Models\Organization::first()->id;

        $existingJournal = JournalEntry::where('journalable_id', $expense->id)
            ->where('journalable_type', \App\Models\Expense::class)
            ->first();

        if ($existingJournal) {
            return false;
        }

        $journal = JournalEntry::create([
            'organization_id' => $organizationId,
            'branch_id' => $expense->branch_id,
            'reference_number' => 'JV-' . $expense->reference_number,
            'entry_date' => $expense->expense_date ?? now(),
            'description' => 'Pengeluaran/Expense: ' . ($expense->description ?? $expense->reference_number),
            'status' => 'posted',
            'created_by' => $expense->created_by ?? (auth()->check() ? auth()->id() : null),
            'journalable_id' => $expense->id,
            'journalable_type' => \App\Models\Expense::class,
        ]);

        // DEBIT: Akun Pengeluaran (Beban / Prive / dll)
        JournalEntryLine::create([
            'journal_entry_id' => $journal->id,
            'account_id' => $expense->expense_account_id,
            'description' => 'Debit ' . ($expense->description ?? 'Pengeluaran'),
            'debit' => $expense->amount,
            'credit' => 0,
        ]);

        // KREDIT: Akun Pembayaran (Kas / Bank)
        JournalEntryLine::create([
            'journal_entry_id' => $journal->id,
            'account_id' => $expense->payment_account_id,
            'description' => 'Kredit Pembayaran ' . ($expense->description ?? 'Pengeluaran'),
            'debit' => 0,
            'credit' => $expense->amount,
        ]);

        return true;
    }
}
