<?php

namespace App\Console\Commands;

use App\Models\Branch;
use App\Models\EcommerceOrder;
use App\Models\GoodsReceipt;
use App\Models\PurchaseOrder;
use App\Models\PurchaseReturn;
use App\Models\StockAdjustment;
use App\Models\Transaction;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

#[Signature('app:send-daily-report {--date= : Tanggal laporan (YYYY-MM-DD atau yesterday)} {--chat-id= : Kirim hanya ke Telegram Chat ID tertentu} {--dry-run : Tampilkan laporan di console tanpa mengirim ke Telegram}')]
#[Description('Send daily sales, purchasing, and operational analysis report to Telegram per branch')]
class SendDailyReport extends Command
{
    public function handle()
    {
        $dateOpt = trim((string) $this->option('date'));
        if ($dateOpt === 'yesterday') {
            $targetDate = Carbon::yesterday();
        } elseif ($dateOpt !== '') {
            $targetDate = Carbon::parse($dateOpt);
        } else {
            $targetDate = Carbon::today();
        }
        $prevDate = $targetDate->copy()->subDay();

        $token = config('services.telegram.bot_token') ?? env('TELEGRAM_BOT_TOKEN');
        $isDryRun = (bool) $this->option('dry-run');
        $onlyChatId = trim((string) $this->option('chat-id'));

        if (!$token && !$isDryRun) {
            $this->error('TELEGRAM_BOT_TOKEN is not set in .env');
            return;
        }

        $branches = Branch::where('is_active', true)->orderBy('name')->get();

        $header = "📊 <b>LAPORAN HARIAN &amp; ANALISA CABANG</b>\n";
        $header .= "Tanggal: <b>" . $targetDate->format('d M Y') . "</b>\n\n";

        $branchBlocks = [];
        $grandTotalSales = 0.0;
        $grandPrevSales = 0.0;
        $grandTotalProfit = 0.0;
        $grandTotalTransactions = 0;
        $grandSalesReturnCount = 0;
        $grandSalesReturnAmount = 0.0;
        $grandVoidCount = 0;
        $grandVoidAmount = 0.0;
        $grandGrCount = 0;
        $grandGrAmount = 0.0;
        $grandPendingPoCount = 0;
        $grandPendingPoAmount = 0.0;

        foreach ($branches as $branch) {
            // 1. OFFLINE (POS): pisahkan penjualan normal vs retur penjualan vs void
            $offlineRaw = Transaction::where('branch_id', $branch->id)
                ->whereDate('transaction_date', $targetDate)
                ->with('items.product')
                ->get();

            $validOffline = $offlineRaw->where('is_voided', false);
            $voidOffline = $offlineRaw->where('is_voided', true);

            $salesOfflineTrx = $validOffline->filter(fn ($t) => strtoupper((string) $t->transaction_type) !== 'RETURN');
            $returnOfflineTrx = $validOffline->filter(fn ($t) => strtoupper((string) $t->transaction_type) === 'RETURN');

            $offlineSalesCount = $salesOfflineTrx->count();
            $offlineSalesGross = (float) $salesOfflineTrx->sum('final_amount');
            $salesReturnCount = $returnOfflineTrx->count();
            $salesReturnAmount = (float) $returnOfflineTrx->sum(fn ($t) => abs((float) $t->final_amount));

            $offlineNetSales = (float) $validOffline->sum('final_amount');
            $offlineProfit = (float) $validOffline->sum(fn ($trx) => $trx->gross_profit);

            $voidCount = $voidOffline->count();
            $voidAmount = (float) $voidOffline->sum(fn ($t) => abs((float) $t->final_amount));

            // 2. ONLINE (E-Commerce)
            $ecommerceOrders = EcommerceOrder::where('branch_id', $branch->id)
                ->whereDate('created_at', $targetDate)
                ->where('status', 'COMPLETED')
                ->with('items.product')
                ->get();

            $onlineTransactions = $ecommerceOrders->count();
            $onlineSales = (float) $ecommerceOrders->sum('total_amount');
            $onlineProfit = (float) $ecommerceOrders->sum(fn ($order) => $order->gross_profit);

            $totalTransactions = $offlineSalesCount + $onlineTransactions;
            $totalSales = $offlineNetSales + $onlineSales;
            $totalProfit = $offlineProfit + $onlineProfit;

            // Kemarin sebagai pembanding
            $prevOfflineSales = (float) Transaction::where('branch_id', $branch->id)
                ->whereDate('transaction_date', $prevDate)
                ->where('is_voided', false)
                ->sum('final_amount');
            $prevOnlineSales = (float) EcommerceOrder::where('branch_id', $branch->id)
                ->whereDate('created_at', $prevDate)
                ->where('status', 'COMPLETED')
                ->sum('total_amount');
            $prevTotalSales = $prevOfflineSales + $prevOnlineSales;

            // 3. TOP 2 PRODUK TERLARIS
            $topProducts = DB::table('transaction_items')
                ->join('transactions', 'transaction_items.transaction_id', '=', 'transactions.id')
                ->join('products', 'transaction_items.product_id', '=', 'products.id')
                ->where('transactions.branch_id', $branch->id)
                ->whereDate('transactions.transaction_date', $targetDate)
                ->where('transactions.is_voided', false)
                ->where(function ($q) {
                    $q->where('transactions.transaction_type', '!=', 'RETURN')
                      ->orWhereNull('transactions.transaction_type');
                })
                ->groupBy('products.id', 'products.name')
                ->select('products.name', DB::raw('SUM(transaction_items.quantity) as total_qty'))
                ->orderByDesc('total_qty')
                ->limit(2)
                ->get();

            // 4. PEMBELIAN & STOK
            $grQuery = GoodsReceipt::where('branch_id', $branch->id)
                ->whereDate('receipt_date', $targetDate)
                ->whereNotIn('status', ['CANCELLED', 'cancelled', 'DRAFT', 'draft']);
            $grCount = (clone $grQuery)->count();
            $grAmount = (float) (clone $grQuery)->sum('total_amount');

            $poCreatedQuery = PurchaseOrder::where('branch_id', $branch->id)
                ->whereDate('po_date', $targetDate)
                ->whereNotIn('status', ['cancelled', 'CANCELLED']);
            $poCreatedCount = (clone $poCreatedQuery)->count();
            $poCreatedAmount = (float) (clone $poCreatedQuery)->sum('total_amount');

            $poPendingQuery = PurchaseOrder::where('branch_id', $branch->id)
                ->where('status', 'pending_approval');
            $poPendingCount = (clone $poPendingQuery)->count();
            $poPendingAmount = (float) (clone $poPendingQuery)->sum('total_amount');

            $prQuery = PurchaseReturn::where('branch_id', $branch->id)
                ->whereDate('return_date', $targetDate)
                ->whereNotIn('status', ['CANCELLED', 'cancelled', 'DRAFT', 'draft', 'REJECTED', 'rejected']);
            $prCount = (clone $prQuery)->count();
            $prAmount = (float) (clone $prQuery)->sum('total_amount');

            $adjQuery = StockAdjustment::where('branch_id', $branch->id)
                ->whereDate('adjustment_date', $targetDate)
                ->whereIn('status', ['approved', 'APPROVED', 'completed', 'COMPLETED']);
            $adjCount = (clone $adjQuery)->count();
            $adjValue = (float) (clone $adjQuery)->sum('total_value');

            $hasActivity = ($totalTransactions + $salesReturnCount + $voidCount + $grCount + $poCreatedCount + $prCount + $adjCount) > 0;
            if (!$hasActivity) {
                continue;
            }

            $grandTotalSales += $totalSales;
            $grandPrevSales += $prevTotalSales;
            $grandTotalProfit += $totalProfit;
            $grandTotalTransactions += $totalTransactions;
            $grandSalesReturnCount += $salesReturnCount;
            $grandSalesReturnAmount += $salesReturnAmount;
            $grandVoidCount += $voidCount;
            $grandVoidAmount += $voidAmount;
            $grandGrCount += $grCount;
            $grandGrAmount += $grAmount;
            $grandPendingPoCount += $poPendingCount;
            $grandPendingPoAmount += $poPendingAmount;

            $safeBranch = htmlspecialchars($branch->name, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $block = "🏪 <b>CABANG: {$safeBranch}</b>\n";

            // Penjualan
            $block .= "🛒 <b>Penjualan</b>\n";
            $block .= "  • Offline (POS): " . number_format($offlineSalesCount, 0, ',', '.') . " Trx | Rp " . number_format($offlineSalesGross, 0, ',', '.') . "\n";
            if ($onlineTransactions > 0) {
                $block .= "  • Online: " . number_format($onlineTransactions, 0, ',', '.') . " Trx | Rp " . number_format($onlineSales, 0, ',', '.') . "\n";
            }
            if ($salesReturnCount > 0) {
                $block .= "  • Retur Penjualan: {$salesReturnCount} Trx (-Rp " . number_format($salesReturnAmount, 0, ',', '.') . ")\n";
            }

            $vsYesterdayText = '';
            if ($prevTotalSales > 0) {
                $diffPct = round((($totalSales - $prevTotalSales) / $prevTotalSales) * 100, 1);
                $sign = $diffPct >= 0 ? '+' : '';
                $vsYesterdayText = " ({$sign}{$diffPct}% vs kemarin)";
            }
            $marginPct = $totalSales > 0 ? round(($totalProfit / $totalSales) * 100, 1) : 0.0;
            $avgBasket = $totalTransactions > 0 ? ($totalSales / $totalTransactions) : 0.0;

            $block .= "  • Omset Netto: <b>Rp " . number_format($totalSales, 0, ',', '.') . "</b>{$vsYesterdayText}\n";
            $block .= "  • Laba Kotor: Rp " . number_format($totalProfit, 0, ',', '.') . " (Margin {$marginPct}%)\n";
            if ($totalTransactions > 0) {
                $block .= "  • Rata-rata Struk: Rp " . number_format($avgBasket, 0, ',', '.') . "/trx\n";
            }
            if ($topProducts->isNotEmpty()) {
                $topList = $topProducts->map(fn ($p) => htmlspecialchars($p->name, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . " (" . (float) $p->total_qty . ")")->implode(', ');
                $block .= "  • Terlaris: {$topList}\n";
            }

            // Pembelian & Stok
            $block .= "📦 <b>Pembelian &amp; Stok</b>\n";
            $grRatioText = '';
            if ($totalSales > 0 && $grAmount > 0) {
                $ratio = round(($grAmount / $totalSales) * 100, 1);
                $ratioLabel = $ratio <= 85 ? 'Sehat' : ($ratio <= 105 ? 'Waspada' : 'Tinggi');
                $grRatioText = " | Rasio Belanja/Omset: {$ratio}% ({$ratioLabel})";
            }
            $block .= "  • Barang Masuk (GR): {$grCount} Faktur (Rp " . number_format($grAmount, 0, ',', '.') . "){$grRatioText}\n";
            if ($poCreatedCount > 0 || $poPendingCount > 0) {
                $block .= "  • PO Hari Ini: {$poCreatedCount} PO (Rp " . number_format($poCreatedAmount, 0, ',', '.') . ") | Pending Approval: {$poPendingCount} PO\n";
            }
            if ($prCount > 0) {
                $block .= "  • Retur Pembelian: {$prCount} Dok (Rp " . number_format($prAmount, 0, ',', '.') . ")\n";
            }

            // Kontrol & Kesimpulan
            if ($voidCount > 0 || $adjCount > 0) {
                $block .= "⚠️ <b>Kontrol</b>\n";
                if ($voidCount > 0) {
                    $block .= "  • Void Kasir: {$voidCount} Trx (Rp " . number_format($voidAmount, 0, ',', '.') . ")\n";
                }
                if ($adjCount > 0) {
                    $adjSign = $adjValue >= 0 ? '+' : '-';
                    $block .= "  • Koreksi Stok: {$adjCount} Dok ({$adjSign}Rp " . number_format(abs($adjValue), 0, ',', '.') . ")\n";
                }
            }

            $insight = $this->buildBranchInsight($totalSales, $prevTotalSales, $grAmount, $poPendingCount);
            if ($insight !== '') {
                $block .= "💡 <i>{$insight}</i>\n";
            }
            $block .= "---------------------------\n";

            $branchBlocks[] = $block;
        }

        if (empty($branchBlocks)) {
            $this->info('No activity found for ' . $targetDate->format('Y-m-d') . '. No report sent.');
            return;
        }

        $grandVsPrev = '';
        if ($grandPrevSales > 0) {
            $gPct = round((($grandTotalSales - $grandPrevSales) / $grandPrevSales) * 100, 1);
            $gSign = $gPct >= 0 ? '+' : '';
            $grandVsPrev = " ({$gSign}{$gPct}% vs kemarin)";
        }
        $grandMargin = $grandTotalSales > 0 ? round(($grandTotalProfit / $grandTotalSales) * 100, 1) : 0.0;
        $grandGrRatio = $grandTotalSales > 0 ? round(($grandGrAmount / $grandTotalSales) * 100, 1) : 0.0;

        $footer = "\n📈 <b>RINGKASAN TOTAL SEMUA CABANG</b>\n";
        $footer .= "• Total Transaksi: " . number_format($grandTotalTransactions, 0, ',', '.') . " Trx\n";
        $footer .= "• Total Omset Netto: <b>Rp " . number_format($grandTotalSales, 0, ',', '.') . "</b>{$grandVsPrev}\n";
        $footer .= "• Total Laba Kotor: Rp " . number_format($grandTotalProfit, 0, ',', '.') . " (Margin {$grandMargin}%)\n";
        if ($grandSalesReturnCount > 0) {
            $footer .= "• Total Retur Penjualan: {$grandSalesReturnCount} Trx (Rp " . number_format($grandSalesReturnAmount, 0, ',', '.') . ")\n";
        }
        if ($grandVoidCount > 0) {
            $footer .= "• Total Void Kasir: {$grandVoidCount} Trx (Rp " . number_format($grandVoidAmount, 0, ',', '.') . ")\n";
        }
        $footer .= "• Total Barang Masuk (GR): {$grandGrCount} Faktur (Rp " . number_format($grandGrAmount, 0, ',', '.') . " — {$grandGrRatio}% dari omset)\n";
        if ($grandPendingPoCount > 0) {
            $footer .= "• Total PO Pending Approval: {$grandPendingPoCount} PO (Rp " . number_format($grandPendingPoAmount, 0, ',', '.') . ")\n";
        }
        $footer .= "\n<i>(Catatan: Perhitungan Laba Kotor berdasar HPP yang sudah termasuk PPN)</i>\n";

        $chunks = $this->chunkTelegramMessages($header, $branchBlocks, $footer);

        if ($isDryRun) {
            foreach ($chunks as $i => $chunk) {
                $this->line("=== CHUNK " . ($i + 1) . " (" . mb_strlen($chunk) . " chars) ===");
                $this->line(strip_tags($chunk));
            }
            return;
        }

        if ($onlyChatId !== '') {
            $sent = $this->sendChunksToChat($token, $onlyChatId, $chunks);
            $this->info("Test report sent ({$sent} message chunk(s)) to chat_id={$onlyChatId}.");
            return;
        }

        $recipients = User::where('is_active', true)
            ->whereNotNull('telegram_chat_id')
            ->whereIn('role', ['superadmin', 'super_admin', 'super-admin', 'owner', 'manager'])
            ->get();

        $organization = \App\Models\Organization::first();
        $groupId = $organization ? $organization->telegram_group_daily_report : null;

        if ($recipients->isEmpty() && !$groupId) {
            $this->warn('No eligible users or group found with a configured Telegram Chat ID.');
            return;
        }

        $successCount = 0;
        if ($groupId && $this->sendChunksToChat($token, $groupId, $chunks) > 0) {
            $successCount++;
        }
        foreach ($recipients as $user) {
            if ($this->sendChunksToChat($token, $user->telegram_chat_id, $chunks) > 0) {
                $successCount++;
            }
        }

        $this->info("Daily report sent successfully to {$successCount} recipients.");
    }

    protected function buildBranchInsight(float $sales, float $prevSales, float $grAmount, int $pendingPo): string
    {
        $parts = [];
        if ($prevSales > 0) {
            $pct = round((($sales - $prevSales) / $prevSales) * 100, 1);
            if ($pct >= 10) {
                $parts[] = "Omset naik +{$pct}% vs kemarin";
            } elseif ($pct <= -10) {
                $parts[] = "Omset turun {$pct}% vs kemarin";
            } else {
                $parts[] = "Omset stabil (" . ($pct >= 0 ? "+{$pct}%" : "{$pct}%") . " vs kemarin)";
            }
        }
        if ($sales > 0 && $grAmount > $sales) {
            $parts[] = "belanja masuk lebih besar dari omset";
        } elseif ($sales > 0 && $grAmount > 0) {
            $parts[] = "belanja masuk di bawah omset (cash flow terjaga)";
        }
        if ($pendingPo > 0) {
            $parts[] = "{$pendingPo} PO menunggu approval";
        }

        return ucfirst(implode(', ', $parts)) . ($parts ? '.' : '');
    }

    /**
     * Split long Telegram report cleanly at branch boundaries under 3,800 chars per message.
     *
     * @param  array<string>  $branchBlocks
     * @return array<string>
     */
    protected function chunkTelegramMessages(string $header, array $branchBlocks, string $footer, int $maxLen = 3800): array
    {
        $chunks = [];
        $current = $header;

        foreach ($branchBlocks as $block) {
            if (mb_strlen($current . $block) > $maxLen && $current !== $header) {
                $chunks[] = trim($current);
                $current = "📊 <b>LANJUTAN LAPORAN HARIAN</b>\n\n" . $block;
            } else {
                $current .= $block;
            }
        }

        if (mb_strlen($current . $footer) > $maxLen) {
            $chunks[] = trim($current);
            $chunks[] = trim($footer);
        } else {
            $chunks[] = trim($current . $footer);
        }

        return $chunks;
    }

    /**
     * @param  array<string>  $chunks
     */
    protected function sendChunksToChat(string $token, string|int $chatId, array $chunks): int
    {
        $sent = 0;
        foreach ($chunks as $chunk) {
            try {
                $response = Http::post("https://api.telegram.org/bot{$token}/sendMessage", [
                    'chat_id' => $chatId,
                    'text' => $chunk,
                    'parse_mode' => 'HTML',
                ]);
                if ($response->successful()) {
                    $sent++;
                } else {
                    Log::error("Failed to send daily report to {$chatId}: " . $response->body());
                }
            } catch (\Exception $e) {
                Log::error("Exception while sending daily report to {$chatId}: " . $e->getMessage());
            }
        }
        return $sent;
    }
}
