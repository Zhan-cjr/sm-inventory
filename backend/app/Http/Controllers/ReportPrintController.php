<?php

namespace App\Http\Controllers;

use App\Models\Transaction;
use App\Models\InventoryTransaction;
use Illuminate\Http\Request;
use Carbon\Carbon;

class ReportPrintController extends Controller
{
    public function print($type, Request $request)
    {
        $filters = $request->input('tableFilters', []);

        $response = match ($type) {
            'laporan-penjualan-kasir' => $this->printPenjualanKasir($filters),
            'arsip-transaksi' => $this->printArsipTransaksi($filters),
            'laporan-penjualan' => $this->printLaporanPenjualan($filters),
            'laporan-persediaan' => $this->printLaporanPersediaan($filters),
            'rekap-total-stok' => $this->printRekapTotalStok($filters),
            'laporan-shift-kasir' => $this->printLaporanShiftKasir($filters),
            'laporan-laba-rugi' => $this->printLaporanLabaRugi($filters),
            'laporan-barang-dijual' => $this->printLaporanBarangDijual($filters),
            'laporan-jasa-terjual' => $this->printLaporanJasaTerjual($filters),
            'laporan-barang-dibeli' => $this->printLaporanBarangDibeli($filters),
            'laporan-stok-opname-ringkas' => $this->printLaporanStokOpnameRingkas($filters),
            'laporan-stok-opname-detail' => $this->printLaporanStokOpnameDetail($filters),
            'pesanan-pembelian' => $this->printPesananPembelian($filters),
            'penerimaan-barang' => $this->printPenerimaanBarang($filters),
            'retur-pembelian' => $this->printReturPembelian($filters),
            'koreksi-stok' => $this->printKoreksiStok($filters),
            'stock-transfer' => $this->printStockTransfer($filters),
            'expense_list' => $this->printExpenseList($request),
            'laporan_keuangan' => $this->printLaporanKeuangan($request),
            'jurnal_umum' => $this->printJurnalUmum($request),
            'kontrabon' => $this->printKontrabon($filters),
            'pembayaran-hutang' => $this->printPembayaranHutang($filters),
            'kontrabon-nota' => $this->printKontrabonNota($request),
            'promo-sellout' => $this->printPromoSellout($request),
            'supplier-deductions' => $this->printSupplierDeductions($filters),
            'rekapitulasi_transaksi' => $this->printRekapitulasiTransaksi($request),
            'laporan-hpp' => $this->printLaporanHpp($request),
            'laporan-rekap-tipe-suplier' => $this->printLaporanRekapTipeSuplier($filters),
            'produk' => $this->printProduk($filters),
            'laporan-ppob' => $this->printLaporanPpob($filters),
            'service-level-supplier' => $this->printSupplierServiceLevel($request),
            default => abort(404, 'Tipe laporan tidak ditemukan'),
        };

        if ($response instanceof \Symfony\Component\HttpFoundation\Response) {
            return $response;
        }

        if ($request->has('export') && in_array($request->export, ['xls', 'xlsx'])) {
            $filename = 'laporan-' . $type . '-' . date('Ymd_His') . '.xlsx';
            return app(\App\Services\ReportExportService::class)->export($response, $filename);
        }

        return $response;
    }

    private function applyDateFilters($query, $filters, $dateColumn = 'transaction_date', $filterName = 'date_filter')
    {
        // Try new standardized format or fallback to legacy format
        $filterData = $filters[$filterName] ?? $filters['transaction_date'] ?? $filters['created_at'] ?? null;
        if (!$filterData) return $query;

        $period = $filterData['period'] ?? null;
        $from = $filterData['created_from'] ?? null;
        $until = $filterData['created_until'] ?? null;

        $applyClause = function($q, $period, $col, $from, $until) {
            if ($period === 'today') {
                return $q->whereDate($col, Carbon::today());
            } elseif ($period === 'yesterday') {
                return $q->whereDate($col, Carbon::yesterday());
            } elseif ($period === 'this_week') {
                return $q->whereBetween($col, [Carbon::now()->startOfWeek(), Carbon::now()->endOfWeek()]);
            } elseif ($period === 'last_week') {
                return $q->whereBetween($col, [Carbon::now()->subWeek()->startOfWeek(), Carbon::now()->subWeek()->endOfWeek()]);
            } elseif ($period === 'this_month') {
                return $q->whereMonth($col, Carbon::now()->month)->whereYear($col, Carbon::now()->year);
            } elseif ($period === 'last_month') {
                return $q->whereMonth($col, Carbon::now()->subMonth()->month)->whereYear($col, Carbon::now()->subMonth()->year);
            } elseif ($period === 'custom' || $from || $until) {
                if ($from) $q->whereDate($col, '>=', $from);
                if ($until) $q->whereDate($col, '<=', $until);
                return $q;
            }
            return $q;
        };

        if (str_contains($dateColumn, '.')) {
            $parts = explode('.', $dateColumn);
            $relColumn = array_pop($parts);
            $relation = implode('.', $parts);
            return $query->whereHas($relation, function($q) use ($applyClause, $period, $relColumn, $from, $until) {
                return $applyClause($q, $period, $relColumn, $from, $until);
            });
        } else {
            return $applyClause($query, $period, $dateColumn, $from, $until);
        }
    }

    private function getPeriodString($filters, $filterName = 'date_filter')
    {
        $filterData = $filters[$filterName] ?? $filters['transaction_date'] ?? $filters['created_at'] ?? null;
        if (!$filterData) return 'Semua Waktu';

        $period = $filterData['period'] ?? null;
        $labels = [
            'today' => 'Hari Ini',
            'yesterday' => 'Kemarin',
            'this_week' => 'Minggu Ini',
            'last_week' => 'Minggu Kemarin',
            'this_month' => 'Bulan Ini',
            'last_month' => 'Bulan Kemarin',
        ];

        if ($period && array_key_exists($period, $labels)) {
            return $labels[$period];
        }

        $from = $filterData['created_from'] ?? null;
        $until = $filterData['created_until'] ?? null;

        if ($from && $until) {
            return \Carbon\Carbon::parse($from)->format('d-m-Y') . ' s/d ' . \Carbon\Carbon::parse($until)->format('d-m-Y');
        } elseif ($from) {
            return 'Sejak ' . \Carbon\Carbon::parse($from)->format('d-m-Y');
        } elseif ($until) {
            return 'Hingga ' . \Carbon\Carbon::parse($until)->format('d-m-Y');
        }

        return 'Semua Waktu';
    }

    private function printRekapitulasiTransaksi(Request $request)
    {
        $filters = $request->input('tableFilters', []);
        
        $branchQuery = \App\Models\Branch::query();
        if (isset($filters['branch_id']['value']) && !empty($filters['branch_id']['value'])) {
            $branchQuery->where('id', $filters['branch_id']['value']);
        }
        $branches = $branchQuery->get();

        $startDateTime = Carbon::now()->startOfMonth();
        $endDateTime = Carbon::now()->endOfMonth();

        $dateData = $filters['transaction_date'] ?? null;
        if ($dateData) {
            $period = $dateData['period'] ?? null;
            if ($period === 'today') {
                $startDateTime = Carbon::today();
                $endDateTime = Carbon::today()->endOfDay();
            } elseif ($period === 'yesterday') {
                $startDateTime = Carbon::yesterday();
                $endDateTime = Carbon::yesterday()->endOfDay();
            } elseif ($period === 'this_week') {
                $startDateTime = Carbon::now()->startOfWeek();
                $endDateTime = Carbon::now()->endOfWeek();
            } elseif ($period === 'last_week') {
                $startDateTime = Carbon::now()->subWeek()->startOfWeek();
                $endDateTime = Carbon::now()->subWeek()->endOfWeek();
            } elseif ($period === 'this_month') {
                $startDateTime = Carbon::now()->startOfMonth();
                $endDateTime = Carbon::now()->endOfMonth();
            } elseif ($period === 'last_month') {
                $startDateTime = Carbon::now()->subMonth()->startOfMonth();
                $endDateTime = Carbon::now()->subMonth()->endOfMonth();
            } elseif ($period === 'custom') {
                if (!empty($dateData['created_from'])) $startDateTime = Carbon::parse($dateData['created_from'])->startOfDay();
                if (!empty($dateData['created_until'])) $endDateTime = Carbon::parse($dateData['created_until'])->endOfDay();
            }
        }
        $branches = $branchQuery->get();

        $returReasonIds = \App\Models\AdjustmentReason::where('name', 'like', '%retur%')->pluck('id');

        $resultBranches = [];
        $grandTotals = [
            'penerimaan' => 0,
            'retur_beli' => 0,
            'koreksi_retur' => 0,
            'penjualan' => 0,
            'retur_jual' => 0,
            'pengeluaran' => 0,
        ];

        foreach ($branches as $branch) {
            $bId = $branch->id;

            $penerimaan = \App\Models\GoodsReceipt::whereIn('status', ['RECEIVED', 'COMPLETED', 'completed', 'approved'])
                ->where('branch_id', $bId)
                ->whereBetween('receipt_date', [$startDateTime, $endDateTime])
                ->sum('total_amount');

            $returBeli = \App\Models\PurchaseReturn::whereIn('status', ['completed', 'approved'])
                ->where('branch_id', $bId)
                ->whereBetween('return_date', [$startDateTime, $endDateTime])
                ->sum('total_amount');

            $koreksiReturIds = \App\Models\StockAdjustment::whereIn('status', ['COMPLETED', 'completed', 'APPROVED', 'approved'])
                ->whereIn('adjustment_reason_id', $returReasonIds)
                ->where('branch_id', $bId)
                ->whereBetween('adjustment_date', [$startDateTime, $endDateTime])
                ->pluck('id');

            $koreksiRetur = 0;
            if (!$koreksiReturIds->isEmpty()) {
                $koreksiRetur = \App\Models\StockAdjustmentItem::whereIn('stock_adjustment_id', $koreksiReturIds)
                    ->sum(\Illuminate\Support\Facades\DB::raw('ABS(adjustment_quantity * unit_cost)'));
            }

            $penjualan = Transaction::where('is_voided', false)
                ->where('branch_id', $bId)
                ->whereBetween('transaction_date', [$startDateTime, $endDateTime])
                ->sum('final_amount');

            $returJual = \App\Models\TransactionItem::whereHas('transaction', function ($q) use ($startDateTime, $endDateTime, $bId) {
                    $q->where('is_voided', false)
                      ->where('branch_id', $bId)
                      ->whereBetween('transaction_date', [$startDateTime, $endDateTime]);
                })->where('quantity', '<', 0)
                ->sum(\Illuminate\Support\Facades\DB::raw('ABS(quantity) * (unit_price - COALESCE(discount_per_item, 0))'));
            $returJual = (float) $returJual;

            $pengeluaran = \App\Models\Expense::where('branch_id', $bId)
                ->whereBetween('expense_date', [$startDateTime, $endDateTime])
                ->sum('amount');

            $resultBranches[] = [
                'branch_name' => $branch->name,
                'penerimaan' => $penerimaan,
                'retur_beli' => $returBeli,
                'koreksi_retur' => $koreksiRetur,
                'penjualan' => $penjualan,
                'retur_jual' => $returJual,
                'pengeluaran' => $pengeluaran,
            ];

            $grandTotals['penerimaan'] += $penerimaan;
            $grandTotals['retur_beli'] += $returBeli;
            $grandTotals['koreksi_retur'] += $koreksiRetur;
            $grandTotals['penjualan'] += $penjualan;
            $grandTotals['retur_jual'] += $returJual;
            $grandTotals['pengeluaran'] += $pengeluaran;
        }

        $period = $this->getPeriodString($filters, 'transaction_date');

        return view('print.reports.rekapitulasi-transaksi', [
            'branches' => $resultBranches,
            'totals' => $grandTotals,
            'period' => $period,
            'title' => 'Rekapitulasi Transaksi'
        ]);
    }

    private function printPenjualanKasir($filters)
    {
        $query = Transaction::query()
            ->where('is_voided', false)
            ->with(['cashier', 'shift', 'items']);

        $query = $this->applyDateFilters($query, $filters);

        if (auth()->user()->branch_id !== null) {
            $query->where('branch_id', auth()->user()->branch_id);
        } elseif (isset($filters['branch_id']['value']) && !empty($filters['branch_id']['value'])) {
            $query->where('branch_id', $filters['branch_id']['value']);
        }
        if (isset($filters['terminal_id']['value']) && !empty($filters['terminal_id']['value'])) {
            $query->where('terminal_id', $filters['terminal_id']['value']);
        }
        if (isset($filters['cashier_id']['value']) && !empty($filters['cashier_id']['value'])) {
            $query->where('cashier_id', $filters['cashier_id']['value']);
        }

        $transactions = $query->get();
        $banks = \App\Models\Bank::where('is_active', true)->orderBy('name')->get();

        // Agregasi per Tanggal, Kasir, dan Shift
        $data = [];
        foreach ($transactions as $t) {
            $date = \Carbon\Carbon::parse($t->transaction_date)->format('d-m-Y');
            $kasir = $t->cashier ? $t->cashier->name : 'Unk';
            $shift = $t->shift ? $t->shift->shift_name : 'Unk';
            $key = $date . '|' . $kasir . '|' . $shift;

            if (!isset($data[$key])) {
                $data[$key] = [
                    'tanggal' => $date,
                    'kasir' => $kasir,
                    'shift' => $shift,
                    'jml_nota' => 0,
                    'penjualan' => 0,
                    'tunai' => 0,
                    'voucher' => 0,
                    'point' => 0,
                    'diskon' => 0,
                    'retur' => 0,
                    'jual_netto' => 0,
                ];
                foreach ($banks as $bank) {
                    $data[$key]['bank_'.$bank->id] = 0;
                }
            }

            $data[$key]['jml_nota'] += 1;
            $gross_sales = 0;
            $gross_returns = 0;
            
            foreach ($t->items as $item) {
                if ($item->quantity > 0) {
                    $gross_sales += ($item->quantity * $item->unit_price);
                } else {
                    $gross_returns += (abs($item->quantity) * $item->unit_price);
                }
            }
            
            $data[$key]['penjualan'] += $gross_sales;
            $data[$key]['retur'] += $gross_returns;
            
            $total_discount = ($t->manual_discount ?? 0) + ($t->promo_discount ?? 0);
            $data[$key]['diskon'] += $total_discount;
            $data[$key]['jual_netto'] += $t->final_amount;
            
            $isReturn = $t->final_amount < 0;

            // Memproses Pembayaran (mendukung multi payment dan single payment fallback)
            $details = $t->payment_details;
            if (is_string($details)) {
                $details = json_decode($details, true);
            }

            if (!empty($details) && is_array($details)) {
                $cashAmt = 0.0;
                $hasCash = false;
                foreach ($details as $p) {
                    $pMethod = strtoupper($p['method'] ?? 'CASH');
                    $pAmt = floatval($p['amount'] ?? 0);
                    
                    if ($isReturn && $pAmt > 0) {
                        $pAmt = -$pAmt; // pastikan pengurang karena ini retur
                    }

                    if ($pMethod === 'CASH') {
                        $cashAmt += $pAmt;
                        $hasCash = true;
                    } elseif ($pMethod === 'VOUCHER') {
                        $data[$key]['voucher'] += $pAmt;
                    } elseif ($pMethod === 'POINT') {
                        $data[$key]['point'] += $pAmt;
                    } elseif ($pMethod === 'CARD') {
                        $bId = $p['bankId'] ?? null;
                        if ($bId && isset($data[$key]['bank_'.$bId])) {
                            $data[$key]['bank_'.$bId] += $pAmt;
                        } else {
                            $cashAmt += $pAmt; // Fallback jika bank tak dikenal / tak aktif
                            $hasCash = true;
                        }
                    } else {
                        $cashAmt += $pAmt;
                        $hasCash = true;
                    }
                }
                if ($hasCash) {
                    $change = floatval($t->change_amount ?? 0);
                    if ($isReturn) {
                        $change = -$change;
                    }
                    $netCash = $cashAmt - $change;
                    $data[$key]['tunai'] += ($isReturn ? $netCash : max(0.0, $netCash));
                }
            } else {
                $method = strtoupper($t->payment_method);
                $amt = $t->final_amount; // final_amount includes negative sign for return

                if ($method === 'CASH') {
                    $data[$key]['tunai'] += $amt;
                } elseif ($method === 'VOUCHER') {
                    $data[$key]['voucher'] += $amt;
                } elseif ($method === 'POINT') {
                    $data[$key]['point'] += $amt;
                } elseif (in_array($method, ['CARD', 'DEBIT', 'CREDIT', 'TRANSFER', 'QRIS'])) {
                    $bId = $t->bank_id;
                    if ($bId && isset($data[$key]['bank_'.$bId])) {
                        $data[$key]['bank_'.$bId] += $amt;
                    } else {
                        $data[$key]['tunai'] += $amt;
                    }
                } else {
                    $data[$key]['tunai'] += $amt;
                }
            }
        }

        // Sort by Date, then by Kasir
        usort($data, function($a, $b) {
            $dateCompare = strtotime($a['tanggal']) - strtotime($b['tanggal']);
            if ($dateCompare === 0) {
                return strcmp($a['kasir'], $b['kasir']);
            }
            return $dateCompare;
        });

        $period = $this->getPeriodString($filters);

        return view('print.reports.penjualan-kasir', [
            'data' => $data,
            'period' => $period,
            'banks' => $banks
        ]);
    }

    private function printArsipTransaksi($filters)
    {
        $query = Transaction::query()->with(['branch', 'cashier']);
        $query = $this->applyDateFilters($query, $filters);
        
        if (auth()->user()->branch_id !== null) {
            $query->where('branch_id', auth()->user()->branch_id);
        } elseif (isset($filters['branch_id']['value']) && !empty($filters['branch_id']['value'])) {
            $query->where('branch_id', $filters['branch_id']['value']);
        }

        $transactions = $query->orderBy('transaction_date', 'desc')->get();
        $period = $this->getPeriodString($filters);

        return view('print.reports.arsip-transaksi', [
            'transactions' => $transactions,
            'period' => $period
        ]);
    }

    private function printLaporanPenjualan($filters)
    {
        $query = Transaction::query()->where('is_voided', false)->with(['branch', 'cashier']);
        $query = $this->applyDateFilters($query, $filters);
        
        if (auth()->user()->branch_id !== null) {
            $query->where('branch_id', auth()->user()->branch_id);
        } elseif (isset($filters['branch_id']['value']) && !empty($filters['branch_id']['value'])) {
            $query->where('branch_id', $filters['branch_id']['value']);
        }
        
        $transactions = $query->orderBy('transaction_date', 'asc')->get();
        $period = $this->getPeriodString($filters);

        $columns = ['Tanggal', 'No Transaksi', 'Kasir', 'Metode', 'Total', 'Diskon', 'Pendapatan'];
        $rows = [];
        foreach ($transactions as $t) {
            $pointPayment = 0.0;
            if (!empty($t->payment_details)) {
                $details = $t->payment_details;
                if (is_string($details)) $details = json_decode($details, true);
                if (is_array($details)) {
                    $pointPayment = (float) collect($details)->where('method', 'POINT')->sum('amount');
                }
            } elseif (strtoupper($t->payment_method) === 'POINT') {
                $pointPayment = (float) $t->final_amount;
            }
            $netRevenue = (float) $t->final_amount - $pointPayment;

            $rows[] = [
                \Carbon\Carbon::parse($t->transaction_date)->format('d M Y H:i'),
                $t->local_transaction_id,
                $t->cashier ? $t->cashier->name : '-',
                strtoupper($t->payment_method),
                number_format($t->total_amount, 0, ',', '.'),
                number_format($t->discount_amount, 0, ',', '.'),
                number_format($netRevenue, 0, ',', '.')
            ];
        }

        return view('print.reports.generic', ['title' => 'Laporan Penjualan', 'period' => $period, 'columns' => $columns, 'rows' => $rows]);
    }

    private function printLaporanPersediaan($filters)
    {
        $branchId = auth()->user()?->branch_id;
        if (!$branchId) {
            $branchId = data_get($filters, 'branch_id.value', data_get($filters, 'branch_id', request('branch_id')));
        }

        $categoryId = data_get($filters, 'category_id.value', data_get($filters, 'category_id', data_get($filters, 'category.category_id')));
        $subCategory = data_get($filters, 'sub_category.value', data_get($filters, 'sub_category', data_get($filters, 'category.sub_category')));
        $supplierId = data_get($filters, 'supplier_id.value', data_get($filters, 'supplier_id', request('supplier_id')));
        $stockStatus = data_get($filters, 'stock_status.value', data_get($filters, 'stock_status', request('stock_status')));
        $searchQuery = request()->input('tableSearchQuery');

        $query = \Illuminate\Support\Facades\DB::table('stocks')
            ->join('products', 'stocks.product_id', '=', 'products.id')
            ->leftJoin('categories', 'products.category_id', '=', 'categories.id')
            ->leftJoin('branches', 'stocks.branch_id', '=', 'branches.id')
            ->leftJoinSub(
                \Illuminate\Support\Facades\DB::table('stock_batches')
                    ->select('product_id', 'branch_id', \Illuminate\Support\Facades\DB::raw('SUM(remaining_quantity * cost_price) as batch_valuation'))
                    ->where('remaining_quantity', '>', 0)
                    ->groupBy('product_id', 'branch_id'),
                'sb',
                function ($join) {
                    $join->on('sb.product_id', '=', 'stocks.product_id')
                         ->on('sb.branch_id', '=', 'stocks.branch_id');
                }
            );

        if ($branchId) {
            $query->where('stocks.branch_id', $branchId);
        }

        $query->where(function ($q) {
            $q->where('products.product_type', '!=', 'digital')
              ->orWhereNull('products.product_type');
        });

        if (!empty($supplierId)) {
            $query->where('products.supplier_id', $supplierId);
        }

        if (!empty($categoryId)) {
            $query->where('products.category_id', $categoryId);
        }

        if (!empty($subCategory)) {
            $query->where('products.sub_category', $subCategory);
        }

        if ($stockStatus === 'available') {
            $query->whereRaw('GREATEST(0, stocks.quantity_on_hand - COALESCE(stocks.quantity_damaged, 0)) > 0');
        } elseif ($stockStatus === 'has_bs') {
            $query->where('stocks.quantity_damaged', '>', 0);
        } elseif ($stockStatus === 'empty') {
            $query->whereRaw('GREATEST(0, stocks.quantity_on_hand - COALESCE(stocks.quantity_damaged, 0)) <= 0');
        }

        if (!empty($searchQuery)) {
            $escaped = str_replace(['%', '_'], ['\\%', '\\_'], $searchQuery);
            $query->where(function ($q) use ($escaped) {
                $q->where('products.sku', 'like', "%{$escaped}%")
                  ->orWhere('products.barcode', 'like', "%{$escaped}%")
                  ->orWhere('products.name', 'like', "%{$escaped}%")
                  ->orWhere('categories.name', 'like', "%{$escaped}%");
            });
        }

        // Apply Date Filters if any
        $dateFilter = $filters['date_filter'] ?? $filters['created_at'] ?? null;
        if (!empty($dateFilter['period']) || !empty($dateFilter['created_from']) || !empty($dateFilter['created_until'])) {
            $query = $this->applyDateFilters($query, $filters, 'stocks.created_at');
        }

        $stocks = $query->select([
            'branches.name as branch_name',
            'products.sku',
            'products.barcode',
            'products.name as product_name',
            'categories.name as category_name',
            'stocks.quantity_on_hand',
            'stocks.quantity_damaged',
            'stocks.cost_price_tax as stock_cost_price_tax',
            'products.cost_price_tax as prod_cost_price_tax',
            'products.cost_price as prod_cost_price',
            'sb.batch_valuation',
        ])
        ->orderBy('stocks.created_at', 'desc')
        ->get();

        $period = $this->getPeriodString($filters);

        if ($stockStatus === 'has_bs') {
            // Tampilan khusus ketika filter BS aktif
            $title = 'Laporan Persediaan Barang BS / Karantina (Siap Retur)';
            $columns = ['Cabang', 'SKU', 'Barcode', 'Produk', 'Kategori', 'Stok BS (Siap Retur)', 'Harga Pokok (Batch)', 'Valuasi BS'];
            $columnWidths = ['12%', '13%', '13%', '26%', '12%', '8%', '8%', '8%'];
            $alignments = ['left', 'left', 'left', 'left', 'left', 'right', 'right', 'right'];

            $totalBsQty = 0;
            $totalBsValuation = 0;
            $rows = [];

            foreach ($stocks as $s) {
                $physicalQty = (float) $s->quantity_on_hand;
                $bsQty = (float) ($s->quantity_damaged ?? 0);
                $batchVal = (float) ($s->batch_valuation ?? 0);

                if ($physicalQty > 0 && $batchVal > 0) {
                    $costPriceTax = $batchVal / $physicalQty;
                } else {
                    $costPriceTax = (float) ($s->stock_cost_price_tax > 0 
                        ? $s->stock_cost_price_tax 
                        : ($s->prod_cost_price_tax ?? $s->prod_cost_price ?? 0));
                }

                $bsValuation = $bsQty * $costPriceTax;
                $totalBsQty += $bsQty;
                $totalBsValuation += $bsValuation;

                $rows[] = [
                    $s->branch_name ?? 'Pusat / Global',
                    $s->sku ?? '-',
                    $s->barcode ?? '-',
                    $s->product_name ?? '-',
                    $s->category_name ?? '-',
                    $bsQty,
                    number_format($costPriceTax, 0, ',', '.'),
                    number_format($bsValuation, 0, ',', '.')
                ];
            }

            if (!empty($rows)) {
                $rows[] = [
                    '<strong>TOTAL</strong>',
                    '',
                    '',
                    '',
                    '',
                    '<strong>' . number_format($totalBsQty, 0, ',', '.') . '</strong>',
                    '',
                    '<strong>' . number_format($totalBsValuation, 0, ',', '.') . '</strong>'
                ];
            }

            return view('print.reports.generic', [
                'title' => $title,
                'period' => $period,
                'columns' => $columns,
                'columnWidths' => $columnWidths,
                'alignments' => $alignments,
                'rows' => $rows,
                'summaryBox' => [
                    'Total Varian Barang BS' => number_format(count($stocks), 0, ',', '.') . ' Item',
                    'Total Kuantitas BS (Siap Retur)' => number_format($totalBsQty, 0, ',', '.') . ' Pcs',
                    'Total Nilai Valuasi BS' => 'Rp ' . number_format($totalBsValuation, 0, ',', '.'),
                ],
                'note' => 'Catatan: Laporan ini hanya mencetak barang yang berstatus BS (Karantina) untuk persiapan retur ke supplier atau pemusnahan.'
            ]);
        }

        // Tampilan umum (Layak Jual + BS + Total Fisik)
        $title = 'Laporan Persediaan (Valuasi Stok)';
        $columns = ['Cabang', 'SKU', 'Barcode', 'Produk', 'Kategori', 'Layak Jual', 'Stok BS', 'Total Fisik', 'Harga Pokok', 'Valuasi Layak Jual', 'Valuasi BS'];
        $columnWidths = ['10%', '10%', '11%', '21%', '10%', '6%', '6%', '6%', '6%', '7%', '7%'];
        $alignments = ['left', 'left', 'left', 'left', 'left', 'right', 'right', 'right', 'right', 'right', 'right'];

        $totalSalableQty = 0;
        $totalBsQty = 0;
        $totalPhysicalQty = 0;
        $totalSalableValuation = 0;
        $totalBsValuation = 0;
        $rows = [];

        foreach ($stocks as $s) {
            $physicalQty = (float) $s->quantity_on_hand;
            $bsQty = (float) ($s->quantity_damaged ?? 0);
            $salableQty = max(0, $physicalQty - $bsQty);
            $batchVal = (float) ($s->batch_valuation ?? 0);

            if ($physicalQty > 0 && $batchVal > 0) {
                $costPriceTax = $batchVal / $physicalQty;
            } else {
                $costPriceTax = (float) ($s->stock_cost_price_tax > 0 
                    ? $s->stock_cost_price_tax 
                    : ($s->prod_cost_price_tax ?? $s->prod_cost_price ?? 0));
            }

            $salableValuation = $salableQty * $costPriceTax;
            $bsValuation = $bsQty * $costPriceTax;

            $totalSalableQty += $salableQty;
            $totalBsQty += $bsQty;
            $totalPhysicalQty += $physicalQty;
            $totalSalableValuation += $salableValuation;
            $totalBsValuation += $bsValuation;

            $rows[] = [
                $s->branch_name ?? 'Pusat / Global',
                $s->sku ?? '-',
                $s->barcode ?? '-',
                $s->product_name ?? '-',
                $s->category_name ?? '-',
                $salableQty,
                $bsQty,
                $physicalQty,
                number_format($costPriceTax, 0, ',', '.'),
                number_format($salableValuation, 0, ',', '.'),
                number_format($bsValuation, 0, ',', '.')
            ];
        }

        if (!empty($rows)) {
            $rows[] = [
                '<strong>TOTAL</strong>',
                '',
                '',
                '',
                '',
                '<strong>' . number_format($totalSalableQty, 0, ',', '.') . '</strong>',
                '<strong>' . number_format($totalBsQty, 0, ',', '.') . '</strong>',
                '<strong>' . number_format($totalPhysicalQty, 0, ',', '.') . '</strong>',
                '',
                '<strong>' . number_format($totalSalableValuation, 0, ',', '.') . '</strong>',
                '<strong>' . number_format($totalBsValuation, 0, ',', '.') . '</strong>'
            ];
        }

        return view('print.reports.generic', [
            'title' => $title,
            'period' => $period,
            'columns' => $columns,
            'columnWidths' => $columnWidths,
            'alignments' => $alignments,
            'rows' => $rows,
            'summaryBox' => [
                'Total Item Terdaftar' => number_format(count($stocks), 0, ',', '.') . ' Item',
                'Total Stok Layak Jual' => number_format($totalSalableQty, 0, ',', '.') . ' Pcs',
                'Total Stok BS (Karantina)' => number_format($totalBsQty, 0, ',', '.') . ' Pcs',
                'Total Fisik Toko' => number_format($totalPhysicalQty, 0, ',', '.') . ' Pcs',
                'Total Valuasi Layak Jual' => 'Rp ' . number_format($totalSalableValuation, 0, ',', '.'),
                'Total Valuasi BS (Siap Retur)' => 'Rp ' . number_format($totalBsValuation, 0, ',', '.'),
                'Grand Total Valuasi Fisik' => 'Rp ' . number_format($totalSalableValuation + $totalBsValuation, 0, ',', '.'),
            ],
            'note' => 'Catatan: Nilai persediaan dihitung menggunakan metode FIFO (berdasarkan batch stok aktif).'
        ]);
    }

    private function printRekapTotalStok($filters)
    {
        $branchId = auth()->user()?->branch_id;
        if (!$branchId) {
            $branchId = data_get($filters, 'branch_id.value', data_get($filters, 'branch_id', request('branch_id')));
        }

        $categoryId = data_get($filters, 'category_id.value', data_get($filters, 'category_id', data_get($filters, 'category.category_id')));
        $subCategory = data_get($filters, 'sub_category.value', data_get($filters, 'sub_category', data_get($filters, 'category.sub_category')));
        $supplierId = data_get($filters, 'supplier_id.value', data_get($filters, 'supplier_id', request('supplier_id')));
        $stockStatus = data_get($filters, 'stock_status.value', data_get($filters, 'stock_status', request('stock_status')));
        $searchQuery = request()->input('tableSearchQuery');

        $query = \Illuminate\Support\Facades\DB::table('stocks')
            ->join('products', 'stocks.product_id', '=', 'products.id')
            ->leftJoin('categories', 'products.category_id', '=', 'categories.id')
            ->leftJoinSub(
                \Illuminate\Support\Facades\DB::table('stock_batches')
                    ->select('product_id', 'branch_id', \Illuminate\Support\Facades\DB::raw('SUM(remaining_quantity * cost_price) as batch_valuation'))
                    ->where('remaining_quantity', '>', 0)
                    ->groupBy('product_id', 'branch_id'),
                'sb',
                function ($join) {
                    $join->on('sb.product_id', '=', 'stocks.product_id')
                         ->on('sb.branch_id', '=', 'stocks.branch_id');
                }
            );

        if ($branchId) {
            $query->where('stocks.branch_id', $branchId);
        }

        $query->where(function ($q) {
            $q->where('products.product_type', '!=', 'digital')
              ->orWhereNull('products.product_type');
        });

        if (!empty($supplierId)) {
            $query->where('products.supplier_id', $supplierId);
        }

        if (!empty($categoryId)) {
            $query->where('products.category_id', $categoryId);
        }

        if (!empty($subCategory)) {
            $query->where('products.sub_category', $subCategory);
        }

        if ($stockStatus === 'available') {
            $query->whereRaw('GREATEST(0, stocks.quantity_on_hand - COALESCE(stocks.quantity_damaged, 0)) > 0');
        } elseif ($stockStatus === 'has_bs') {
            $query->where('stocks.quantity_damaged', '>', 0);
        } elseif ($stockStatus === 'empty') {
            $query->whereRaw('GREATEST(0, stocks.quantity_on_hand - COALESCE(stocks.quantity_damaged, 0)) <= 0');
        }

        if (!empty($searchQuery)) {
            $escaped = str_replace(['%', '_'], ['\\%', '\\_'], $searchQuery);
            $query->where(function ($q) use ($escaped) {
                $q->where('products.sku', 'like', "%{$escaped}%")
                  ->orWhere('products.barcode', 'like', "%{$escaped}%")
                  ->orWhere('products.name', 'like', "%{$escaped}%")
                  ->orWhere('categories.name', 'like', "%{$escaped}%");
            });
        }

        $stocks = $query->select([
            'categories.name as category_name',
            'products.sub_category',
            'stocks.quantity_on_hand',
            'stocks.quantity_damaged',
            'stocks.cost_price_tax as stock_cost_price_tax',
            'products.cost_price_tax as prod_cost_price_tax',
            'products.cost_price as prod_cost_price',
            'sb.batch_valuation',
        ])->get();
        
        $data = [];
        $grandTotalSalableQty = 0;
        $grandTotalBsQty = 0;
        $grandTotalPhysicalQty = 0;
        $grandTotalSalableValuation = 0;
        $grandTotalBsValuation = 0;
        $grandTotalPhysicalValuation = 0;
        
        foreach ($stocks as $stock) {
            $catName = !empty($stock->category_name) ? $stock->category_name : 'Tanpa Kategori';
            $subCatName = !empty($stock->sub_category) ? $stock->sub_category : 'General';
            $key = $catName . '|' . $subCatName;
            
            if (!isset($data[$key])) {
                $data[$key] = [
                    'kategori' => $catName,
                    'sub_kategori' => $subCatName,
                    'salable_qty' => 0,
                    'damaged_qty' => 0,
                    'total_qty' => 0,
                    'salable_valuation' => 0,
                    'damaged_valuation' => 0,
                    'total_valuation' => 0,
                ];
            }
            
            $physicalQty = (float) $stock->quantity_on_hand;
            $damagedQty = (float) ($stock->quantity_damaged ?? 0);
            $salableQty = max(0, $physicalQty - $damagedQty);
            $batchVal = (float) ($stock->batch_valuation ?? 0);

            if ($physicalQty > 0 && $batchVal > 0) {
                $unitCost = $batchVal / $physicalQty;
            } else {
                $costPriceTax = (float) ($stock->stock_cost_price_tax > 0 
                    ? $stock->stock_cost_price_tax 
                    : ($stock->prod_cost_price_tax ?? $stock->prod_cost_price ?? 0));
                $unitCost = $costPriceTax;
            }
            
            $salableVal = $salableQty * $unitCost;
            $damagedVal = $damagedQty * $unitCost;
            $totalVal = $physicalQty * $unitCost;

            if ($stockStatus === 'has_bs') {
                $data[$key]['salable_qty'] = 0;
                $data[$key]['damaged_qty'] += $damagedQty;
                $data[$key]['total_qty'] += $damagedQty;
                $data[$key]['salable_valuation'] = 0;
                $data[$key]['damaged_valuation'] += $damagedVal;
                $data[$key]['total_valuation'] += $damagedVal;

                $grandTotalBsQty += $damagedQty;
                $grandTotalPhysicalQty += $damagedQty;
                $grandTotalBsValuation += $damagedVal;
                $grandTotalPhysicalValuation += $damagedVal;
            } else {
                $data[$key]['salable_qty'] += $salableQty;
                $data[$key]['damaged_qty'] += $damagedQty;
                $data[$key]['total_qty'] += $physicalQty;
                $data[$key]['salable_valuation'] += $salableVal;
                $data[$key]['damaged_valuation'] += $damagedVal;
                $data[$key]['total_valuation'] += $totalVal;

                $grandTotalSalableQty += $salableQty;
                $grandTotalBsQty += $damagedQty;
                $grandTotalPhysicalQty += $physicalQty;
                $grandTotalSalableValuation += $salableVal;
                $grandTotalBsValuation += $damagedVal;
                $grandTotalPhysicalValuation += $totalVal;
            }
        }

        // Hitung rata-rata harga beli
        foreach ($data as $key => $row) {
            if ($stockStatus === 'has_bs') {
                if ($row['damaged_qty'] > 0) {
                    $data[$key]['avg_price'] = $row['damaged_valuation'] / $row['damaged_qty'];
                } else {
                    $data[$key]['avg_price'] = 0;
                }
            } else {
                if ($row['total_qty'] > 0) {
                    $data[$key]['avg_price'] = $row['total_valuation'] / $row['total_qty'];
                } else {
                    $data[$key]['avg_price'] = 0;
                }
            }
        }

        // Sort and group by category
        usort($data, function($a, $b) {
            $cmp = strcmp($a['kategori'], $b['kategori']);
            if ($cmp === 0) {
                return strcmp($a['sub_kategori'], $b['sub_kategori']);
            }
            return $cmp;
        });
        
        $groupedData = [];
        foreach ($data as $row) {
            $groupedData[$row['kategori']][] = $row;
        }

        $period = date('d-m-Y H:i'); // Current time for recap
        $title = $stockStatus === 'has_bs' 
            ? 'Rekap Stok Barang BS / Karantina (Siap Retur)' 
            : 'Rekap Total Stok (Layak Jual + BS)';

        return view('print.reports.rekap-stok', [
            'groupedData' => $groupedData,
            'grandTotalSalableQty' => $grandTotalSalableQty,
            'grandTotalBsQty' => $grandTotalBsQty,
            'grandTotalQty' => $grandTotalPhysicalQty,
            'grandTotalSalableValuation' => $grandTotalSalableValuation,
            'grandTotalBsValuation' => $grandTotalBsValuation,
            'totalValuation' => $grandTotalPhysicalValuation,
            'stockStatus' => $stockStatus,
            'period' => $period,
            'title' => $title,
        ]);
    }

    private function printLaporanShiftKasir($filters)
    {
        $query = \App\Models\Shift::query()->with(['branch', 'user', 'terminal']);
        $query = $this->applyDateFilters($query, $filters, 'start_time', 'start_time'); // LaporanShiftKasir uses start_time and end_time
        
        if (auth()->user()->branch_id !== null) {
            $query->where('branch_id', auth()->user()->branch_id);
        } elseif (isset($filters['branch_id']['value']) && !empty($filters['branch_id']['value'])) {
            $query->where('branch_id', $filters['branch_id']['value']);
        }

        $shifts = $query->orderBy('start_time', 'desc')->get();
        $period = $this->getPeriodString($filters, 'start_time');

        $columns = ['Mulai', 'Selesai', 'Kasir', 'Terminal', 'Status', 'Saldo Awal', 'Pendapatan', 'Kas Harapan', 'Aktual', 'Selisih'];
        $rows = [];
        foreach ($shifts as $s) {
            $pendapatan = ($s->total_cash_sales ?? 0) + ($s->total_card_sales ?? 0);
            $kas_harapan = ($s->starting_cash ?? 0) + ($s->total_cash_sales ?? 0);
            $rows[] = [
                \Carbon\Carbon::parse($s->start_time)->format('d M H:i'),
                $s->end_time ? \Carbon\Carbon::parse($s->end_time)->format('d M H:i') : '-',
                $s->user ? $s->user->name : '-',
                $s->terminal ? $s->terminal->name : '-',
                ucfirst($s->status),
                number_format($s->starting_cash, 0, ',', '.'),
                number_format($pendapatan, 0, ',', '.'),
                number_format($kas_harapan, 0, ',', '.'),
                number_format($s->actual_cash, 0, ',', '.'),
                number_format($s->difference, 0, ',', '.')
            ];
        }

        return view('print.reports.generic', ['title' => 'Laporan Shift Kasir', 'period' => $period, 'columns' => $columns, 'rows' => $rows]);
    }

    private function printLaporanLabaRugi($filters)
    {
        $subquery = \Illuminate\Support\Facades\DB::table('transactions as t')
            ->select([
                't.id',
                't.local_transaction_id',
                't.transaction_date',
                't.branch_id',
                't.final_amount',
                't.payment_method',
                't.payment_details',
                \Illuminate\Support\Facades\DB::raw("'OFFLINE' as transaction_source"),
                \Illuminate\Support\Facades\DB::raw("COALESCE((
                    SELECT SUM(
                        CASE WHEN ti.quantity >= 0 THEN
                            COALESCE(
                                (SELECT SUM(sbd.quantity * sb.cost_price)
                                 FROM stock_batch_deductions sbd
                                 JOIN stock_batches sb ON sbd.stock_batch_id = sb.id
                                 WHERE sbd.transaction_item_id = ti.id), 0
                            )
                            + GREATEST(0, ti.quantity - COALESCE(
                                (SELECT SUM(sbd.quantity)
                                 FROM stock_batch_deductions sbd
                                 WHERE sbd.transaction_item_id = ti.id), 0
                            )) * COALESCE(NULLIF(st.cost_price_tax, 0), NULLIF(st.cost_price, 0), NULLIF(p.cost_price_tax, 0), p.cost_price, 0)
                        ELSE
                            -1 * (
                                COALESCE(
                                    (SELECT ABS(SUM(sbd.quantity * sb.cost_price))
                                     FROM stock_batch_deductions sbd
                                     JOIN stock_batches sb ON sbd.stock_batch_id = sb.id
                                     WHERE sbd.transaction_item_id = ti.id), 0
                                )
                                + GREATEST(0, ABS(ti.quantity) - COALESCE(
                                    (SELECT ABS(SUM(sbd.quantity))
                                     FROM stock_batch_deductions sbd
                                     WHERE sbd.transaction_item_id = ti.id), 0
                                )) * COALESCE(NULLIF(st.cost_price_tax, 0), NULLIF(st.cost_price, 0), NULLIF(p.cost_price_tax, 0), p.cost_price, 0)
                            )
                        END
                    )
                    FROM transaction_items ti
                    JOIN products p ON ti.product_id = p.id
                    LEFT JOIN stocks st ON st.product_id = p.id AND st.branch_id = t.branch_id
                    WHERE ti.transaction_id = t.id
                ), 0) as raw_cogs")
            ])
            ->where('t.is_voided', false)
            ->unionAll(
                \Illuminate\Support\Facades\DB::table('ecommerce_orders as eo')
                    ->select([
                        'eo.id',
                        'eo.id as local_transaction_id',
                        'eo.created_at as transaction_date',
                        'eo.branch_id',
                        'eo.total_amount as final_amount',
                        'eo.payment_method',
                        \Illuminate\Support\Facades\DB::raw("NULL as payment_details"),
                        \Illuminate\Support\Facades\DB::raw("'ONLINE' as transaction_source"),
                        \Illuminate\Support\Facades\DB::raw("COALESCE((
                            SELECT SUM(
                                COALESCE(
                                    (SELECT SUM(sbd.quantity * sb.cost_price)
                                     FROM stock_batch_deductions sbd
                                     JOIN stock_batches sb ON sbd.stock_batch_id = sb.id
                                     WHERE sbd.ecommerce_order_item_id = ei.id), 0
                                )
                                + GREATEST(0, ei.quantity - COALESCE(
                                    (SELECT SUM(sbd.quantity)
                                     FROM stock_batch_deductions sbd
                                     WHERE sbd.ecommerce_order_item_id = ei.id), 0
                                )) * COALESCE(NULLIF(st.cost_price_tax, 0), NULLIF(st.cost_price, 0), NULLIF(p.cost_price_tax, 0), p.cost_price, 0)
                            )
                            FROM ecommerce_order_items ei
                            JOIN products p ON ei.product_id = p.id
                            LEFT JOIN stocks st ON st.product_id = p.id AND st.branch_id = eo.branch_id
                            WHERE ei.ecommerce_order_id = eo.id
                        ), 0) as raw_cogs")
                    ])
                    ->where('eo.status', 'COMPLETED')
            );

        $query = Transaction::query()->fromSub($subquery, 'transactions');
        $query = $this->applyDateFilters($query, $filters, 'transaction_date');
        
        if (auth()->user()->branch_id !== null) {
            $query->where('branch_id', auth()->user()->branch_id);
        } elseif (isset($filters['branch_id']['value']) && !empty($filters['branch_id']['value'])) {
            $query->where('branch_id', $filters['branch_id']['value']);
        }

        if (isset($filters['transaction_source']['value']) && !empty($filters['transaction_source']['value'])) {
            $query->where('transaction_source', $filters['transaction_source']['value']);
        }
        
        $transactions = $query->orderBy('transaction_date', 'asc')->get();
        $period = $this->getPeriodString($filters);

        $columns = ['Tanggal', 'No Transaksi', 'Sumber', 'Omset/Pendapatan', 'HPP (Modal)', 'Laba Kotor'];
        $rows = [];
        $t_omset = 0; $t_hpp = 0; $t_laba = 0;

        foreach ($transactions as $t) {
            $pointPayment = 0.0;
            if (!empty($t->payment_details)) {
                $details = $t->payment_details;
                if (is_string($details)) $details = json_decode($details, true);
                if (is_array($details)) {
                    $pointPayment = (float) collect($details)->where('method', 'POINT')->sum('amount');
                }
            } elseif (strtoupper($t->payment_method) === 'POINT') {
                $pointPayment = (float) $t->final_amount;
            }
            $omset = (float) $t->final_amount - $pointPayment;
            $hpp = (float) $t->raw_cogs;
            $laba = $omset - $hpp;

            $t_omset += $omset; $t_hpp += $hpp; $t_laba += $laba;

            $rows[] = [
                \Carbon\Carbon::parse($t->transaction_date)->format('d M Y H:i'),
                $t->local_transaction_id,
                $t->transaction_source,
                number_format($omset, 0, ',', '.'),
                number_format($hpp, 0, ',', '.'),
                number_format($laba, 0, ',', '.')
            ];
        }
        $rows[] = ['<strong>TOTAL</strong>', '', '', '<strong>'.number_format($t_omset, 0, ',', '.').'</strong>', '<strong>'.number_format($t_hpp, 0, ',', '.').'</strong>', '<strong>'.number_format($t_laba, 0, ',', '.').'</strong>'];

        return view('print.reports.generic', [
            'title' => 'Laporan Laba Rugi (Estimasi)', 
            'period' => $period, 
            'columns' => $columns, 
            'rows' => $rows,
            'note' => 'Catatan: Nilai HPP yang tercantum pada laporan ini sudah termasuk PPN (HPP + PPN).'
        ]);
    }

    private function printLaporanBarangDijual($filters)
    {
        $query = \App\Models\AllSalesItem::query()->whereNotNull('product_id');
        
        if (auth()->user()->branch_id !== null) {
            $query->where('branch_id', auth()->user()->branch_id);
        } elseif (isset($filters['branch_id']['value']) && !empty($filters['branch_id']['value'])) {
            $query->where('branch_id', $filters['branch_id']['value']);
        }
        
        if (isset($filters['source']['value']) && !empty($filters['source']['value'])) {
            $query->where('source', $filters['source']['value']);
        }

        $query = $this->applyDateFilters($query, $filters, 'transaction_date', 'transaction_date');
        
        if (isset($filters['supplier_id']['value']) && !empty($filters['supplier_id']['value'])) {
            $query->whereHas('product', function($q) use ($filters) {
                $q->where('supplier_id', $filters['supplier_id']['value']);
            });
        }

        $productType = $filters['product_type']['value'] ?? 'physical';
        if ($productType === 'physical') {
            $query->whereHas('product', fn ($q) => $q->where(fn ($sub) => $sub->where('product_type', '!=', 'digital')->orWhereNull('product_type')));
        } elseif ($productType === 'digital') {
            $query->whereHas('product', fn ($q) => $q->where('product_type', 'digital'));
        }
        
        if ($searchQuery = request()->input('tableSearchQuery')) {
            $query->where(function($q) use ($searchQuery) {
                $q->where('transaction_number', 'like', "%{$searchQuery}%")
                  ->orWhereHas('product', fn($pq) => $pq->where('sku', 'like', "%{$searchQuery}%")->orWhere('name', 'like', "%{$searchQuery}%"));
            });
        }
        
        $query->with(['product', 'branch']);
        
        $items = $query->get();
        $period = $this->getPeriodString($filters);

        if (request('tab') === 'detail') {
            $columns = ['Tanggal', 'No Transaksi', 'Sumber', 'Cabang', 'SKU', 'Barcode', 'Produk', 'Qty Jual', 'Qty Retur', 'Harga Jual', 'Total'];
            $rows = [];
            $t_jual = 0; $t_retur = 0; $t_subtotal = 0;
            foreach($items as $i) {
                $qty_jual = $i->quantity > 0 ? (float)$i->quantity : 0;
                $qty_retur = $i->quantity < 0 ? abs((float)$i->quantity) : 0;
                $t_jual += $qty_jual;
                $t_retur += $qty_retur;
                $t_subtotal += (float)$i->subtotal;
                $rows[] = [
                    $i->transaction_date ? \Carbon\Carbon::parse($i->transaction_date)->format('d-m-Y H:i') : '-',
                    $i->transaction_number,
                    $i->source,
                    $i->branch ? $i->branch->name : '-',
                    $i->product ? $i->product->sku : '-',
                    $i->product ? $i->product->barcode : '-',
                    $i->product ? $i->product->name : '-',
                    $qty_jual,
                    $qty_retur,
                    number_format($i->unit_price, 0, ',', '.'),
                    number_format($i->subtotal, 0, ',', '.')
                ];
            }
            $rows[] = ['<strong>TOTAL</strong>', '', '', '', '', '', '', '<strong>'.$t_jual.'</strong>', '<strong>'.$t_retur.'</strong>', '', '<strong>'.number_format($t_subtotal, 0, ',', '.').'</strong>'];

            return view('print.reports.generic', [
                'title' => 'Laporan Barang Dijual (Detail Transaksi)', 
                'period' => $period, 
                'columns' => $columns, 
                'rows' => $rows
            ]);
        }

        $columns = ['SKU', 'Barcode', 'Produk', 'Qty Jual', 'Qty Retur', 'Harga Beli', 'Harga Jual', 'Total Beli', 'Total Jual'];
        $rows = [];
        
        $grouped = [];
        foreach($items as $i) {
            $product_id = $i->product_id;
            
            $cost_price = 0;
            $qty = abs($i->quantity);
            if ($qty > 0 && $i->total_cogs > 0) {
                $cost_price = $i->total_cogs / $qty;
            } else {
                $branch_id = $i->branch_id;
                if ($branch_id) {
                    $stock = \App\Models\Stock::where('product_id', $i->product_id)->where('branch_id', $branch_id)->first();
                    $cost_price = ($stock && $stock->cost_price_tax > 0) ? $stock->cost_price_tax : (($stock && $stock->cost_price > 0) ? $stock->cost_price : ($i->product ? ($i->product->cost_price_tax > 0 ? $i->product->cost_price_tax : $i->product->cost_price) : 0));
                } else {
                    $cost_price = $i->product ? ($i->product->cost_price_tax > 0 ? $i->product->cost_price_tax : $i->product->cost_price) : 0;
                }
            }

            if(!isset($grouped[$product_id])) {
                $grouped[$product_id] = [
                    'sku' => $i->product ? $i->product->sku : '-',
                    'barcode' => $i->product ? $i->product->barcode : '-',
                    'name' => $i->product ? $i->product->name : '-',
                    'qty_terjual' => 0,
                    'qty_retur' => 0,
                    'harga_beli' => $cost_price,
                    'harga_jual' => $i->unit_price,
                    'total_beli' => 0,
                    'total_jual' => 0,
                ];
            }
            
            $subtotal = ($i->unit_price - $i->discount_per_item) * $i->quantity;
            
            if ($i->quantity < 0) {
                $grouped[$product_id]['qty_retur'] += abs($i->quantity);
            } else {
                $grouped[$product_id]['qty_terjual'] += $i->quantity;
            }
            
            $grouped[$product_id]['total_beli'] += ($cost_price * $i->quantity);
            $grouped[$product_id]['total_jual'] += $subtotal;
        }

        $t_terjual = 0; $t_retur = 0; $t_beli = 0; $t_jual = 0;
        
        usort($grouped, function($a, $b) {
            return strcmp($a['name'], $b['name']);
        });

        foreach($grouped as $g) {
            $t_terjual += $g['qty_terjual'];
            $t_retur += $g['qty_retur'];
            $t_beli += $g['total_beli'];
            $t_jual += $g['total_jual'];
            
            $rows[] = [
                $g['sku'],
                $g['barcode'],
                '<div style="max-width: 150px; word-wrap: break-word; white-space: normal;">' . $g['name'] . '</div>',
                $g['qty_terjual'],
                $g['qty_retur'],
                number_format($g['harga_beli'], 0, ',', '.'),
                number_format($g['harga_jual'], 0, ',', '.'),
                number_format($g['total_beli'], 0, ',', '.'),
                number_format($g['total_jual'], 0, ',', '.')
            ];
        }

        $summaryBox = [
            'Total Qty Jual' => $t_terjual,
            'Total Qty Retur' => $t_retur,
            'Total Nilai Beli (Net)' => 'Rp ' . number_format($t_beli, 0, ',', '.'),
            'Total Nilai Jual (Net)' => 'Rp ' . number_format($t_jual, 0, ',', '.'),
            'Estimasi Laba Kotor' => 'Rp ' . number_format($t_jual - $t_beli, 0, ',', '.')
        ];

        return view('print.reports.generic', [
            'title' => 'Laporan Barang Dijual', 
            'period' => $period, 
            'columns' => $columns, 
            'rows' => $rows,
            'summaryBox' => $summaryBox
        ]);
    }

    private function printLaporanJasaTerjual($filters)
    {
        $query = \App\Models\TransactionItem::query()->whereHas('transaction', function($q) use ($filters) { 
            $q->where('is_voided', false);
            
            if (auth()->user()->branch_id !== null) {
                $q->where('branch_id', auth()->user()->branch_id);
            } elseif (isset($filters['branch_id']['value']) && !empty($filters['branch_id']['value'])) {
                $q->where('branch_id', $filters['branch_id']['value']);
            }

            $q = $this->applyDateFilters($q, $filters, 'transaction_date', 'transaction_date');
        })->whereNotNull('service_id')->with(['service', 'transaction', 'transaction.branch']);
        
        if ($searchQuery = request()->input('tableSearchQuery')) {
            $query->where(function($q) use ($searchQuery) {
                $q->whereHas('transaction', fn($tq) => $tq->where('receipt_number', 'like', "%{$searchQuery}%")->orWhere('local_transaction_id', 'like', "%{$searchQuery}%"))
                  ->orWhereHas('service', fn($sq) => $sq->where('code', 'like', "%{$searchQuery}%")->orWhere('name', 'like', "%{$searchQuery}%"));
            });
        }

        $items = $query->get();
        $period = $this->getPeriodString($filters);

        if (request('tab') === 'rekap') {
            $grouped = [];
            foreach ($items as $i) {
                $sid = $i->service_id;
                if (!isset($grouped[$sid])) {
                    $grouped[$sid] = [
                        'code' => $i->service ? $i->service->code : '-',
                        'name' => $i->service ? $i->service->name : '-',
                        'price' => $i->service ? (float)$i->service->price : (float)$i->unit_price,
                        'qty' => 0,
                        'total_penjualan' => 0,
                    ];
                }
                $subtotal = ($i->unit_price - $i->discount_per_item) * $i->quantity;
                $grouped[$sid]['qty'] += $i->quantity;
                $grouped[$sid]['total_penjualan'] += $subtotal;
            }

            usort($grouped, fn($a, $b) => strcmp($a['name'], $b['name']));

            $columns = ['Kode Jasa', 'Nama Jasa', 'Tarif Master', 'Total Qty Terjual', 'Total Penjualan (Net)'];
            $rows = [];
            $t_qty = 0;
            $t_penjualan = 0;
            foreach ($grouped as $g) {
                $t_qty += $g['qty'];
                $t_penjualan += $g['total_penjualan'];
                $rows[] = [
                    $g['code'],
                    $g['name'],
                    number_format($g['price'], 0, ',', '.'),
                    number_format($g['qty'], 0, ',', '.'),
                    number_format($g['total_penjualan'], 0, ',', '.'),
                ];
            }
            $rows[] = [
                '<strong>TOTAL</strong>',
                '',
                '',
                '<strong>' . number_format($t_qty, 0, ',', '.') . '</strong>',
                '<strong>' . number_format($t_penjualan, 0, ',', '.') . '</strong>',
            ];

            $summaryBox = [
                'Total Jenis Jasa' => count($grouped),
                'Total Qty Terjual' => number_format($t_qty, 0, ',', '.'),
                'Total Penjualan Jasa' => 'Rp ' . number_format($t_penjualan, 0, ',', '.'),
            ];

            return view('print.reports.generic', [
                'title' => 'Laporan Rekap Jasa Terjual',
                'period' => $period,
                'columns' => $columns,
                'rows' => $rows,
                'summaryBox' => $summaryBox,
            ]);
        }

        $columns = ['Tanggal', 'No Transaksi', 'Cabang', 'Kode Jasa', 'Nama Jasa', 'Qty', 'Harga Satuan', 'Diskon', 'Total Penjualan'];
        $rows = [];
        $t_qty = 0; $t_penjualan = 0;
        foreach($items as $i) {
            $subtotal = ($i->unit_price - $i->discount_per_item) * $i->quantity;
            $t_qty += $i->quantity;
            $t_penjualan += $subtotal;
            $noTrans = !empty($i->transaction?->receipt_number) 
                ? $i->transaction->receipt_number 
                : (!empty($i->transaction?->local_transaction_id) 
                    ? $i->transaction->local_transaction_id 
                    : strtoupper(substr($i->transaction_id ?? '', 0, 8)));
            $rows[] = [
                $i->transaction ? \Carbon\Carbon::parse($i->transaction->transaction_date)->format('d-m-Y H:i') : '-',
                $noTrans,
                $i->transaction?->branch?->name ?? '-',
                $i->service ? $i->service->code : '-',
                $i->service ? $i->service->name : '-',
                number_format($i->quantity, 0, ',', '.'),
                number_format($i->unit_price, 0, ',', '.'),
                number_format($i->discount_per_item, 0, ',', '.'),
                number_format($subtotal, 0, ',', '.')
            ];
        }
        $rows[] = [
            '<strong>TOTAL</strong>', '', '', '', '',
            '<strong>'.number_format($t_qty, 0, ',', '.').'</strong>', '', '',
            '<strong>'.number_format($t_penjualan, 0, ',', '.').'</strong>'
        ];

        return view('print.reports.generic', ['title' => 'Laporan Jasa Terjual', 'period' => $period, 'columns' => $columns, 'rows' => $rows]);
    }

    private function printLaporanBarangDibeli($filters)
    {
        $query = \App\Models\GoodsReceiptItem::query()->whereHas('goodsReceipt', function($q) use ($filters) {
            $q = $this->applyDateFilters($q, $filters, 'receipt_date', 'receipt_date');
            if (auth()->user()->branch_id !== null) {
                $q->where('branch_id', auth()->user()->branch_id);
            } elseif (isset($filters['branch_id']['value']) && !empty($filters['branch_id']['value'])) {
                $q->where('branch_id', $filters['branch_id']['value']);
            }
        })->with(['product', 'product.supplier', 'goodsReceipt', 'goodsReceipt.supplier', 'goodsReceipt.purchaseOrder']);

        if (isset($filters['supplier_id']['value']) && !empty($filters['supplier_id']['value'])) {
            $suppId = $filters['supplier_id']['value'];
            $query->where(function($q) use ($suppId) {
                $q->whereHas('goodsReceipt', fn($gq) => $gq->where('supplier_id', $suppId))
                  ->orWhereHas('product', fn($pq) => $pq->where('supplier_id', $suppId));
            });
        }

        if ($searchQuery = request()->input('tableSearchQuery')) {
            $query->where(function($q) use ($searchQuery) {
                $q->whereHas('goodsReceipt', fn($gq) => $gq->where('receipt_number', 'like', "%{$searchQuery}%")->orWhereHas('supplier', fn($sq) => $sq->where('name', 'like', "%{$searchQuery}%")))
                  ->orWhereHas('product', fn($pq) => $pq->where('sku', 'like', "%{$searchQuery}%")->orWhere('barcode', 'like', "%{$searchQuery}%")->orWhere('name', 'like', "%{$searchQuery}%"));
            });
        }

        $items = $query->get();
        $period = $this->getPeriodString($filters, 'receipt_date');

        if (request('tab') === 'rekap') {
            $grouped = [];
            foreach($items as $i) {
                $pid = $i->product_id;
                if (!isset($grouped[$pid])) {
                    $grouped[$pid] = [
                        'sku' => $i->product ? $i->product->sku : '-',
                        'barcode' => $i->product ? $i->product->barcode : '-',
                        'name' => $i->product ? $i->product->name : '-',
                        'supplier' => ($i->goodsReceipt && $i->goodsReceipt->supplier) ? $i->goodsReceipt->supplier->name : ($i->product?->supplier?->name ?? '-'),
                        'qty_po' => 0,
                        'qty_received' => 0,
                        'subtotal' => 0,
                    ];
                }
                $grouped[$pid]['qty_po'] += (int) ($i->quantity_ordered ?? 0);
                $grouped[$pid]['qty_received'] += (int) ($i->quantity_received ?? 0);
                $grouped[$pid]['subtotal'] += (float) ($i->subtotal ?? 0);
            }

            usort($grouped, fn($a, $b) => strcmp($a['name'], $b['name']));

            $columns = ['SKU', 'Barcode', 'Produk', 'Supplier', 'Qty PO', 'Qty Terima', 'Harga Rata-Rata', 'Total Pembelian'];
            $rows = [];
            $t_po = 0; $t_qty = 0; $t_subtotal = 0;
            foreach($grouped as $g) {
                $t_po += $g['qty_po'];
                $t_qty += $g['qty_received'];
                $t_subtotal += $g['subtotal'];
                $avg_price = $g['qty_received'] > 0 ? ($g['subtotal'] / $g['qty_received']) : 0;
                $rows[] = [
                    $g['sku'],
                    $g['barcode'],
                    $g['name'],
                    $g['supplier'],
                    $g['qty_po'],
                    $g['qty_received'],
                    number_format($avg_price, 0, ',', '.'),
                    number_format($g['subtotal'], 0, ',', '.')
                ];
            }
            $rows[] = ['<strong>TOTAL</strong>', '', '', '', '<strong>'.$t_po.'</strong>', '<strong>'.$t_qty.'</strong>', '', '<strong>'.number_format($t_subtotal, 0, ',', '.').'</strong>'];

            return view('print.reports.generic', ['title' => 'Laporan Barang Dibeli (Rekap Per Barang)', 'period' => $period, 'columns' => $columns, 'rows' => $rows]);
        }

        $columns = ['Tanggal', 'No Penerimaan', 'No PO', 'Supplier', 'SKU', 'Barcode', 'Produk', 'Qty PO', 'Qty Terima', 'Harga Beli', 'Total'];
        $rows = [];
        $t_po = 0; $t_qty = 0; $t_total = 0;
        foreach($items as $i) {
            $qty_po = (int) ($i->quantity_ordered ?? 0);
            $qty = (int) ($i->quantity_received ?? 0);
            $t_po += $qty_po;
            $t_qty += $qty;
            $t_total += $i->subtotal;
            $rows[] = [
                $i->goodsReceipt ? \Carbon\Carbon::parse($i->goodsReceipt->receipt_date)->format('d-m-Y') : '-',
                $i->goodsReceipt ? $i->goodsReceipt->receipt_number : '-',
                ($i->goodsReceipt && $i->goodsReceipt->purchaseOrder) ? $i->goodsReceipt->purchaseOrder->po_number : '-',
                ($i->goodsReceipt && $i->goodsReceipt->supplier) ? $i->goodsReceipt->supplier->name : '-',
                $i->product ? $i->product->sku : '-',
                $i->product ? $i->product->barcode : '-',
                $i->product ? $i->product->name : '-',
                $qty_po,
                $qty,
                number_format($i->unit_price, 0, ',', '.'),
                number_format($i->subtotal, 0, ',', '.')
            ];
        }
        $rows[] = ['<strong>TOTAL</strong>', '', '', '', '', '', '', '<strong>'.$t_po.'</strong>', '<strong>'.$t_qty.'</strong>', '', '<strong>'.number_format($t_total, 0, ',', '.').'</strong>'];

        return view('print.reports.generic', ['title' => 'Laporan Barang Dibeli (Detail Transaksi)', 'period' => $period, 'columns' => $columns, 'rows' => $rows]);
    }

    private function printLaporanStokOpnameRingkas($filters)
    {
        $query = \App\Models\StockOpnameSession::query()->with(['branch', 'creator', 'approver']);
        $query = $this->applyDateFilters($query, $filters, 'opname_date', 'date_filter');
        
        if (auth()->user()->branch_id !== null) {
            $query->where('branch_id', auth()->user()->branch_id);
        } elseif (isset($filters['branch_id']['value']) && !empty($filters['branch_id']['value'])) {
            $query->where('branch_id', $filters['branch_id']['value']);
        }
        
        if (isset($filters['status']['value']) && !empty($filters['status']['value'])) {
            $query->where('status', $filters['status']['value']);
        }
        
        if ($searchQuery = request()->input('tableSearchQuery')) {
            $query->where('session_number', 'like', "%{$searchQuery}%");
        }
        
        $sessions = $query->with(['branch', 'rackSessions', 'items.product', 'items.rackSession.rack'])
            ->orderBy('created_at', 'desc')
            ->get();
        $period = $this->getPeriodString($filters, 'date_filter');

        $columns = ['No Sesi', 'Cabang', 'Tgl Opname', 'Status', 'Progress Hitung', 'Item Selisih', 'Nominal (+)', 'Nominal (-)'];
        $rows = [];
        
        $grandTotalPlus = 0;
        $grandTotalMinus = 0;
        $grandTotalItems = 0;
        
        foreach ($sessions as $s) {
            $c1 = $s->count1_progress;
            $c2 = $s->count2_progress;
            
            $summary = $s->getProductSummary();
            $grandTotalItems += count($summary);
            
            $nominals = $s->getDiscrepancyNominals();
            $totalNominalPlus = (float) ($nominals['plus'] ?? 0);
            $totalNominalMinus = (float) ($nominals['minus'] ?? 0);
            
            $grandTotalPlus += $totalNominalPlus;
            $grandTotalMinus += $totalNominalMinus;
            
            $rows[] = [
                $s->session_number,
                $s->branch ? $s->branch->name : 'Pusat / Global',
                \Carbon\Carbon::parse($s->opname_date)->format('d M Y'),
                $s->status,
                "H1: {$c1['done']}/{$c1['total']} | H2: {$c2['done']}/{$c2['total']}",
                $s->discrepancy_count,
                number_format($totalNominalPlus, 0, ',', '.'),
                number_format($totalNominalMinus, 0, ',', '.')
            ];
        }

        $summaryBox = [
            'Total Sesi Opname' => count($sessions) . ' Sesi',
            'Total Item Diopname' => $grandTotalItems . ' Item',
            'Total Nominal (+)' => 'Rp ' . number_format($grandTotalPlus, 0, ',', '.'),
            'Total Nominal (-)' => 'Rp ' . number_format($grandTotalMinus, 0, ',', '.')
        ];

        return view('print.reports.generic', [
            'title' => 'Laporan Stok Opname (Ringkas)', 
            'period' => $period, 
            'columns' => $columns, 
            'rows' => $rows,
            'summaryBox' => $summaryBox
        ]);
    }

    private function printLaporanStokOpnameDetail($filters)
    {
        $query = \App\Models\StockOpnameItem::query()->with(['session.branch', 'product', 'rackSession.rack']);
        $query = $this->applyDateFilters($query, $filters, 'session.opname_date', 'date_filter');
        
        // Filter by branch
        if (auth()->user()->branch_id !== null) {
            $query->whereHas('session', fn($q) => $q->where('branch_id', auth()->user()->branch_id));
        } elseif (isset($filters['branch_id']['value']) && !empty($filters['branch_id']['value'])) {
            $query->whereHas('session', fn($q) => $q->where('branch_id', $filters['branch_id']['value']));
        }
        
        if (isset($filters['status']['value']) && !empty($filters['status']['value'])) {
            $query->where('status', $filters['status']['value']);
        }

        if ($searchQuery = request()->input('tableSearchQuery')) {
            $query->where(function($q) use ($searchQuery) {
                $q->whereHas('session', fn($sq) => $sq->where('session_number', 'like', "%{$searchQuery}%"))
                  ->orWhereHas('rackSession.rack', fn($rq) => $rq->where('rack_code', 'like', "%{$searchQuery}%"))
                  ->orWhereHas('product', fn($pq) => $pq->where('sku', 'like', "%{$searchQuery}%")->orWhere('name', 'like', "%{$searchQuery}%"));
            });
        }

        $items = $query->with(['product', 'session.branch', 'rackSession.rack'])->orderBy('created_at', 'desc')->get();
        $period = $this->getPeriodString($filters, 'date_filter');

        $columns = ['No Sesi', 'Cabang', 'Rak', 'SKU', 'Barcode', 'Barang', 'Stok Sistem', 'Mutasi SO', 'Hitung 1', 'Hitung 2', 'Akhir', 'S.Plus', 'Nom.Plus', 'S.Minus', 'Nom.Minus'];
        $rows = [];
        
        $grandTotalPlus = 0;
        $grandTotalMinus = 0;
        
        // Batch preload deltas from external logs and stock prices in 2 fast queries
        \App\Models\StockOpnameItem::preloadDeltasAndPricesForItems($items);
        
        foreach ($items as $i) {
            $delta = (float) $i->delta_during_session;
            $adjustedSys = (float) $i->system_quantity + $delta;

            $selisih = 0;
            if ($i->final_quantity !== null) {
                $selisih = $i->final_quantity - $adjustedSys;
            } elseif ($i->count2_quantity !== null) {
                $selisih = $i->count2_quantity - $adjustedSys;
            } elseif ($i->count1_quantity !== null) {
                $selisih = $i->count1_quantity - $adjustedSys;
            }
            
            $nominalPlus = 0;
            $nominalMinus = 0;
            if ($selisih != 0) {
                $price = $i->getCostPrice();
                
                if ($selisih > 0) {
                    $nominalPlus = $selisih * $price;
                } else {
                    $nominalMinus = abs($selisih) * $price;
                }
            }
            
            $grandTotalPlus += $nominalPlus;
            $grandTotalMinus += $nominalMinus;

            $mutasiStr = '-';
            if ($delta != 0) {
                $mutasiStr = ($delta > 0 ? '+' : '') . $delta;
            }
            
            $rows[] = [
                $i->session ? $i->session->session_number : '-',
                ($i->session && $i->session->branch) ? $i->session->branch->name : 'Pusat',
                ($i->rackSession && $i->rackSession->rack) ? $i->rackSession->rack->rack_code : '-',
                $i->product ? $i->product->sku : '-',
                $i->product ? $i->product->barcode : '-',
                $i->product ? $i->product->name : '-',
                (float)$i->system_quantity,
                $mutasiStr,
                $i->count1_quantity !== null ? (float)$i->count1_quantity : '-',
                $i->count2_quantity !== null ? (float)$i->count2_quantity : '-',
                $i->final_quantity !== null ? (float)$i->final_quantity : '-',
                $selisih > 0 ? $selisih : '-',
                $nominalPlus > 0 ? number_format($nominalPlus, 0, ',', '.') : '-',
                $selisih < 0 ? abs($selisih) : '-',
                $nominalMinus > 0 ? number_format($nominalMinus, 0, ',', '.') : '-'
            ];
        }

        $summaryBox = [
            'Total Item Teropname' => count($items) . ' Item',
            'Total Nominal (+)' => 'Rp ' . number_format($grandTotalPlus, 0, ',', '.'),
            'Total Nominal (-)' => 'Rp ' . number_format($grandTotalMinus, 0, ',', '.')
        ];

        return view('print.reports.generic', [
            'title' => 'Laporan Stok Opname (Detail)', 
            'period' => $period, 
            'columns' => $columns, 
            'rows' => $rows,
            'summaryBox' => $summaryBox
        ]);
    }

    private function printPesananPembelian($filters)
    {
        $query = \App\Models\PurchaseOrder::query()->with(['supplier', 'branch']);
        $query = $this->applyDateFilters($query, $filters, 'po_date', 'date_filter');
        
        if (auth()->user()->branch_id !== null) {
            $query->where('branch_id', auth()->user()->branch_id);
        } elseif (isset($filters['branch_id']['value']) && !empty($filters['branch_id']['value'])) {
            $query->where('branch_id', $filters['branch_id']['value']);
        }

        if ($searchQuery = request()->input('tableSearchQuery')) {
            $query->where(function($q) use ($searchQuery) {
                $q->where('po_number', 'like', "%{$searchQuery}%")
                  ->orWhereHas('supplier', fn($sq) => $sq->where('name', 'like', "%{$searchQuery}%"))
                  ->orWhereHas('branch', fn($bq) => $bq->where('name', 'like', "%{$searchQuery}%"));
            });
        }

        $orders = $query->orderBy('po_date', 'desc')->get();
        $period = $this->getPeriodString($filters, 'date_filter');

        $columns = ['Tanggal PO', 'No. PO', 'Supplier', 'Cabang', 'Total', 'Status'];
        $rows = [];
        $t_total = 0;
        foreach ($orders as $o) {
            $t_total += $o->total_amount;
            $rows[] = [
                \Carbon\Carbon::parse($o->po_date)->format('d-m-Y'),
                $o->po_number,
                $o->supplier ? $o->supplier->name : '-',
                $o->branch ? $o->branch->name : 'Pusat',
                number_format($o->total_amount, 0, ',', '.'),
                strtoupper($o->status)
            ];
        }
        $rows[] = ['<strong>TOTAL</strong>', '', '', '', '<strong>Rp ' . number_format($t_total, 0, ',', '.') . '</strong>', ''];

        if (request()->query('format') === 'excel') {
            return $this->exportExcelHtml('Daftar Pesanan Pembelian', $period, $columns, $rows);
        }

        return view('print.reports.generic', ['title' => 'Daftar Pesanan Pembelian', 'period' => $period, 'columns' => $columns, 'rows' => $rows]);
    }

    private function printPenerimaanBarang($filters)
    {
        $query = \App\Models\GoodsReceipt::query()->with(['supplier', 'branch']);
        $query = $this->applyDateFilters($query, $filters, 'receipt_date', 'date_filter');
        
        if (auth()->user()->branch_id !== null) {
            $query->where('branch_id', auth()->user()->branch_id);
        } elseif (isset($filters['branch_id']['value']) && !empty($filters['branch_id']['value'])) {
            $query->where('branch_id', $filters['branch_id']['value']);
        }

        if ($searchQuery = request()->input('tableSearchQuery')) {
            $query->where(function($q) use ($searchQuery) {
                $q->where('receipt_number', 'like', "%{$searchQuery}%")
                  ->orWhereHas('supplier', fn($sq) => $sq->where('name', 'like', "%{$searchQuery}%"))
                  ->orWhereHas('branch', fn($bq) => $bq->where('name', 'like', "%{$searchQuery}%"))
                  ->orWhereHas('purchaseOrder', fn($pq) => $pq->where('po_number', 'like', "%{$searchQuery}%"));
            });
        }

        $receipts = $query->orderBy('receipt_date', 'desc')->get();
        $period = $this->getPeriodString($filters, 'date_filter');

        $columns = ['Tgl Terima', 'No. Terima', 'No. PO', 'Supplier', 'Cabang', 'Total', 'Status'];
        $rows = [];
        $t_total = 0;
        foreach ($receipts as $r) {
            $t_total += $r->total_amount;
            $rows[] = [
                \Carbon\Carbon::parse($r->receipt_date)->format('d-m-Y'),
                $r->receipt_number,
                $r->purchaseOrder ? $r->purchaseOrder->po_number : '-',
                $r->supplier ? $r->supplier->name : '-',
                $r->branch ? $r->branch->name : 'Pusat',
                number_format($r->total_amount, 0, ',', '.'),
                strtoupper($r->status)
            ];
        }
        $rows[] = ['<strong>TOTAL</strong>', '', '', '', '', '<strong>Rp ' . number_format($t_total, 0, ',', '.') . '</strong>', ''];

        if (request()->query('format') === 'excel') {
            return $this->exportExcelHtml('Daftar Penerimaan Barang', $period, $columns, $rows);
        }

        return view('print.reports.generic', ['title' => 'Daftar Penerimaan Barang', 'period' => $period, 'columns' => $columns, 'rows' => $rows]);
    }

    private function printReturPembelian($filters)
    {
        $query = \App\Models\PurchaseReturn::query()->with(['supplier', 'branch']);
        $query = $this->applyDateFilters($query, $filters, 'return_date', 'date_filter');
        
        if (auth()->user()->branch_id !== null) {
            $query->where('branch_id', auth()->user()->branch_id);
        } elseif (isset($filters['branch_id']['value']) && !empty($filters['branch_id']['value'])) {
            $query->where('branch_id', $filters['branch_id']['value']);
        }

        if ($searchQuery = request()->input('tableSearchQuery')) {
            $query->where(function($q) use ($searchQuery) {
                $q->where('return_number', 'like', "%{$searchQuery}%")
                  ->orWhereHas('supplier', fn($sq) => $sq->where('name', 'like', "%{$searchQuery}%"))
                  ->orWhereHas('branch', fn($bq) => $bq->where('name', 'like', "%{$searchQuery}%"));
            });
        }

        $returns = $query->orderBy('return_date', 'desc')->get();
        $period = $this->getPeriodString($filters, 'date_filter');

        $columns = ['Tgl Retur', 'No. Retur', 'Supplier', 'Cabang', 'Total', 'Status'];
        $rows = [];
        $t_total = 0;
        foreach ($returns as $r) {
            $t_total += $r->total_amount;
            $rows[] = [
                \Carbon\Carbon::parse($r->return_date)->format('d-m-Y'),
                $r->return_number,
                $r->supplier ? $r->supplier->name : '-',
                $r->branch ? $r->branch->name : 'Pusat',
                number_format($r->total_amount, 0, ',', '.'),
                strtoupper($r->status)
            ];
        }
        $rows[] = ['<strong>TOTAL</strong>', '', '', '', '<strong>Rp ' . number_format($t_total, 0, ',', '.') . '</strong>', ''];

        if (request()->query('format') === 'excel') {
            return $this->exportExcelHtml('Daftar Retur Pembelian', $period, $columns, $rows);
        }

        return view('print.reports.generic', ['title' => 'Daftar Retur Pembelian', 'period' => $period, 'columns' => $columns, 'rows' => $rows]);
    }

    private function printKoreksiStok($filters)
    {
        $query = \App\Models\StockAdjustment::query()->with(['branch', 'recorder', 'adjustmentReason']);
        $query = $this->applyDateFilters($query, $filters, 'adjustment_date', 'date_filter');
        
        if (auth()->user()->branch_id !== null) {
            $query->where('branch_id', auth()->user()->branch_id);
        } elseif (isset($filters['branch_id']['value']) && !empty($filters['branch_id']['value'])) {
            $query->where('branch_id', $filters['branch_id']['value']);
        }

        if ($searchQuery = request()->input('tableSearchQuery')) {
            $query->where(function($q) use ($searchQuery) {
                $q->where('adjustment_number', 'like', "%{$searchQuery}%")
                  ->orWhereHas('adjustmentReason', fn($sq) => $sq->where('name', 'like', "%{$searchQuery}%"))
                  ->orWhereHas('branch', fn($bq) => $bq->where('name', 'like', "%{$searchQuery}%"));
            });
        }

        $adjustments = $query->orderBy('adjustment_date', 'desc')->get();
        $period = $this->getPeriodString($filters, 'date_filter');

        $columns = ['Tgl Koreksi', 'Cabang', 'Sifat', 'Nominal (+)', 'Nominal (-)', 'Dibuat Oleh', 'Status'];
        $rows = [];
        $t_plus = 0;
        $t_minus = 0;
        foreach ($adjustments as $a) {
            $type = $a->adjustmentReason ? strtoupper($a->adjustmentReason->type) : 'PLUS';
            $sifat = $a->adjustmentReason ? $a->adjustmentReason->name : '-';
            
            $nominal_plus = ($type === 'PLUS') ? $a->total_value : 0;
            $nominal_minus = ($type === 'MINUS') ? $a->total_value : 0;
            
            $t_plus += $nominal_plus;
            $t_minus += $nominal_minus;
            
            $rows[] = [
                \Carbon\Carbon::parse($a->adjustment_date)->format('d-m-Y'),
                $a->branch ? $a->branch->name : 'Pusat',
                $sifat,
                $nominal_plus > 0 ? number_format($nominal_plus, 0, ',', '.') : '-',
                $nominal_minus > 0 ? number_format($nominal_minus, 0, ',', '.') : '-',
                $a->recorder ? $a->recorder->name : '-',
                strtoupper($a->status)
            ];
        }
        $rows[] = ['<strong>TOTAL</strong>', '', '', '<strong>Rp ' . number_format($t_plus, 0, ',', '.') . '</strong>', '<strong>Rp ' . number_format($t_minus, 0, ',', '.') . '</strong>', '', ''];

        if (request()->query('format') === 'excel') {
            return $this->exportExcelHtml('Daftar Koreksi Stok', $period, $columns, $rows);
        }

        return view('print.reports.generic', ['title' => 'Daftar Koreksi Stok', 'period' => $period, 'columns' => $columns, 'rows' => $rows]);
    }

    private function printStockTransfer($filters)
    {
        $query = \App\Models\StockTransfer::query()->with(['fromBranch', 'toBranch']);
        $query = $this->applyDateFilters($query, $filters, 'transfer_date', 'date_filter');
        
        if (auth()->user()->branch_id !== null) {
            $query->where(function($q) {
                $q->where('from_branch_id', auth()->user()->branch_id)
                  ->orWhere('to_branch_id', auth()->user()->branch_id);
            });
        } elseif (isset($filters['from_branch_id']['value']) && !empty($filters['from_branch_id']['value'])) {
            $query->where('from_branch_id', $filters['from_branch_id']['value']);
        }
        
        if ($searchQuery = request()->input('tableSearchQuery')) {
            $query->where(function($q) use ($searchQuery) {
                $q->where('reference_number', 'like', "%{$searchQuery}%")
                  ->orWhereHas('fromBranch', fn($bq) => $bq->where('name', 'like', "%{$searchQuery}%"))
                  ->orWhereHas('toBranch', fn($bq) => $bq->where('name', 'like', "%{$searchQuery}%"));
            });
        }
        
        $transfers = $query->orderBy('transfer_date', 'desc')->get();
        $period = $this->getPeriodString($filters, 'date_filter');

        $columns = ['Tgl Transfer', 'No. Transfer', 'Cabang Asal', 'Cabang Tujuan', 'Nominal', 'Status'];
        $rows = [];
        $t_total = 0;
        foreach ($transfers as $t) {
            $t_total += $t->total_amount;
            $rows[] = [
                \Carbon\Carbon::parse($t->transfer_date)->format('d-m-Y'),
                $t->reference_number,
                $t->fromBranch ? $t->fromBranch->name : 'Pusat',
                $t->toBranch ? $t->toBranch->name : 'Pusat',
                number_format($t->total_amount, 0, ',', '.'),
                strtoupper($t->status)
            ];
        }
        $rows[] = ['<strong>TOTAL</strong>', '', '', '', '<strong>Rp ' . number_format($t_total, 0, ',', '.') . '</strong>', ''];

        if (request()->query('format') === 'excel') {
            return $this->exportExcelHtml('Daftar Stock Transfer', $period, $columns, $rows);
        }

        return view('print.reports.generic', ['title' => 'Daftar Stock Transfer', 'period' => $period, 'columns' => $columns, 'rows' => $rows]);
    }

    private function printProduk($filters)
    {
        $user = \Illuminate\Support\Facades\Auth::user();
        $targetBranchId = null;

        if ($user && $user->branch_id) {
            $targetBranchId = $user->branch_id;
        } elseif (isset($filters['branch']['value']) && $filters['branch']['value'] !== '') {
            $targetBranchId = $filters['branch']['value'];
        }

        $search = request()->query('tableSearchQuery') ?? request()->query('search');

        return $this->exportProdukStream($filters, $targetBranchId, $search);
    }

    private function exportProdukStream($filters, $targetBranchId, $search)
    {
        @set_time_limit(300);

        $filename = 'laporan-produk-' . date('Ymd_His') . '.xlsx';
        $tempPath = tempnam(sys_get_temp_dir(), 'rpt_prod_') . '.xlsx';

        $options = new \OpenSpout\Writer\XLSX\Options();
        $writer = new \OpenSpout\Writer\XLSX\Writer($options);
        $writer->openToFile($tempPath);

        // Header styles
        $storeStyle = (new \OpenSpout\Common\Entity\Style\Style())->setFontBold()->setFontSize(13);
        $branchStyle = (new \OpenSpout\Common\Entity\Style\Style())->setFontBold()->setFontSize(11);
        $addressStyle = (new \OpenSpout\Common\Entity\Style\Style())->setFontSize(9);
        $titleStyle = (new \OpenSpout\Common\Entity\Style\Style())->setFontBold()->setFontSize(12);
        $periodStyle = (new \OpenSpout\Common\Entity\Style\Style())->setFontItalic()->setFontSize(10);

        $headerStyle = (new \OpenSpout\Common\Entity\Style\Style())
            ->setFontBold()
            ->setFontSize(10)
            ->setFontColor(\OpenSpout\Common\Entity\Style\Color::WHITE)
            ->setBackgroundColor('1E293B');

        $dataStyle = (new \OpenSpout\Common\Entity\Style\Style())->setFontSize(10);

        // Header info
        $org = \App\Models\Organization::first();
        $orgName = $org ? strtoupper($org->name) : 'SM INVENTORY';
        $orgAddress = $org ? $org->address : '';

        $branchModel = null;
        if ($targetBranchId) {
            $branchModel = \App\Models\Branch::find($targetBranchId);
        }
        $branchName = $branchModel ? strtoupper($branchModel->name) : '';
        $headerAddress = $branchModel ? $branchModel->address : $orgAddress;

        // 1. Header Information
        $writer->addRow(\OpenSpout\Common\Entity\Row::fromValues([$orgName], $storeStyle));
        if (!empty($branchName)) {
            $writer->addRow(\OpenSpout\Common\Entity\Row::fromValues([$branchName], $branchStyle));
        }
        if (!empty($headerAddress)) {
            $writer->addRow(\OpenSpout\Common\Entity\Row::fromValues([$headerAddress], $addressStyle));
        }
        $writer->addRow(\OpenSpout\Common\Entity\Row::fromValues([]));

        // 2. Report Title & Period
        $writer->addRow(\OpenSpout\Common\Entity\Row::fromValues(['DATA PRODUK'], $titleStyle));
        $writer->addRow(\OpenSpout\Common\Entity\Row::fromValues(['Periode : Semua Waktu'], $periodStyle));
        $writer->addRow(\OpenSpout\Common\Entity\Row::fromValues([]));

        // Branches to display
        $branchesToDisplay = [];
        if ($targetBranchId && $branchModel) {
            $branchesToDisplay[] = $branchModel;
        } else {
            $branchesToDisplay = \App\Models\Branch::orderBy('name')->get();
        }

        // Table Columns
        $columns = [
            'ID', 'Organisasi', 'SKU', 'Barcode', 'Nama Produk', 'Kategori', 'Sub Kategori', 
            'Supplier', 'Sub-Divisi', 'Harga Pokok', 'Harga Pokok (+Pajak)', 'Harga Jual', 
            'Margin Gol 1 (%)', 'Harga Jual 1', 'Qty Min Gol 1',
            'Margin Gol 2 (%)', 'Harga Jual 2', 'Qty Min Gol 2',
            'Margin Gol 3 (%)', 'Harga Jual 3', 'Qty Min Gol 3',
            'Bisa Pajak?', 'Satuan', 'Titik Pesan Ulang', 'Qty Pesan Ulang', 'Waktu Tunggu (Hari)',
            'Aktif?', 'E-Commerce Aktif?', 'Kategori E-Commerce', 'Tipe Produk', 'PPOB SKU', 'Berat (Gram)'
        ];

        foreach ($branchesToDisplay as $b) {
            $columns[] = 'QOH (' . $b->name . ')';
        }

        $headerCells = [];
        foreach ($columns as $col) {
            $headerCells[] = \OpenSpout\Common\Entity\Cell::fromValue($col, $headerStyle);
        }
        $writer->addRow(new \OpenSpout\Common\Entity\Row($headerCells));

        // Build Optimized DB Query
        $query = \Illuminate\Support\Facades\DB::table('products as p')
            ->leftJoin('categories as c', 'c.id', '=', 'p.category_id')
            ->leftJoin('suppliers as s', 's.id', '=', 'p.supplier_id')
            ->leftJoin('supplier_divisions as sd', 'sd.id', '=', 'p.supplier_division_id')
            ->leftJoin('organizations as o', 'o.id', '=', 'p.organization_id');

        // Apply TernaryFilter for is_active
        if (isset($filters['is_active']['value']) && $filters['is_active']['value'] !== '') {
            $query->where('p.is_active', $filters['is_active']['value']);
        } elseif (isset($filters['is_active']['isActive']) && $filters['is_active']['isActive'] !== '') {
            $query->where('p.is_active', $filters['is_active']['isActive']);
        }

        // Apply Supplier & Sub Division Filter
        $supplierId = $filters['supplier']['supplier_id'] ?? $filters['supplier_id']['value'] ?? null;
        if (!empty($supplierId)) {
            $query->where('p.supplier_id', $supplierId);
        }

        $divisionId = $filters['supplier']['supplier_division_id'] ?? $filters['supplier_division_id']['value'] ?? null;
        if (!empty($divisionId)) {
            if ($divisionId === 'unassigned') {
                $query->whereNull('p.supplier_division_id');
            } else {
                $query->where('p.supplier_division_id', $divisionId);
            }
        }

        // Apply Category & Sub Category Filter
        $categoryId = $filters['category']['category_id'] ?? $filters['category_id']['value'] ?? null;
        if (!empty($categoryId)) {
            $query->where('p.category_id', $categoryId);
        }

        $subCategory = $filters['category']['sub_category'] ?? $filters['sub_category']['value'] ?? null;
        if (!empty($subCategory)) {
            $query->where('p.sub_category', $subCategory);
        }

        // Apply SelectFilter for branch
        if ($targetBranchId) {
            $query->whereExists(function ($sub) use ($targetBranchId) {
                $sub->select(\Illuminate\Support\Facades\DB::raw(1))
                    ->from('stocks')
                    ->whereColumn('stocks.product_id', 'p.id')
                    ->where('stocks.branch_id', $targetBranchId);
            });
        }

        // Apply global search if present
        if (!empty($search)) {
            $escaped = str_replace(['%', '_'], ['\\%', '\\_'], $search);
            $query->where(function ($q) use ($escaped) {
                $q->where('p.barcode', 'like', "%{$escaped}%")
                  ->orWhere('p.sku', 'like', "%{$escaped}%")
                  ->orWhere('p.name', 'like', "%{$escaped}%");
            });
        }

        $selects = [
            'p.id',
            'o.name as org_name',
            'p.sku',
            'p.barcode',
            'p.name as product_name',
            'c.name as category_name',
            'p.sub_category',
            's.name as supplier_name',
            'sd.name as division_name',
            'p.cost_price',
            'p.cost_price_tax',
            'p.selling_price',
            'p.margin_gol_1',
            'p.harga_jual_1',
            'p.qty_min_gol_1',
            'p.margin_gol_2',
            'p.harga_jual_2',
            'p.qty_min_gol_2',
            'p.margin_gol_3',
            'p.harga_jual_3',
            'p.qty_min_gol_3',
            'p.is_taxable',
            'p.unit_of_measure',
            'p.reorder_point',
            'p.reorder_qty',
            'p.lead_time_days',
            'p.is_active',
            'p.is_ecommerce_active',
            'p.ecommerce_category',
            'p.product_type',
            'p.ppob_sku',
            'p.weight_in_grams',
        ];

        foreach ($branchesToDisplay as $idx => $b) {
            $alias = "stk_{$idx}";
            $query->leftJoin("stocks as {$alias}", function ($j) use ($alias, $b) {
                $j->on("{$alias}.product_id", '=', 'p.id')->where("{$alias}.branch_id", '=', $b->id);
            });
            $selects[] = "{$alias}.quantity_on_hand as qoh_{$idx}";
        }

        $query->select($selects);

        // Stream rows directly
        foreach ($query->orderBy('p.name')->cursor() as $row) {
            $cells = [
                \OpenSpout\Common\Entity\Cell::fromValue((string) $row->id, $dataStyle),
                \OpenSpout\Common\Entity\Cell::fromValue((string) ($row->org_name ?? ''), $dataStyle),
                \OpenSpout\Common\Entity\Cell::fromValue((string) ($row->sku ?? ''), $dataStyle),
                \OpenSpout\Common\Entity\Cell::fromValue((string) ($row->barcode ?? ''), $dataStyle),
                \OpenSpout\Common\Entity\Cell::fromValue((string) ($row->product_name ?? ''), $dataStyle),
                \OpenSpout\Common\Entity\Cell::fromValue((string) ($row->category_name ?? ''), $dataStyle),
                \OpenSpout\Common\Entity\Cell::fromValue((string) ($row->sub_category ?? ''), $dataStyle),
                \OpenSpout\Common\Entity\Cell::fromValue((string) ($row->supplier_name ?? ''), $dataStyle),
                \OpenSpout\Common\Entity\Cell::fromValue((string) ($row->division_name ?? ''), $dataStyle),
                // Numeric values
                \OpenSpout\Common\Entity\Cell::fromValue((float) ($row->cost_price ?? 0), $dataStyle),
                \OpenSpout\Common\Entity\Cell::fromValue((float) ($row->cost_price_tax ?? 0), $dataStyle),
                \OpenSpout\Common\Entity\Cell::fromValue((float) ($row->selling_price ?? 0), $dataStyle),
                \OpenSpout\Common\Entity\Cell::fromValue((float) ($row->margin_gol_1 ?? 0), $dataStyle),
                \OpenSpout\Common\Entity\Cell::fromValue((float) ($row->harga_jual_1 ?? 0), $dataStyle),
                \OpenSpout\Common\Entity\Cell::fromValue((int) ($row->qty_min_gol_1 ?? 0), $dataStyle),
                \OpenSpout\Common\Entity\Cell::fromValue((float) ($row->margin_gol_2 ?? 0), $dataStyle),
                \OpenSpout\Common\Entity\Cell::fromValue((float) ($row->harga_jual_2 ?? 0), $dataStyle),
                \OpenSpout\Common\Entity\Cell::fromValue((int) ($row->qty_min_gol_2 ?? 0), $dataStyle),
                \OpenSpout\Common\Entity\Cell::fromValue((float) ($row->margin_gol_3 ?? 0), $dataStyle),
                \OpenSpout\Common\Entity\Cell::fromValue((float) ($row->harga_jual_3 ?? 0), $dataStyle),
                \OpenSpout\Common\Entity\Cell::fromValue((int) ($row->qty_min_gol_3 ?? 0), $dataStyle),
                \OpenSpout\Common\Entity\Cell::fromValue($row->is_taxable ? 'Ya' : 'Tidak', $dataStyle),
                \OpenSpout\Common\Entity\Cell::fromValue((string) ($row->unit_of_measure ?? ''), $dataStyle),
                \OpenSpout\Common\Entity\Cell::fromValue((int) ($row->reorder_point ?? 0), $dataStyle),
                \OpenSpout\Common\Entity\Cell::fromValue((int) ($row->reorder_qty ?? 0), $dataStyle),
                \OpenSpout\Common\Entity\Cell::fromValue((int) ($row->lead_time_days ?? 0), $dataStyle),
                \OpenSpout\Common\Entity\Cell::fromValue($row->is_active ? 'Ya' : 'Tidak', $dataStyle),
                \OpenSpout\Common\Entity\Cell::fromValue($row->is_ecommerce_active ? 'Ya' : 'Tidak', $dataStyle),
                \OpenSpout\Common\Entity\Cell::fromValue((string) ($row->ecommerce_category ?? ''), $dataStyle),
                \OpenSpout\Common\Entity\Cell::fromValue((string) ($row->product_type ?? ''), $dataStyle),
                \OpenSpout\Common\Entity\Cell::fromValue((string) ($row->ppob_sku ?? ''), $dataStyle),
                \OpenSpout\Common\Entity\Cell::fromValue((float) ($row->weight_in_grams ?? 0), $dataStyle),
            ];

            foreach ($branchesToDisplay as $idx => $b) {
                $f = "qoh_{$idx}";
                $cells[] = \OpenSpout\Common\Entity\Cell::fromValue((float) ($row->$f ?? 0), $dataStyle);
            }

            $writer->addRow(new \OpenSpout\Common\Entity\Row($cells));
        }

        $writer->close();

        $headers = [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="' . $filename . '"',
            'Cache-Control' => 'max-age=0',
        ];

        return response()->download($tempPath, $filename, $headers)->deleteFileAfterSend(true);
    }

    private function exportExcelHtml($title, $period, $columns, $rows)
    {
        $filename = str_replace(' ', '_', strtolower($title)) . '_' . date('Ymd_His') . '.xlsx';
        $view = view('print.reports.generic', [
            'title' => $title,
            'period' => $period,
            'columns' => $columns,
            'rows' => $rows
        ]);
        return app(\App\Services\ReportExportService::class)->export($view, $filename);
    }

    private function exportCsv($title, $columns, $rows)
    {
        $filename = str_replace(' ', '_', strtolower($title)) . '_' . date('Ymd_His') . '.csv';
        $headers = [
            'Content-Type' => 'text/csv',
            'Content-Disposition' => "attachment; filename=\"$filename\"",
        ];

        $callback = function() use ($columns, $rows) {
            $file = fopen('php://output', 'w');
            // Add BOM for UTF-8 Excel support
            fputs($file, "\xEF\xBB\xBF");
            fputcsv($file, $columns);
            foreach ($rows as $row) {
                $cleanRow = array_map(function($cell) {
                    return strip_tags($cell);
                }, $row);
                fputcsv($file, $cleanRow);
            }
            fclose($file);
        };

        return response()->stream($callback, 200, $headers);
    }

    private function printExpenseList(Request $request)
    {
        $startDate = $request->input('start_date');
        $endDate = $request->input('end_date');
        $branchId = $request->input('branch_id');
        
        $query = \App\Models\Expense::query()->with(['branch', 'expenseAccount', 'paymentAccount', 'creator']);
        
        if ($startDate) {
            $query->whereDate('expense_date', '>=', $startDate);
        }
        if ($endDate) {
            $query->whereDate('expense_date', '<=', $endDate);
        }
        
        if (auth()->user()->branch_id !== null) {
            $query->where('branch_id', auth()->user()->branch_id);
        } elseif ($branchId) {
            $query->where('branch_id', $branchId);
        }
        
        $expenses = $query->orderBy('expense_date', 'desc')->orderBy('created_at', 'desc')->get();
        $period = ($startDate && $endDate) ? \Carbon\Carbon::parse($startDate)->format('d M Y') . ' s/d ' . \Carbon\Carbon::parse($endDate)->format('d M Y') : 'Semua Waktu';

        $columns = ['Tgl', 'No. Ref', 'Cabang', 'Akun Pengeluaran (Debit)', 'Sumber Dana (Kredit)', 'Nominal', 'Keterangan'];
        $rows = [];
        $t_total = 0;
        foreach ($expenses as $e) {
            $t_total += $e->amount;
            $rows[] = [
                \Carbon\Carbon::parse($e->expense_date)->format('d-m-Y'),
                $e->reference_number,
                $e->branch ? $e->branch->name : 'Pusat',
                $e->expenseAccount ? $e->expenseAccount->name : '-',
                $e->paymentAccount ? $e->paymentAccount->name : '-',
                number_format($e->amount, 0, ',', '.'),
                $e->description ?: '-'
            ];
        }
        $rows[] = ['<strong>TOTAL</strong>', '', '', '', '', '<strong>Rp ' . number_format($t_total, 0, ',', '.') . '</strong>', ''];

        $branchName = 'Semua Cabang (Global)';
        if (auth()->user()->branch_id !== null) {
            $branch = \App\Models\Branch::find(auth()->user()->branch_id);
            if ($branch) $branchName = $branch->name;
        } elseif ($branchId) {
            $branch = \App\Models\Branch::find($branchId);
            if ($branch) $branchName = $branch->name;
        }
        
        $organization = \App\Models\Organization::find(auth()->user()->organization_id ?? \App\Models\Organization::first()?->id);

        return view('print.reports.generic', [
            'title' => 'Daftar Pengeluaran (Expenses)', 
            'period' => $period, 
            'columns' => $columns, 
            'rows' => $rows,
            'branchName' => $branchName,
            'organization' => $organization
        ]);
    }

    private function printLaporanKeuangan(Request $request)
    {
        $startDate = $request->input('start_date');
        $endDate = $request->input('end_date');
        $branchId = $request->input('branch_id');
        
        $organizationId = auth()->user()->organization_id ?? \App\Models\Organization::first()?->id;

        if (!$organizationId) {
            abort(404, 'Organisasi tidak ditemukan');
        }

        $accounts = \App\Models\Account::where('organization_id', $organizationId)
            ->orderBy('account_code')
            ->get();

        $accountBalances = [];
        $netProfit = 0;
        $retainedEarnings = 0;

        foreach ($accounts as $account) {
            // 1. Current Period (untuk Laba Rugi)
            $linesCurrent = \App\Models\JournalEntryLine::where('account_id', $account->id)
                ->whereHas('journalEntry', function ($query) use ($startDate, $endDate, $branchId) {
                    $query->where('status', 'posted');
                    if ($startDate) {
                        $query->whereDate('entry_date', '>=', $startDate);
                    }
                    if ($endDate) {
                        $query->whereDate('entry_date', '<=', $endDate);
                    }
                    if ($branchId) {
                        $query->where('branch_id', $branchId);
                    }
                })
                ->selectRaw('SUM(debit) as total_debit, SUM(credit) as total_credit')
                ->first();

            $debitCurrent = $linesCurrent->total_debit ?? 0;
            $creditCurrent = $linesCurrent->total_credit ?? 0;

            // 2. Prior Period (untuk Laba Ditahan dari Laba Rugi masa lalu)
            if (in_array($account->type, ['revenue', 'expense']) && $startDate) {
                $linesPrior = \App\Models\JournalEntryLine::where('account_id', $account->id)
                    ->whereHas('journalEntry', function ($query) use ($startDate, $branchId) {
                        $query->where('status', 'posted');
                        $query->whereDate('entry_date', '<', $startDate);
                        if ($branchId) {
                            $query->where('branch_id', $branchId);
                        }
                    })
                    ->selectRaw('SUM(debit) as total_debit, SUM(credit) as total_credit')
                    ->first();
                $debitPrior = $linesPrior->total_debit ?? 0;
                $creditPrior = $linesPrior->total_credit ?? 0;

                if ($account->type === 'revenue') {
                    $retainedEarnings += ($creditPrior - $debitPrior);
                } else { // expense
                    $retainedEarnings -= ($debitPrior - $creditPrior);
                }
            }

            // 3. Total Balance (untuk Neraca)
            $linesTotal = \App\Models\JournalEntryLine::where('account_id', $account->id)
                ->whereHas('journalEntry', function ($query) use ($endDate, $branchId) {
                    $query->where('status', 'posted');
                    if ($endDate) {
                        $query->whereDate('entry_date', '<=', $endDate);
                    }
                    if ($branchId) {
                        $query->where('branch_id', $branchId);
                    }
                })
                ->selectRaw('SUM(debit) as total_debit, SUM(credit) as total_credit')
                ->first();

            $debitTotal = $linesTotal->total_debit ?? 0;
            $creditTotal = $linesTotal->total_credit ?? 0;

            $balance = 0;
            if (in_array($account->type, ['asset', 'expense'])) {
                if ($account->type === 'asset') {
                    $balance = $debitTotal - $creditTotal; // Neraca mengambil saldo akumulasi total
                } else {
                    $balance = $debitCurrent - $creditCurrent; // Laba Rugi mengambil saldo periode ini
                }
            } else {
                if (in_array($account->type, ['liability', 'equity'])) {
                    $balance = $creditTotal - $debitTotal; // Neraca mengambil saldo akumulasi total
                } else {
                    $balance = $creditCurrent - $debitCurrent; // Laba Rugi mengambil saldo periode ini
                }
            }

            if ($account->type === 'revenue') {
                $netProfit += $balance;
            } elseif ($account->type === 'expense') {
                $netProfit -= $balance;
            }

            $accountBalances[$account->id] = [
                'account' => $account,
                'debit' => $debitCurrent,
                'credit' => $creditCurrent,
                'balance' => $balance
            ];
        }

        $assets = array_filter($accountBalances, fn($item) => $item['account']->type === 'asset');
        $liabilities = array_filter($accountBalances, fn($item) => $item['account']->type === 'liability');
        $equities = array_filter($accountBalances, fn($item) => $item['account']->type === 'equity');
        $revenues = array_filter($accountBalances, fn($item) => $item['account']->type === 'revenue');
        $expenses = array_filter($accountBalances, fn($item) => $item['account']->type === 'expense');

        $period = ($startDate && $endDate) ? \Carbon\Carbon::parse($startDate)->format('d M Y') . ' s/d ' . \Carbon\Carbon::parse($endDate)->format('d M Y') : 'Semua Waktu';
        $branchName = 'Semua Cabang (Global)';
        if ($branchId) {
            $branch = \App\Models\Branch::find($branchId);
            if ($branch) $branchName = $branch->name;
        }

        $organization = \App\Models\Organization::find($organizationId);

        return view('print.reports.laporan-keuangan', [
            'assets' => $assets,
            'liabilities' => $liabilities,
            'equities' => $equities,
            'revenues' => $revenues,
            'expenses' => $expenses,
            'netProfit' => $netProfit,
            'retainedEarnings' => $retainedEarnings,
            'period' => $period,
            'branchName' => $branchName,
            'organization' => $organization,
            'title' => 'Laporan Keuangan'
        ]);
    }

    private function printJurnalUmum(Request $request)
    {
        $startDate = $request->input('start_date');
        $endDate = $request->input('end_date');
        $branchId = $request->input('branch_id');
        
        $organizationId = auth()->user()->organization_id ?? \App\Models\Organization::first()?->id;

        if (!$organizationId) {
            abort(404, 'Organisasi tidak ditemukan');
        }
        
        $organization = \App\Models\Organization::find($organizationId);

        $query = \App\Models\JournalEntry::where('organization_id', $organizationId)
            ->with(['lines.account', 'creator', 'branch'])
            ->orderBy('entry_date', 'asc')
            ->orderBy('id', 'asc');

        if ($startDate) {
            $query->whereDate('entry_date', '>=', $startDate);
        }
        
        if ($endDate) {
            $query->whereDate('entry_date', '<=', $endDate);
        }
        
        if ($branchId) {
            $query->where('branch_id', $branchId);
        }

        $journals = $query->get();

        $period = ($startDate && $endDate) ? \Carbon\Carbon::parse($startDate)->format('d M Y') . ' s/d ' . \Carbon\Carbon::parse($endDate)->format('d M Y') : 'Semua Waktu';
        $branchName = 'Semua Cabang (Global)';
        if ($branchId) {
            $branch = \App\Models\Branch::find($branchId);
            if ($branch) $branchName = $branch->name;
        }

        return view('print.reports.laporan-jurnal-umum', [
            'journals' => $journals,
            'period' => $period,
            'branchName' => $branchName,
            'organization' => $organization,
            'title' => 'Jurnal Umum'
        ]);
    }

    private function printKontrabon($filters)
    {
        $query = \App\Models\Kontrabon::query()->with(['supplier', 'branch']);
        $query = $this->applyDateFilters($query, $filters, 'tanggal_kontrabon', 'date_filter');
        
        if (auth()->user() && auth()->user()->branch_id !== null) {
            $query->where('branch_id', auth()->user()->branch_id);
        } elseif (isset($filters['branch_id']['value']) && !empty($filters['branch_id']['value'])) {
            $query->where('branch_id', $filters['branch_id']['value']);
        }

        $records = $query->orderBy('tanggal_kontrabon', 'desc')->get();
        $period = $this->getPeriodString($filters, 'date_filter');

        $columns = ['Tgl Kontrabon', 'No. Kontrabon', 'Supplier', 'Cabang', 'Jatuh Tempo', 'Total Tagihan', 'Sudah Dibayar', 'Status'];
        $rows = [];
        $t_tagihan = 0; $t_dibayar = 0;
        
        foreach ($records as $r) {
            $t_tagihan += $r->total_amount;
            $t_dibayar += $r->paid_amount;
            $rows[] = [
                \Carbon\Carbon::parse($r->tanggal_kontrabon)->format('d-m-Y'),
                $r->kontrabon_number,
                $r->supplier ? $r->supplier->name : '-',
                $r->branch ? $r->branch->name : 'Pusat / Global',
                \Carbon\Carbon::parse($r->tanggal_jatuh_tempo)->format('d-m-Y'),
                number_format($r->total_amount, 0, ',', '.'),
                number_format($r->paid_amount, 0, ',', '.'),
                $r->status
            ];
        }
        $rows[] = ['<strong>TOTAL</strong>', '', '', '', '', '<strong>'.number_format($t_tagihan, 0, ',', '.').'</strong>', '<strong>'.number_format($t_dibayar, 0, ',', '.').'</strong>', ''];

        return view('print.reports.generic', ['title' => 'Daftar Tukar Faktur (Kontrabon)', 'period' => $period, 'columns' => $columns, 'rows' => $rows]);
    }

    private function printPembayaranHutang($filters)
    {
        $query = \App\Models\PurchasePayment::query()->with(['supplier', 'branch']);
        $query = $this->applyDateFilters($query, $filters, 'payment_date', 'date_filter');
        
        if (auth()->user() && auth()->user()->branch_id !== null) {
            $query->where('branch_id', auth()->user()->branch_id);
        } elseif (isset($filters['branch_id']['value']) && !empty($filters['branch_id']['value'])) {
            $query->where('branch_id', $filters['branch_id']['value']);
        }

        $records = $query->orderBy('payment_date', 'desc')->get();
        $period = $this->getPeriodString($filters, 'date_filter');

        $columns = ['Tgl Bayar', 'No. Pembayaran', 'Supplier', 'Cabang', 'Metode Bayar', 'Nominal Bayar', 'Status'];
        $rows = [];
        $t_bayar = 0;
        
        foreach ($records as $r) {
            $t_bayar += $r->total_amount;
            $rows[] = [
                \Carbon\Carbon::parse($r->payment_date)->format('d-m-Y'),
                $r->payment_number,
                $r->supplier ? $r->supplier->name : '-',
                $r->branch ? $r->branch->name : 'Pusat / Global',
                $r->payment_method,
                number_format($r->total_amount, 0, ',', '.'),
                $r->status
            ];
        }
        $rows[] = ['<strong>TOTAL</strong>', '', '', '', '', '<strong>'.number_format($t_bayar, 0, ',', '.').'</strong>', ''];

        return view('print.reports.generic', ['title' => 'Daftar Pembayaran Hutang', 'period' => $period, 'columns' => $columns, 'rows' => $rows]);
    }

    private function printKontrabonNota(Request $request)
    {
        $id = $request->query('id');
        $kontrabon = \App\Models\Kontrabon::with(['supplier', 'branch', 'goodsReceipts', 'kontrabonDeductions.supplierDeduction'])->findOrFail($id);
        
        $organizationId = auth()->user()?->organization_id ?? \App\Models\Organization::first()?->id;
        $organization = \App\Models\Organization::find($organizationId);
        
        $posItems = \App\Models\TransactionItem::with(['product', 'transaction'])
            ->where('kontrabon_id', $kontrabon->id)
            ->get();

        $ecomItems = \App\Models\EcommerceOrderItem::with(['product', 'order'])
            ->where('kontrabon_id', $kontrabon->id)
            ->get();

        $allProductIds = $posItems->pluck('product_id')->merge($ecomItems->pluck('product_id'))->unique();

        // Deteksi periode awal & akhir filter dari catatan (notes) kontrabon
        $filterStartDate = null;
        $filterEndDate = null;
        if (!empty($kontrabon->notes)) {
            if (preg_match('/(?:Periode|Cut-Off)\s+([0-9]{4}-[0-9]{2}-[0-9]{2}|\d{2}[\/\-]\d{2}[\/\-]\d{4})\s*(?:s\/d|sampai|-)\s*([0-9]{4}-[0-9]{2}-[0-9]{2}|\d{2}[\/\-]\d{2}[\/\-]\d{4})/i', $kontrabon->notes, $matches)) {
                $filterStartDate = \Carbon\Carbon::parse($matches[1])->format('Y-m-d');
                $filterEndDate = \Carbon\Carbon::parse($matches[2])->format('Y-m-d');
            } elseif (preg_match('/Cut-Off\s+([0-9]{4}-[0-9]{2}-[0-9]{2})/i', $kontrabon->notes, $matches)) {
                $filterEndDate = \Carbon\Carbon::parse($matches[1])->format('Y-m-d');
            }
        }

        $selloutItems = $allProductIds->map(function ($productId) use ($posItems, $ecomItems, $kontrabon, $filterStartDate) {
            $pItems = $posItems->where('product_id', $productId);
            $ecItems = $ecomItems->where('product_id', $productId);
            $firstProduct = $pItems->first()?->product ?? $ecItems->first()?->product;

            $qtyJualPos = (float) $pItems->where('quantity', '>', 0)->sum('quantity');
            $qtyReturPos = (float) abs($pItems->where('quantity', '<', 0)->sum('quantity'));
            $totalJualPos = (float) $pItems->where('quantity', '>', 0)->sum(fn($it) => $it->quantity * ($it->unit_price ?? ($it->product->price ?? 0)));
            $totalReturJualPos = (float) $pItems->where('quantity', '<', 0)->sum(fn($it) => abs($it->quantity) * ($it->unit_price ?? ($it->product->price ?? 0)));

            $qtyJualEcom = (float) $ecItems->where('quantity', '>', 0)->sum('quantity');
            $qtyReturEcom = 0;
            $totalJualEcom = (float) $ecItems->where('quantity', '>', 0)->sum(fn($it) => $it->quantity * ($it->unit_price ?? 0));
            $totalReturJualEcom = 0;

            $qtyJual = $qtyJualPos + $qtyJualEcom;
            $qtyRetur = $qtyReturPos + $qtyReturEcom;
            $qtyJualNet = $qtyJual - $qtyRetur;
            $totalJual = $totalJualPos + $totalJualEcom;
            $totalReturJual = $totalReturJualPos + $totalReturJualEcom;

            $stock = \App\Models\Stock::where('product_id', $productId)->where('branch_id', $kontrabon->branch_id)->first();
            
            // Prioritas fallback jika transaksi tidak memiliki potongan batch FIFO: HPP dari Stok Cabang
            if ($stock && (float) $stock->cost_price > 0) {
                $fallbackPrice = (float) ((!$firstProduct || !$firstProduct->is_taxable) 
                    ? $stock->cost_price 
                    : ($stock->cost_price_tax > 0 ? $stock->cost_price_tax : $stock->cost_price));
            } else {
                // Cadangan terakhir: Master Produk
                $fallbackPrice = (float) ((!$firstProduct || !$firstProduct->is_taxable) 
                    ? ($firstProduct?->cost_price ?? 0) 
                    : ($firstProduct->cost_price_tax > 0 ? $firstProduct->cost_price_tax : ($firstProduct->cost_price ?? 0)));
            }

            $amountOwed = 0;
            $priorUnbilledQty = 0;

            foreach ($pItems as $it) {
                $batchCogs = (float) \Illuminate\Support\Facades\DB::table('stock_batch_deductions as sbd')
                    ->join('stock_batches as sb', 'sbd.stock_batch_id', '=', 'sb.id')
                    ->where('sbd.transaction_item_id', $it->id)
                    ->sum(\Illuminate\Support\Facades\DB::raw('sbd.quantity * sb.cost_price'));

                if ($it->quantity > 0) {
                    $amountOwed += $batchCogs > 0 ? $batchCogs : ($it->quantity * $fallbackPrice);
                } else {
                    $deduction = $batchCogs > 0 ? $batchCogs : (abs($it->quantity) * $fallbackPrice);
                    $amountOwed -= $deduction;
                }

                if ($filterStartDate && $it->transaction?->transaction_date && $it->transaction->transaction_date < ($filterStartDate . ' 00:00:00')) {
                    $priorUnbilledQty += (float) $it->quantity;
                }
            }

            foreach ($ecItems as $it) {
                $batchCogs = (float) \Illuminate\Support\Facades\DB::table('stock_batch_deductions as sbd')
                    ->join('stock_batches as sb', 'sbd.stock_batch_id', '=', 'sb.id')
                    ->where('sbd.ecommerce_order_item_id', $it->id)
                    ->sum(\Illuminate\Support\Facades\DB::raw('sbd.quantity * sb.cost_price'));

                if ($it->quantity > 0) {
                    $amountOwed += $batchCogs > 0 ? $batchCogs : ($it->quantity * $fallbackPrice);
                } else {
                    $deduction = $batchCogs > 0 ? $batchCogs : (abs($it->quantity) * $fallbackPrice);
                    $amountOwed -= $deduction;
                }

                if ($filterStartDate && $it->order?->created_at && $it->order->created_at < ($filterStartDate . ' 00:00:00')) {
                    $priorUnbilledQty += (float) $it->quantity;
                }
            }

            $averageCostPrice = $qtyJualNet > 0 ? ($amountOwed / $qtyJualNet) : $fallbackPrice;
            $averageSellingPrice = $qtyJual > 0 ? ($totalJual / $qtyJual) : (float)($firstProduct->selling_price ?? 0);
            $currentSellingPrice = (float)(($stock && $stock->selling_price > 0) ? $stock->selling_price : ($firstProduct->selling_price ?? 0));
            if ($currentSellingPrice <= 0) {
                $currentSellingPrice = $averageSellingPrice;
            }
            $hasPriceVariance = ($currentSellingPrice > 0 && abs($currentSellingPrice - $averageSellingPrice) >= 1);

            return [
                'barcode' => $firstProduct->barcode ?? '-',
                'sku' => $firstProduct->sku ?? '-',
                'name' => $firstProduct->name ?? '-',
                'qty_jual' => $qtyJual,
                'qty_retur' => $qtyRetur,
                'qty_jual_net' => $qtyJualNet,
                'prior_unbilled_qty' => $priorUnbilledQty,
                'cost_price' => $averageCostPrice,
                'selling_price' => $currentSellingPrice,
                'average_selling_price' => $averageSellingPrice,
                'has_price_variance' => $hasPriceVariance,
                'total_jual' => $totalJual,
                'total_beli_hpp' => $qtyJual * $averageCostPrice,
                'total_retur_hpp' => $qtyRetur * $averageCostPrice,
                'total_retur_jual' => $totalReturJual,
                'subtotal' => $amountOwed,
            ];
        })->values();

        $dates = \App\Models\Transaction::whereHas('items', function ($q) use ($kontrabon) {
            $q->where('kontrabon_id', $kontrabon->id);
        })->selectRaw('MIN(transaction_date) as min_date, MAX(transaction_date) as max_date')->first();

        $minDate = $filterStartDate 
            ? \Carbon\Carbon::parse($filterStartDate)->format('d-m-Y') 
            : ($dates?->min_date ? \Carbon\Carbon::parse($dates->min_date)->format('d-m-Y') : null);

        $maxDate = $filterEndDate 
            ? \Carbon\Carbon::parse($filterEndDate)->format('d-m-Y') 
            : ($dates?->max_date ? \Carbon\Carbon::parse($dates->max_date)->format('d-m-Y') : null);

        // Kumpulkan rincian transaksi unbilled sebelum filterStartDate
        $unbilledPriorDetails = null;
        if ($filterStartDate) {
            $priorItems = [];
            $priorTotalQty = 0;
            $priorTotalAmount = 0;

            foreach ($posItems as $it) {
                $tDate = $it->transaction?->transaction_date;
                if ($tDate && $tDate < ($filterStartDate . ' 00:00:00')) {
                    $batchCogs = (float) \Illuminate\Support\Facades\DB::table('stock_batch_deductions as sbd')
                        ->join('stock_batches as sb', 'sbd.stock_batch_id', '=', 'sb.id')
                        ->where('sbd.transaction_item_id', $it->id)
                        ->sum(\Illuminate\Support\Facades\DB::raw('sbd.quantity * sb.cost_price'));

                    $stock = \App\Models\Stock::where('product_id', $it->product_id)->where('branch_id', $kontrabon->branch_id)->first();
                    $fallbackPrice = (float) ($stock && $stock->cost_price > 0 ? $stock->cost_price : ($it->product?->cost_price ?? 0));
                    $itemCost = $batchCogs > 0 ? $batchCogs : ($it->quantity * $fallbackPrice);

                    $priorItems[] = [
                        'receipt_number' => $it->transaction?->receipt_number ?? '-',
                        'date' => \Carbon\Carbon::parse($tDate)->format('d-m-Y H:i'),
                        'product_name' => $it->product?->name ?? '-',
                        'qty' => (float) $it->quantity,
                        'cost_price' => $it->quantity > 0 ? ($itemCost / $it->quantity) : $fallbackPrice,
                        'subtotal' => $itemCost,
                    ];
                    $priorTotalQty += (float) $it->quantity;
                    $priorTotalAmount += $itemCost;
                }
            }

            foreach ($ecomItems as $it) {
                $tDate = $it->order?->created_at;
                if ($tDate && $tDate < ($filterStartDate . ' 00:00:00')) {
                    $batchCogs = (float) \Illuminate\Support\Facades\DB::table('stock_batch_deductions as sbd')
                        ->join('stock_batches as sb', 'sbd.stock_batch_id', '=', 'sb.id')
                        ->where('sbd.ecommerce_order_item_id', $it->id)
                        ->sum(\Illuminate\Support\Facades\DB::raw('sbd.quantity * sb.cost_price'));

                    $stock = \App\Models\Stock::where('product_id', $it->product_id)->where('branch_id', $kontrabon->branch_id)->first();
                    $fallbackPrice = (float) ($stock && $stock->cost_price > 0 ? $stock->cost_price : ($it->product?->cost_price ?? 0));
                    $itemCost = $batchCogs > 0 ? $batchCogs : ($it->quantity * $fallbackPrice);

                    $priorItems[] = [
                        'receipt_number' => $it->order?->order_number ?? '-',
                        'date' => \Carbon\Carbon::parse($tDate)->format('d-m-Y H:i'),
                        'product_name' => $it->product?->name ?? '-',
                        'qty' => (float) $it->quantity,
                        'cost_price' => $it->quantity > 0 ? ($itemCost / $it->quantity) : $fallbackPrice,
                        'subtotal' => $itemCost,
                    ];
                    $priorTotalQty += (float) $it->quantity;
                    $priorTotalAmount += $itemCost;
                }
            }

            if (count($priorItems) > 0) {
                $totalKontrabonQty = (float) $selloutItems->sum('qty_jual_net');
                $totalKontrabonAmount = (float) $kontrabon->total_amount;

                $currentQty = max(0, $totalKontrabonQty - $priorTotalQty);
                $currentAmount = max(0, $totalKontrabonAmount - $priorTotalAmount);

                $unbilledPriorDetails = [
                    'items' => $priorItems,
                    'total_qty' => $priorTotalQty,
                    'total_amount' => $priorTotalAmount,
                    'current_qty' => $currentQty,
                    'current_amount' => $currentAmount,
                ];
            }
        }

        return view('print.documents.kontrabon-nota', [
            'kontrabon' => $kontrabon,
            'organization' => $organization,
            'selloutItems' => $selloutItems,
            'title' => 'Nota Kontrabon',
            'minDate' => $minDate,
            'maxDate' => $maxDate,
            'unbilledPriorDetails' => $unbilledPriorDetails,
        ]);
    }

    private function printPromoSellout(Request $request)
    {
        $promoId = $request->query('id');
        $promo = \App\Models\Promotion::with('supplier')->findOrFail($promoId);
        
        $items = \App\Models\TransactionItem::where('promotion_id', $promoId)
                    ->with(['transaction.branch', 'product'])
                    ->get();

        if ($items->isEmpty()) {
            $query = \App\Models\TransactionItem::whereHas('transaction', function ($q) use ($promo) {
                $q->whereBetween('transaction_date', [$promo->valid_from, $promo->valid_until])
                  ->where('is_voided', false);
            });

            if ($promo->applicable_to === 'PRODUCT') {
                $query->whereIn('product_id', $promo->target_ids ?? []);
            } elseif ($promo->applicable_to === 'CATEGORY') {
                $query->whereHas('product', function ($q) use ($promo) {
                    $q->whereIn('category_id', $promo->target_ids ?? []);
                });
            }

            $itemsWithDiscount = (clone $query)->where('discount_per_item', '>', 0)
                ->with(['transaction.branch', 'product'])
                ->get();

            if ($itemsWithDiscount->isNotEmpty()) {
                $items = $itemsWithDiscount;
            } else {
                $items = $query->with(['transaction.branch', 'product'])->get();
            }
        }
                    
        $organizationId = auth()->user()?->organization_id ?? \App\Models\Organization::first()?->id;
        $organization = \App\Models\Organization::find($organizationId);
        
        return view('print.reports.promo-sellout', [
            'promo' => $promo,
            'items' => $items,
            'organization' => $organization,
            'title' => 'Laporan Sellout Promo'
        ]);
    }

    private function printSupplierDeductions($filters)
    {
        $query = \App\Models\SupplierDeduction::query()->with(['supplier', 'branch']);
        $query = $this->applyDateFilters($query, $filters, 'created_at', 'date_filter');
        
        if (auth()->user() && auth()->user()->branch_id !== null) {
            $query->where('branch_id', auth()->user()->branch_id);
        } elseif (isset($filters['branch_id']['value']) && !empty($filters['branch_id']['value'])) {
            $query->where('branch_id', $filters['branch_id']['value']);
        }

        $records = $query->orderBy('created_at', 'desc')->get();
        $period = $this->getPeriodString($filters, 'date_filter');

        $columns = ['Tanggal', 'Jenis', 'Supplier', 'Cabang', 'Nominal', 'Terpakai', 'Status', 'Catatan'];
        $rows = [];
        $t_nominal = 0; $t_terpakai = 0;
        
        foreach ($records as $r) {
            $t_nominal += $r->amount;
            $t_terpakai += $r->claimed_amount;
            $rows[] = [
                \Carbon\Carbon::parse($r->created_at)->format('d-m-Y'),
                $r->deduction_type,
                $r->supplier ? $r->supplier->name : '-',
                $r->branch ? $r->branch->name : 'Pusat / Global',
                number_format($r->amount, 0, ',', '.'),
                number_format($r->claimed_amount, 0, ',', '.'),
                $r->status,
                $r->notes
            ];
        }
        $rows[] = ['<strong>TOTAL</strong>', '', '', '', '<strong>'.number_format($t_nominal, 0, ',', '.').'</strong>', '<strong>'.number_format($t_terpakai, 0, ',', '.').'</strong>', '', ''];

        return view('print.reports.generic', ['title' => 'Daftar Klaim & Potongan Supplier', 'period' => $period, 'columns' => $columns, 'rows' => $rows]);
    }

    private function printLaporanHpp(Request $request)
    {
        $filters = $request->input('tableFilters', []);
        $activeTab = $request->input('activeTab', 'item');
        
        $hppPage = app(\App\Filament\Pages\LaporanHpp::class);
        $hppPage->activeTab = $activeTab;
        
        $dateFilter = $filters['date_filter'] ?? [];
        
        $hppPage->data = [
            'period' => $dateFilter['period'] ?? 'today',
            'created_from' => $dateFilter['created_from'] ?? null,
            'created_until' => $dateFilter['created_until'] ?? null,
            'branch_id' => $filters['branch_id']['value'] ?? (auth()->check() ? auth()->user()->branch_id : null),
            'search' => $filters['search']['value'] ?? null,
            'transaction_source' => $filters['transaction_source']['value'] ?? 'ALL',
        ];
        
        $hppPage->appliedFilters = $hppPage->data;
        $hppPage->isReportReady = true;
        $results = $hppPage->getReportData(true);
        
        if ($activeTab === 'item') {
            $columns = ['Barcode', 'Nama Item', 'Satuan', 'Penjualan', 'HPP', 'Retur', 'HPP Retur', 'Profit', 'Margin %'];
        } elseif ($activeTab === 'category') {
            $columns = ['Kode Kategori', 'Kelompok Barang', 'Penjualan', 'HPP', 'Retur', 'HPP Retur', 'Profit', 'Margin %'];
        } elseif ($activeTab === 'subcategory') {
            $columns = ['Sub Kategori', 'Kategori Induk', 'Penjualan', 'HPP', 'Retur', 'HPP Retur', 'Profit', 'Margin %'];
        } elseif ($activeTab === 'yearly') {
            $columns = ['Bulan', 'Penjualan', 'HPP', 'Retur', 'HPP Retur', 'Profit', 'Margin %'];
        } else {
            $columns = ['Tanggal', 'Penjualan', 'HPP', 'Retur', 'HPP Retur', 'Profit', 'Margin %'];
        }
        $rows = [];
        $t_sales = 0; $t_cogs = 0; $t_return = 0; $t_return_cogs = 0; $t_profit = 0;

        foreach ($results as $row) {
            $netSales = $row->sales_amount - $row->return_amount;
            $netCogs = $row->cogs_amount - $row->return_cogs_amount;
            $profit = $netSales - $netCogs;
            $margin = $row->sales_amount > 0 ? round(($profit / $row->sales_amount) * 100, 2) : 0;
            
            $t_sales += $row->sales_amount;
            $t_cogs += $row->cogs_amount;
            $t_return += $row->return_amount;
            $t_return_cogs += $row->return_cogs_amount;
            $t_profit += $profit;

            $rowData = [];
            if ($activeTab === 'item') {
                $rowData = [$row->barcode, $row->item_name, $row->unit];
            } elseif ($activeTab === 'category') {
                $rowData = [$row->category_id, $row->category_name];
            } elseif ($activeTab === 'subcategory') {
                $rowData = [$row->sub_category ?: '-', $row->category_name];
            } elseif ($activeTab === 'monthly') {
                $rowData = [Carbon::parse($row->tgl)->translatedFormat('l, d-F-Y')];
            } elseif ($activeTab === 'yearly') {
                $rowData = [Carbon::parse($row->tgl . '-01')->translatedFormat('F Y')];
            }
            
            $rowData = array_merge($rowData, [
                number_format($row->sales_amount, 0, ',', '.'),
                number_format($row->cogs_amount, 0, ',', '.'),
                number_format($row->return_amount, 0, ',', '.'),
                number_format($row->return_cogs_amount, 0, ',', '.'),
                number_format($profit, 0, ',', '.'),
                $margin . '%'
            ]);
            $rows[] = $rowData;
        }
        
        $totalMargin = $t_sales > 0 ? round(($t_profit / $t_sales) * 100, 2) : 0;
        $totalRow = ['<strong>TOTAL KESELURUHAN</strong>'];
        if ($activeTab === 'item') { $totalRow[] = ''; $totalRow[] = ''; }
        elseif ($activeTab === 'category' || $activeTab === 'subcategory') { $totalRow[] = ''; }

        $totalRow = array_merge($totalRow, [
            '<strong>'.number_format($t_sales, 0, ',', '.').'</strong>',
            '<strong>'.number_format($t_cogs, 0, ',', '.').'</strong>',
            '<strong>'.number_format($t_return, 0, ',', '.').'</strong>',
            '<strong>'.number_format($t_return_cogs, 0, ',', '.').'</strong>',
            '<strong>'.number_format($t_profit, 0, ',', '.').'</strong>',
            '<strong>'.$totalMargin.'%</strong>'
        ]);
        $rows[] = $totalRow;

        return view('print.reports.generic', [
            'title' => 'Rekapitulasi Harga Pokok Penjualan (HPP)',
            'period' => $this->getPeriodString(['date_filter' => $dateFilter], 'date_filter'),
            'columns' => $columns,
            'rows' => $rows,
            'note' => 'Catatan: Nilai HPP yang tercantum pada laporan ini sudah termasuk PPN (HPP + PPN).'
        ]);
    }

    public function printLaporanRekapTipeSuplier($filters)
    {
        $organization = \App\Models\Organization::first();
        $taxRate = $organization->tax_rate ?? 11;
        $branchId = $filters['branch_id']['value'] ?? null;
        $branch = $branchId ? \App\Models\Branch::find($branchId) : null;

        $subquery = \Illuminate\Support\Facades\DB::table('transaction_items as ti')
            ->join('products as p', 'ti.product_id', '=', 'p.id')
            ->leftJoin('suppliers as s', 'p.supplier_id', '=', 's.id')
            ->join('transactions as t', 'ti.transaction_id', '=', 't.id')
            ->where('t.is_voided', false)
            ->selectRaw("
                CASE 
                    WHEN s.id IS NULL THEN 'TANPA SUPLIER'
                    WHEN s.name LIKE '[%]%' THEN SUBSTRING_INDEX(SUBSTRING_INDEX(s.name, ']', 1), '[', -1)
                    WHEN s.name LIKE '(%)%' THEN SUBSTRING_INDEX(SUBSTRING_INDEX(s.name, ')', 1), '(', -1)
                    WHEN s.name LIKE '{%}%' THEN SUBSTRING_INDEX(SUBSTRING_INDEX(s.name, '}', 1), '{', -1)
                    ELSE SUBSTRING_INDEX(s.name, ' ', 1)
                END as tipe_suplier,
                t.transaction_date,
                t.branch_id,
                CASE WHEN ti.quantity > 0 THEN ti.quantity * (ti.unit_price - COALESCE(ti.discount_per_item, 0)) ELSE 0 END as jual,
                CASE WHEN ti.quantity > 0 THEN ti.quantity * COALESCE(NULLIF(p.cost_price_tax, 0), p.cost_price, 0) ELSE 0 END as hpp,
                CASE WHEN ti.quantity < 0 THEN ABS(ti.quantity) * (ti.unit_price - COALESCE(ti.discount_per_item, 0)) ELSE 0 END as retur,
                CASE WHEN ti.quantity < 0 THEN ABS(ti.quantity) * COALESCE(NULLIF(p.cost_price_tax, 0), p.cost_price, 0) ELSE 0 END as hpp_retur
            ");
            
        $query = \Illuminate\Support\Facades\DB::query()->fromSub($subquery, 'sub')
            ->selectRaw("
                tipe_suplier,
                SUM(jual) as jual,
                SUM(hpp) as hpp,
                SUM(retur) as retur,
                SUM(hpp_retur) as hpp_retur
            ")
            ->groupBy('tipe_suplier');

        if ($branchId) {
            $query->where('branch_id', $branchId);
        }

        // Apply date filter manually
        $dateFilter = $filters['date_filter'] ?? [];
        $period = $dateFilter['period'] ?? null;
        $periodString = 'Semua Periode';
        if ($period === 'today') {
            $query->whereDate('transaction_date', Carbon::today());
            $periodString = Carbon::today()->translatedFormat('d-m-Y');
        } elseif ($period === 'yesterday') {
            $query->whereDate('transaction_date', Carbon::yesterday());
            $periodString = Carbon::yesterday()->translatedFormat('d-m-Y');
        } elseif ($period === 'this_week') {
            $query->whereBetween('transaction_date', [Carbon::now()->startOfWeek(), Carbon::now()->endOfWeek()]);
            $periodString = Carbon::now()->startOfWeek()->translatedFormat('d-m-Y') . ' - ' . Carbon::now()->endOfWeek()->translatedFormat('d-m-Y');
        } elseif ($period === 'last_week') {
            $query->whereBetween('transaction_date', [Carbon::now()->subWeek()->startOfWeek(), Carbon::now()->subWeek()->endOfWeek()]);
            $periodString = Carbon::now()->subWeek()->startOfWeek()->translatedFormat('d-m-Y') . ' - ' . Carbon::now()->subWeek()->endOfWeek()->translatedFormat('d-m-Y');
        } elseif ($period === 'this_month') {
            $query->whereMonth('transaction_date', Carbon::now()->month)->whereYear('transaction_date', Carbon::now()->year);
            $periodString = Carbon::now()->startOfMonth()->translatedFormat('d-m-Y') . ' - ' . Carbon::now()->endOfMonth()->translatedFormat('d-m-Y');
        } elseif ($period === 'last_month') {
            $query->whereMonth('transaction_date', Carbon::now()->subMonth()->month)->whereYear('transaction_date', Carbon::now()->subMonth()->year);
            $periodString = Carbon::now()->subMonth()->startOfMonth()->translatedFormat('d-m-Y') . ' - ' . Carbon::now()->subMonth()->endOfMonth()->translatedFormat('d-m-Y');
        } elseif ($period === 'custom') {
            if (!empty($dateFilter['created_from'])) {
                $query->whereDate('transaction_date', '>=', $dateFilter['created_from']);
            }
            if (!empty($dateFilter['created_until'])) {
                $query->whereDate('transaction_date', '<=', $dateFilter['created_until']);
            }
            $from = !empty($dateFilter['created_from']) ? Carbon::parse($dateFilter['created_from'])->translatedFormat('d-m-Y') : 'Awal';
            $until = !empty($dateFilter['created_until']) ? Carbon::parse($dateFilter['created_until'])->translatedFormat('d-m-Y') : 'Akhir';
            $periodString = "$from - $until";
        }

        $data = $query->orderBy('tipe_suplier')->get()->map(function($row) {
            $row->selisih = ($row->jual - $row->hpp) - ($row->retur - $row->hpp_retur);
            return $row;
        });
        
        $fpRow = $data->firstWhere('tipe_suplier', 'FP');
        $fpHakPpn = 0;
        $fpMargin = 0;
        if ($fpRow) {
            $fpHakPpn = $fpRow->selisih * ($taxRate / 100);
            if ($fpRow->jual > 0) {
                $fpMargin = ($fpRow->selisih / $fpRow->jual) * 100;
            }
        }

        $totalJual = $data->sum('jual');
        $totalHpp = $data->sum('hpp');
        $totalRetur = $data->sum('retur');
        $totalHppRetur = $data->sum('hpp_retur');
        $totalSelisih = $data->sum('selisih');

        return view('print.laporan-rekap-tipe-suplier', compact(
            'data', 'periodString', 'branch', 'organization', 'taxRate',
            'fpRow', 'fpHakPpn', 'fpMargin',
            'totalJual', 'totalHpp', 'totalRetur', 'totalHppRetur', 'totalSelisih'
        ));
    }

    private function printLaporanPpob($filters)
    {
        $query = \App\Models\PpobTransaction::with([
            'transaction.branch', 
            'transaction.items.product', 
            'ecommerceOrder.items.product', 
            'product'
        ])->latest();

        $query = $this->applyDateFilters($query, $filters, 'created_at');

        if (!empty($filters['branch_id'])) {
            $branchId = $filters['branch_id']['value'] ?? $filters['branch_id'];
            $query->whereHas('transaction', function($q) use ($branchId) {
                $q->where('branch_id', $branchId);
            });
        }
        
        $user = auth()->user();
        if ($user && $user->branch_id) {
            $query->whereHas('transaction', function($q) use ($user) {
                $q->where('branch_id', $user->branch_id);
            });
        }

        if (!empty($filters['provider'])) {
            $provider = $filters['provider']['value'] ?? $filters['provider'];
            $query->where('provider', $provider);
        }

        if (!empty($filters['status'])) {
            $status = $filters['status']['value'] ?? $filters['status'];
            $query->where('status', $status);
        }

        $records = $query->get();
        $period = $this->getPeriodString($filters, 'date_filter');

        $columns = [
            'Tanggal', 'No. Struk', 'Ref ID', 'No. Tujuan', 'Nama Customer', 
            'SKU Provider', 'Provider', 'Harga Modal', 'Harga Jual', 'Laba', 'Status', 'SN / Token', 'Keterangan'
        ];

        $columnWidths = [
            '75px', '85px', '85px', '90px', '110px', 
            '75px', '55px', '75px', '75px', '65px', '55px', '105px', '120px'
        ];

        $alignments = [
            'left', 'left', 'left', 'left', 'left',
            'left', 'center', 'right', 'right', 'right', 'center', 'left', 'left'
        ];
        
        $rows = [];
        $totalHargaModal = 0;
        $totalHargaJual = 0;
        $totalLaba = 0;

        foreach ($records as $r) {
            $hargaJual = (float) $r->selling_price;
            $hargaModal = (float) $r->modal_price;
            $laba = (float) $r->profit;
            
            $totalHargaModal += $hargaModal;
            $totalHargaJual += $hargaJual;
            $totalLaba += $laba;

            // Format SN dipersingkat & ukuran font kecil
            $snDisplay = '-';
            if (!empty($r->sn)) {
                $cleanSn = $r->sn;
                if (str_contains($cleanSn, '/')) {
                    $parts = explode('/', $cleanSn);
                    $cleanSn = end($parts);
                }
                $cleanSn = \Illuminate\Support\Str::limit($cleanSn, 25);
                $snDisplay = '<span style="font-size: 8px; line-height: 1.15; word-break: break-all; display: block;">' . e($cleanSn) . '</span>';
            }

            // Format Keterangan dipersingkat & ukuran font kecil
            $msgDisplay = '-';
            if (!empty($r->message)) {
                $cleanMsg = $r->message;
                if (str_starts_with($cleanMsg, 'SN=') && str_contains($cleanMsg, ';')) {
                    $semiParts = explode(';', $cleanMsg);
                    $cleanMsg = implode('; ', array_slice($semiParts, 1));
                }
                $cleanMsg = \Illuminate\Support\Str::limit($cleanMsg, 40);
                $msgDisplay = '<span style="font-size: 8px; line-height: 1.15; word-break: break-word; display: block;">' . e($cleanMsg) . '</span>';
            }

            $rows[] = [
                $r->created_at ? $r->created_at->format('d M Y, H:i') : '-',
                $r->transaction ? $r->transaction->receipt_number : '-',
                $r->ref_id ?? '-',
                $r->customer_no ?? '-',
                $r->customer_name ?? '-',
                $r->buyer_sku_code ?? '-',
                strtoupper($r->provider ?? '-'),
                number_format($hargaModal, 0, ',', '.'),
                number_format($hargaJual, 0, ',', '.'),
                number_format($laba, 0, ',', '.'),
                ucfirst($r->status ?? '-'),
                $snDisplay,
                $msgDisplay
            ];
        }

        $rows[] = [
            '<strong>TOTAL</strong>', '', '', '', '', '', '', 
            '<strong>' . number_format($totalHargaModal, 0, ',', '.') . '</strong>', 
            '<strong>' . number_format($totalHargaJual, 0, ',', '.') . '</strong>', 
            '<strong>' . number_format($totalLaba, 0, ',', '.') . '</strong>', 
            '', '', ''
        ];

        return view('print.reports.generic', [
            'title' => 'Laporan Transaksi PPOB',
            'period' => $period,
            'columns' => $columns,
            'columnWidths' => $columnWidths,
            'alignments' => $alignments,
            'rows' => $rows
        ]);
    }

    private function printSupplierServiceLevel(Request $request)
    {
        $startDate = $request->input('start_date') ?: Carbon::now()->subMonths(3)->startOfMonth()->format('Y-m-d');
        $endDate = $request->input('end_date') ?: Carbon::now()->format('Y-m-d');
        $branchId = $request->input('branch_id', 'ALL');
        $supplierId = $request->input('supplier_id', 'ALL');
        $activeTab = $request->input('active_tab', 'scorecard');
        $statusFilter = $request->input('status', 'ALL');
        $gradeFilter = $request->input('grade', 'ALL');
        $discrepancyType = $request->input('discrepancy_type', 'ALL');
        $discrepancySort = $request->input('discrepancy_sort', 'impact_desc');
        $search = $request->input('search', '');

        $payload = [
            'start_date' => $startDate,
            'end_date' => $endDate,
            'branch_id' => $branchId,
            'supplier_id' => $supplierId,
            'status' => $statusFilter,
            'grade' => $gradeFilter,
            'discrepancy_type' => $discrepancyType,
            'discrepancy_sort' => $discrepancySort,
            'search' => $search,
            'scorecard_per_page' => 1000,
            'recon_per_page' => 1000,
            'discrepancy_per_page' => 1000,
        ];

        $service = app(\App\Services\SupplierServiceLevelService::class);
        $kpi = $service->getKpiSummary($payload);

        $scorecards = null;
        $reconciliations = null;
        $discrepancies = null;

        if ($activeTab === 'scorecard') {
            $scorecards = $service->getSupplierScorecards($payload);
            $reportTitle = 'Laporan Evaluasi & Rapor Kinerja Supplier';
            $tabLabel = '1. Rapor Kinerja Supplier';
        } elseif ($activeTab === 'reconciliation') {
            $reconciliations = $service->getPoReconciliations($payload);
            $reportTitle = 'Laporan Rekonsiliasi PO vs Penerimaan & Faktur';
            $tabLabel = '2. Rekonsiliasi PO vs Penerimaan';
        } else {
            $discrepancies = $service->getItemDiscrepancies($payload);
            $reportTitle = 'Laporan Audit Selisih Barang, Harga & Reject';
            $tabLabel = '3. Audit Selisih Barang & Harga';
        }

        $branchName = 'Semua Cabang';
        if ($branchId !== 'ALL') {
            $b = \App\Models\Branch::find($branchId);
            if ($b) $branchName = $b->name;
        }

        $supplierName = 'Semua Supplier';
        if ($supplierId !== 'ALL') {
            $s = \App\Models\Supplier::find($supplierId);
            if ($s) $supplierName = $s->name;
        }

        $organization = \App\Models\Organization::first();

        return view('print.reports.service-level-supplier', compact(
            'startDate', 'endDate', 'branchId', 'branchName', 'supplierId', 'supplierName',
            'activeTab', 'reportTitle', 'tabLabel', 'kpi', 'scorecards', 'reconciliations', 'discrepancies', 'organization'
        ));
    }
}
