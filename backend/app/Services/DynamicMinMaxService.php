<?php

namespace App\Services;

use App\Models\Branch;
use App\Models\Product;
use App\Models\Stock;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class DynamicMinMaxService
{
    const DEFAULT_LEAD_TIME_DAYS = 3;
    const MAX_HOLDING_DAYS = 45;     // Plafon atas anti-overstock (maks 45 hari ADS)
    const MAX_MIN_DAYS = 20;         // Plafon atas untuk min (maks 20 hari ADS)
    const NEW_PRODUCT_GRACE_DAYS = 45; // Masa trial produk baru: jangan nolkan Min/Max manual jika belum ada jual
    const MIN_PRO_RATA_DAYS = 7;     // Pembagi hari minimal untuk produk/cabang umur < 30 hari agar aman dari spike

    /**
     * Calculate and update Min-Max dynamically for all products in a branch, or a specific product/supplier.
     *
     * Menggunakan Rolling 30 Hari Terakhir (periode 0) + bulan-bulan aktif sebelumnya (maks 12 periode),
     * dengan penanganan khusus cabang baru migrasi dan produk baru.
     *
     * @param string $branchId
     * @param string|null $productId
     * @param int $monthsCount Number of periods to evaluate (default 12)
     * @param string|null $supplierId
     * @param string|null $supplierDivisionId
     * @return array Summary of recalculation
     */
    public function recalculateForBranch(
        string $branchId, 
        ?string $productId = null, 
        int $monthsCount = 12,
        ?string $supplierId = null,
        ?string $supplierDivisionId = null
    ): array
    {
        $branch = Branch::find($branchId);
        if (!$branch) {
            throw new \InvalidArgumentException("Branch not found: {$branchId}");
        }

        $now = Carbon::now();
        $rolling30Start = $now->copy()->subDays(30);

        // 1. Determine the earliest live transaction date in SM Inventory for this branch
        $earliestLiveTx = DB::table('all_sales_items')
            ->where('branch_id', $branchId)
            ->min('transaction_date');

        if (!$earliestLiveTx) {
            $earliestLiveTx = DB::table('transactions')
                ->where('branch_id', $branchId)
                ->where(function ($q) {
                    $q->where('is_voided', 0)->orWhereNull('is_voided');
                })
                ->min('created_at');
        }

        $earliestLiveDate = $earliestLiveTx ? Carbon::parse($earliestLiveTx)->startOfMonth() : null;

        // 2. Periode 0 = Rolling 30 hari terakhir (live POS + E-Commerce)
        $rolling30Sales = [];
        $productFirstLiveSale = [];

        $rollingQuery = DB::table('all_sales_items')
            ->where('branch_id', $branchId)
            ->where('transaction_date', '>=', $rolling30Start)
            ->whereNotNull('product_id')
            ->select(
                'product_id',
                DB::raw('SUM(quantity) as total_qty'),
                DB::raw('MIN(transaction_date) as first_sale_at')
            )
            ->groupBy('product_id');

        if ($productId) {
            $rollingQuery->where('product_id', $productId);
        }

        foreach ($rollingQuery->get() as $r) {
            $rolling30Sales[$r->product_id] = max(0.0, (float)$r->total_qty);
            if ($r->first_sale_at) {
                $productFirstLiveSale[$r->product_id] = Carbon::parse($r->first_sale_at);
            }
        }

        // 3. Build historical completed monthly periods (1 .. monthsCount - 1) sebelum jendela rolling 30 hari
        //    agar tidak terjadi double-counting antara periode rolling 30 hari dan bulan kalender sebelumnya.
        $periods = [];
        $anchorMonth = $rolling30Start->copy()->startOfMonth();
        for ($i = 1; $i < $monthsCount; $i++) {
            $dt = $anchorMonth->copy()->subMonths($i);
            $periods[$i] = [
                'year' => $dt->year,
                'month' => $dt->month,
                'start_of_month' => $dt->copy()->startOfMonth(),
                'end_of_month' => $dt->copy()->endOfMonth(),
                'is_live' => $earliestLiveDate && $dt->greaterThanOrEqualTo($earliestLiveDate),
            ];
        }

        // 4. Aggregate historical monthly sales for periods 1 .. monthsCount - 1
        // Structure: $productMonthlySales[product_id][period_index] = qty
        $productMonthlySales = [];
        $productEarliestHistMonth = [];

        foreach ($periods as $idx => $p) {
            $year = $p['year'];
            $month = $p['month'];

            if ($p['is_live']) {
                $query = DB::table('all_sales_items')
                    ->where('branch_id', $branchId)
                    ->whereNotNull('product_id')
                    ->whereYear('transaction_date', $year)
                    ->whereMonth('transaction_date', $month)
                    ->select('product_id', DB::raw('SUM(quantity) as total_qty'))
                    ->groupBy('product_id');

                if ($productId) {
                    $query->where('product_id', $productId);
                }

                foreach ($query->get() as $r) {
                    $qty = max(0.0, (float)$r->total_qty);
                    $productMonthlySales[$r->product_id][$idx] = $qty;
                    if ($qty > 0) {
                        if (!isset($productEarliestHistMonth[$r->product_id]) || $p['start_of_month']->lt($productEarliestHistMonth[$r->product_id])) {
                            $productEarliestHistMonth[$r->product_id] = $p['start_of_month'];
                        }
                    }
                }
            } else {
                $query = DB::table('product_monthly_sales_histories')
                    ->where('branch_id', $branchId)
                    ->where('year', $year)
                    ->where('month', $month)
                    ->select('product_id', DB::raw('SUM(quantity_sold) as total_qty'))
                    ->groupBy('product_id');

                if ($productId) {
                    $query->where('product_id', $productId);
                }

                foreach ($query->get() as $r) {
                    $qty = max(0.0, (float)$r->total_qty);
                    $productMonthlySales[$r->product_id][$idx] = $qty;
                    if ($qty > 0) {
                        if (!isset($productEarliestHistMonth[$r->product_id]) || $p['start_of_month']->lt($productEarliestHistMonth[$r->product_id])) {
                            $productEarliestHistMonth[$r->product_id] = $p['start_of_month'];
                        }
                    }
                }
            }
        }

        // 5. Query stocks to update
        $stocksQuery = Stock::where('stocks.branch_id', $branchId)->with(['product']);
        if ($productId) {
            $stocksQuery->where('stocks.product_id', $productId);
        }
        if ($supplierId) {
            $stocksQuery->where(function ($q) use ($supplierId, $supplierDivisionId) {
                $q->where(function ($sq) use ($supplierId, $supplierDivisionId) {
                    $sq->where('stocks.supplier_id', $supplierId);
                    if ($supplierDivisionId) {
                        $sq->where('stocks.supplier_division_id', $supplierDivisionId);
                    }
                })->orWhere(function ($sq) use ($supplierId, $supplierDivisionId) {
                    $sq->whereNull('stocks.supplier_id')
                       ->whereHas('product', function ($pq) use ($supplierId, $supplierDivisionId) {
                           $pq->where('supplier_id', $supplierId);
                           if ($supplierDivisionId) {
                               $pq->where('supplier_division_id', $supplierDivisionId);
                           }
                       });
                });
            });
        }
        $stocks = $stocksQuery->get();

        $updatedCount = 0;
        $skippedNewCount = 0;
        $itemsRecalculated = [];
        $bulkUpdates = [];

        foreach ($stocks as $stock) {
            $pId = $stock->product_id;

            // Tentukan tanggal mulai aktif produk di cabang ini (paling awal antara histori jual, live jual, atau created_at stok)
            $candidates = [];
            if ($stock->created_at) {
                $candidates[] = Carbon::parse($stock->created_at);
            }
            if (isset($productFirstLiveSale[$pId])) {
                $candidates[] = $productFirstLiveSale[$pId];
            }
            if (isset($productEarliestHistMonth[$pId])) {
                $candidates[] = $productEarliestHistMonth[$pId];
            }

            $activeStartDate = null;
            foreach ($candidates as $cand) {
                if ($activeStartDate === null || $cand->lt($activeStartDate)) {
                    $activeStartDate = $cand;
                }
            }

            $activeDays = $activeStartDate ? max(1, (int)$activeStartDate->diffInDays($now)) : ($monthsCount * 30);
            $rollingQty = $rolling30Sales[$pId] ?? 0.0;
            $hasHistoricalSales = isset($productEarliestHistMonth[$pId]);
            $hasAnySales = $rollingQty > 0 || $hasHistoricalSales;

            // Fase 1 Produk Baru (Masa Trial / Grace Period < 45 hari & belum ada penjualan):
            // Pertahankan Min/Max manual awal yang sudah diinput MD/Purchasing (jangan dinolkan)
            if (!$hasAnySales && $activeDays < self::NEW_PRODUCT_GRACE_DAYS && ((float)$stock->min_qty > 0 || (float)$stock->max_qty > 0)) {
                $skippedNewCount++;
                continue;
            }

            // Bangun deret penjualan hanya untuk periode aktif produk di cabang
            $salesSeries = [];
            if ($hasAnySales && !$hasHistoricalSales && $activeDays < 30) {
                // Fase 2 Produk/Cabang Baru (< 30 hari & sudah mulai laku):
                // Pro-rata harian dengan batas bawah 7 hari agar aman dari lonjakan hari ke-1
                $effectiveDays = max(self::MIN_PRO_RATA_DAYS, $activeDays);
                $proRataMonthly = ($rollingQty / $effectiveDays) * 30.0;
                $salesSeries[] = $proRataMonthly;
            } else {
                // Periode 0: Rolling 30 hari terakhir
                $salesSeries[] = $rollingQty;

                // Periode 1..N-1: hanya ikutkan bulan historis di mana produk/cabang sudah aktif minimal 7 hari
                foreach ($periods as $idx => $p) {
                    $qty = $productMonthlySales[$pId][$idx] ?? 0.0;
                    if ($qty > 0 || $activeStartDate === null || $p['end_of_month']->gt($activeStartDate->copy()->addDays(7))) {
                        $salesSeries[] = $qty;
                    }
                }
            }

            // Lead time & Target Inventory Days mengacu ke hierarki Supplier / Sub-Divisi / Cabang
            $effSup = $stock->supplier_id ?: ($stock->product?->supplier_id ?? null);
            $effDiv = $stock->supplier_id ? $stock->supplier_division_id : ($stock->product?->supplier_division_id ?? null);

            if ($effSup) {
                $cycle = SuggestedOrderService::resolveInventoryCycle($effSup, $effDiv, $branchId);
                $leadTimeDays = (int)$cycle['lead_time'];
                $targetDays = (int)$cycle['target_days'];
            } else {
                $leadTimeDays = $stock->lead_time > 0 ? (int)$stock->lead_time : self::DEFAULT_LEAD_TIME_DAYS;
                $targetDays = $stock->desired_inventory_days > 0 ? (int)$stock->desired_inventory_days : 14;
            }

            // Calculate Dynamic Statistics (Standard Retail Periodic Review Formula)
            $calc = $this->calculateDynamicStats($salesSeries, $leadTimeDays, $targetDays);

            $oldMin = (int)$stock->min_qty;
            $oldMax = (int)$stock->max_qty;

            // Collect update payload for high-performance bulk update
            $bulkUpdates[] = [
                'id' => $stock->id,
                'min_qty' => $calc['min_qty'],
                'max_qty' => $calc['max_qty'],
                'safety_stock' => $calc['safety_stock'],
                'lead_time' => $leadTimeDays,
                'desired_inventory_days' => $targetDays,
            ];

            $updatedCount++;

            if ($updatedCount <= 50 || $stock->product_id === $productId) {
                $itemsRecalculated[] = [
                    'product_id' => $stock->product_id,
                    'lead_time' => $leadTimeDays,
                    'target_days' => $targetDays,
                    'avg_monthly_sales' => $calc['avg_monthly_sales'],
                    'ads' => $calc['ads'],
                    'std_dev' => $calc['std_dev'],
                    'safety_stock' => $calc['safety_stock'],
                    'old_min' => $oldMin,
                    'new_min' => $calc['min_qty'],
                    'old_max' => $oldMax,
                    'new_max' => $calc['max_qty'],
                ];
            }
        }

        // Ultra-fast bulk updates in chunks of 500 (replaces 5,000+ individual round-trip queries over remote MySQL network)
        if (!empty($bulkUpdates)) {
            $now = now()->toDateTimeString();
            foreach (array_chunk($bulkUpdates, 500) as $chunk) {
                $ids = [];
                $minCases = '';
                $maxCases = '';
                $safetyCases = '';
                $ltCases = '';
                $targetCases = '';
                $minBindings = [];
                $maxBindings = [];
                $safetyBindings = [];
                $ltBindings = [];
                $targetBindings = [];

                foreach ($chunk as $item) {
                    $ids[] = $item['id'];

                    $minCases .= "WHEN ? THEN ? ";
                    $minBindings[] = $item['id'];
                    $minBindings[] = $item['min_qty'];

                    $maxCases .= "WHEN ? THEN ? ";
                    $maxBindings[] = $item['id'];
                    $maxBindings[] = $item['max_qty'];

                    $safetyCases .= "WHEN ? THEN ? ";
                    $safetyBindings[] = $item['id'];
                    $safetyBindings[] = $item['safety_stock'];

                    $ltCases .= "WHEN ? THEN ? ";
                    $ltBindings[] = $item['id'];
                    $ltBindings[] = $item['lead_time'];

                    $targetCases .= "WHEN ? THEN ? ";
                    $targetBindings[] = $item['id'];
                    $targetBindings[] = $item['desired_inventory_days'];
                }

                $idPlaceholders = implode(',', array_fill(0, count($ids), '?'));
                $bindings = array_merge($minBindings, $maxBindings, $safetyBindings, $ltBindings, $targetBindings, $ids);

                DB::update("
                    UPDATE stocks 
                    SET 
                        min_qty = CASE id {$minCases} END,
                        max_qty = CASE id {$maxCases} END,
                        safety_stock = CASE id {$safetyCases} END,
                        lead_time = CASE id {$ltCases} END,
                        desired_inventory_days = CASE id {$targetCases} END,
                        updated_at = '{$now}'
                    WHERE id IN ({$idPlaceholders})
                ", $bindings);
            }
        }

        // Clear suggested order cache
        app(SuggestedOrderService::class)->clearCache($branchId);

        return [
            'branch_id' => $branchId,
            'branch_name' => $branch->name,
            'total_stocks_evaluated' => $stocks->count(),
            'total_stocks_updated' => $updatedCount,
            'months_evaluated' => $monthsCount,
            'earliest_live_pos_date' => $earliestLiveDate ? $earliestLiveDate->format('Y-m') : 'None (All Migration)',
            'sample_results' => $itemsRecalculated,
        ];
    }

    /**
     * Hitung ulang Min-Max Dinamis untuk seluruh produk milik Supplier / Sub-Divisi tertentu
     * pada satu cabang atau semua cabang.
     */
    public function recalculateForSupplier(string $supplierId, ?string $divisionId = null, ?string $branchId = null, int $monthsCount = 12): array
    {
        $branches = $branchId ? Branch::where('id', $branchId)->get() : Branch::all();
        $totalEvaluated = 0;
        $totalUpdated = 0;

        foreach ($branches as $branch) {
            $res = $this->recalculateForBranch($branch->id, null, $monthsCount, $supplierId, $divisionId);
            $totalEvaluated += $res['total_stocks_evaluated'];
            $totalUpdated += $res['total_stocks_updated'];
        }

        return [
            'total_stocks_evaluated' => $totalEvaluated,
            'total_stocks_updated' => $totalUpdated,
        ];
    }

    /**
     * Compute statistical values adapting Standard Retail Periodic Review (s, S) policy:
     *
     * Avg = Sum / N
     * ADS = Avg / 30
     * SD  = sqrt( Sum((x - Avg)^2) / N )  [Population STDEV]
     * LT_month = LT / 30
     * SS  = ceil( SD * sqrt(LT_month) )
     * Min = ceil( (Avg * LT_month) + SS )   [Reorder Point for Lead Time]
     * Max = Min + ceil( ADS * TargetDays )   [Order-Up-To Level for Target Inventory Cycle]
     */
    public function calculateDynamicStats(array $monthlySales, int $leadTimeDays, int $targetInventoryDays = 14): array
    {
        $n = count($monthlySales);
        if ($n === 0) {
            return [
                'avg_monthly_sales' => 0.0,
                'ads' => 0.0,
                'std_dev' => 0.0,
                'safety_stock' => 0,
                'min_qty' => 0,
                'max_qty' => 0,
            ];
        }

        // 1. Average Monthly Sales
        $sum = array_sum($monthlySales);
        $avg = $sum / $n;
        $ads = $avg / 30.0;

        // 2. Standard Deviation (Population STDEV.P)
        $varianceSum = 0.0;
        foreach ($monthlySales as $val) {
            $varianceSum += pow($val - $avg, 2);
        }
        $stdDev = sqrt($varianceSum / $n);

        // If product has zero sales across all months
        if ($avg <= 0.0001) {
            return [
                'avg_monthly_sales' => 0.0,
                'ads' => 0.0,
                'std_dev' => 0.0,
                'safety_stock' => 0,
                'min_qty' => 0,
                'max_qty' => 0,
            ];
        }

        // 3. Lead Time Factor (in months)
        $ltFactor = $leadTimeDays / 30.0;

        // 4. Safety Stock (SS) = SD * sqrt(LT / 30)
        //    Saat periode aktif masih sedikit (N < 3, misal produk/cabang baru), SD belum stabil (atau 0),
        //    sehingga gunakan fallback konservatif 50% dari kebutuhan Lead Time.
        $safetyStock = (int)ceil($stdDev * sqrt($ltFactor));
        if ($n < 3) {
            $fallbackSS = (int)ceil(0.5 * $ads * max(1, $leadTimeDays));
            $safetyStock = max($safetyStock, $fallbackSS);
        }

        // 5. Raw Min = (Avg * (LT / 30)) + SS [Mengamankan toko selama waktu kirim Lead Time]
        $rawMin = (int)ceil(($avg * $ltFactor) + $safetyStock);

        // 6. Raw Max = Min + Kebutuhan Penjualan selama Siklus Target Inventori (Order Cycle)
        $cycleDemand = (int)ceil($ads * max(1, $targetInventoryDays));
        $rawMax = $rawMin + max(1, $cycleDemand);

        // 7. Safety Rails (Plafon Pengaman Anti-Overstock)
        // Minimum cannot be 0 for active selling product
        $minQty = max(1, $rawMin);
        $maxQty = max($minQty + 1, $rawMax);

        // Upper bound: Max should not exceed maximum holding days
        $effectiveMaxCapDays = max(self::MAX_HOLDING_DAYS, $targetInventoryDays + $leadTimeDays + 7);
        $maxCap = (int)ceil($ads * $effectiveMaxCapDays);
        if ($maxCap > 0) {
            $maxQty = min($maxQty, max($minQty + 1, $maxCap));
        }

        // Upper bound: Min should not exceed 20 days of ADS
        $minCap20Days = (int)ceil($ads * self::MAX_MIN_DAYS);
        if ($minCap20Days > 0) {
            $minQty = min($minQty, max(1, $minCap20Days));
            // Ensure Max is still >= Min + 1
            $maxQty = max($minQty + 1, $maxQty);
        }

        return [
            'avg_monthly_sales' => round($avg, 2),
            'ads' => round($ads, 2),
            'std_dev' => round($stdDev, 2),
            'safety_stock' => $safetyStock,
            'min_qty' => $minQty,
            'max_qty' => $maxQty,
        ];
    }
}
