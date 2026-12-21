<?php

namespace App\Services;

use App\Models\Product;
use App\Models\Stock;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Carbon\Carbon;

class SuggestedOrderService
{
    const FORECAST_DAYS = 30;

    protected array $aiCache = [];
    protected array $stockCalculationCache = [];
    protected array $branchSales30DaysCache = [];
    protected array $branchSales90DaysCache = [];
    protected array $branchOnOrderCache = [];
    protected array $branchWmaSalesCache = [];
    protected static array $cycleLookupCache = [];
    protected static ?array $preloadedCycleData = null;

    public static function clearCycleCache(): void
    {
        self::$cycleLookupCache = [];
        self::$preloadedCycleData = null;
    }

    protected static function ensureCycleDataLoaded(): void
    {
        if (self::$preloadedCycleData !== null) {
            return;
        }

        try {
            $suppliers = DB::table('suppliers')
                ->select('id', 'default_lead_time_days', 'default_inventory_days')
                ->get()
                ->keyBy('id')
                ->toArray();

            $divisions = DB::table('supplier_divisions')
                ->select('id', 'supplier_id', 'lead_time_days', 'inventory_days')
                ->get()
                ->keyBy('id')
                ->toArray();

            $branchSettings = [];
            if (\Illuminate\Support\Facades\Schema::hasTable('supplier_branch_settings')) {
                $rows = DB::table('supplier_branch_settings')
                    ->select('supplier_id', 'supplier_division_id', 'branch_id', 'lead_time_days', 'inventory_days', 'notes')
                    ->get();
                foreach ($rows as $row) {
                    $divKey = $row->supplier_division_id ?: '_ALL_';
                    $branchSettings[$row->supplier_id][$row->branch_id][$divKey] = $row;
                }
            }

            self::$preloadedCycleData = [
                'suppliers' => $suppliers,
                'divisions' => $divisions,
                'branch_settings' => $branchSettings,
            ];
        } catch (\Throwable $e) {
            self::$preloadedCycleData = [
                'suppliers' => [],
                'divisions' => [],
                'branch_settings' => [],
            ];
        }
    }

    /**
     * Resolusi berjenjang Target Inventori (Siklus Kunjungan Sales) & Lead Time:
     * 1. Pengaturan Cabang + Sub-Divisi Spesifik (supplier_branch_settings)
     * 2. Pengaturan Cabang Umum untuk Supplier (supplier_branch_settings dengan supplier_division_id = NULL)
     * 3. Pengaturan Sub-Divisi Default (supplier_divisions)
     * 4. Pengaturan Default Supplier Utama (suppliers)
     * 5. Fallback Sistem (Lead Time = 3 hari, Target Inventori = 14 hari)
     */
    public static function resolveInventoryCycle(?string $supplierId, ?string $divisionId = null, ?string $branchId = null): array
    {
        if (!$supplierId) {
            return [
                'lead_time' => 3,
                'target_days' => 14,
                'source' => 'default_system',
                'source_label' => 'Default Sistem',
                'notes' => null,
            ];
        }

        $cacheKey = "{$supplierId}|" . ($divisionId ?: '') . "|" . ($branchId ?: '');
        if (isset(self::$cycleLookupCache[$cacheKey])) {
            return self::$cycleLookupCache[$cacheKey];
        }

        self::ensureCycleDataLoaded();

        $suppliers = self::$preloadedCycleData['suppliers'] ?? [];
        $divisions = self::$preloadedCycleData['divisions'] ?? [];
        $branchSettings = self::$preloadedCycleData['branch_settings'] ?? [];

        $sup = $suppliers[$supplierId] ?? null;
        $div = ($divisionId && isset($divisions[$divisionId])) ? $divisions[$divisionId] : null;

        $branchDivSetting = ($branchId && $divisionId)
            ? ($branchSettings[$supplierId][$branchId][$divisionId] ?? null)
            : null;
        $branchGeneralSetting = $branchId
            ? ($branchSettings[$supplierId][$branchId]['_ALL_'] ?? null)
            : null;

        $targetDays = null;
        $source = 'default_system';
        $sourceLabel = 'Default Supplier';
        $notes = null;

        if ($branchDivSetting && (int)($branchDivSetting->inventory_days ?? 0) > 0) {
            $targetDays = (int)$branchDivSetting->inventory_days;
            $source = 'branch_division';
            $sourceLabel = 'Khusus Cabang & Sub-Divisi';
            $notes = $branchDivSetting->notes ?? null;
        } elseif ($branchGeneralSetting && (int)($branchGeneralSetting->inventory_days ?? 0) > 0) {
            $targetDays = (int)$branchGeneralSetting->inventory_days;
            $source = 'branch_supplier';
            $sourceLabel = 'Khusus Cabang';
            $notes = $branchGeneralSetting->notes ?? null;
        } elseif ($div && (int)($div->inventory_days ?? 0) > 0) {
            $targetDays = (int)$div->inventory_days;
            $source = 'division';
            $sourceLabel = 'Sub-Divisi Supplier';
        } elseif ($sup && (int)($sup->default_inventory_days ?? 0) > 0) {
            $targetDays = (int)$sup->default_inventory_days;
            $source = 'supplier';
            $sourceLabel = 'Default Supplier';
        } else {
            $targetDays = 14;
        }

        $leadTime = null;
        if ($branchDivSetting && (int)($branchDivSetting->lead_time_days ?? 0) > 0) {
            $leadTime = (int)$branchDivSetting->lead_time_days;
        } elseif ($branchGeneralSetting && (int)($branchGeneralSetting->lead_time_days ?? 0) > 0) {
            $leadTime = (int)$branchGeneralSetting->lead_time_days;
        } elseif ($div && (int)($div->lead_time_days ?? 0) > 0) {
            $leadTime = (int)$div->lead_time_days;
        } elseif ($sup && (int)($sup->default_lead_time_days ?? 0) > 0) {
            $leadTime = (int)$sup->default_lead_time_days;
        } else {
            $leadTime = 3;
        }

        return self::$cycleLookupCache[$cacheKey] = [
            'lead_time' => $leadTime,
            'target_days' => $targetDays,
            'source' => $source,
            'source_label' => $sourceLabel,
            'notes' => $notes,
        ];
    }

    /**
     * Sinkronkan kolom lead_time & desired_inventory_days di tabel stocks (Stok Cabang)
     * agar selalu mengacu pada settingan Supplier / Sub-Divisi / Cabang terbaru.
     */
    public static function syncBranchStocksCycle(string $supplierId, ?string $divisionId = null, ?string $branchId = null): void
    {
        self::clearCycleCache();

        try {
            $query = DB::table('stocks')
                ->leftJoin('products', 'stocks.product_id', '=', 'products.id')
                ->select(
                    'stocks.id',
                    'stocks.branch_id',
                    DB::raw('COALESCE(stocks.supplier_id, products.supplier_id) as eff_supplier_id'),
                    DB::raw('CASE WHEN stocks.supplier_id IS NOT NULL THEN stocks.supplier_division_id ELSE products.supplier_division_id END as eff_division_id')
                )
                ->where(function ($q) use ($supplierId) {
                    $q->where('stocks.supplier_id', $supplierId)
                      ->orWhere(function ($sq) use ($supplierId) {
                          $sq->whereNull('stocks.supplier_id')
                             ->where('products.supplier_id', $supplierId);
                      });
                });

            if ($branchId) {
                $query->where('stocks.branch_id', $branchId);
            }

            if ($divisionId) {
                $query->where(function ($q) use ($divisionId) {
                    $q->where('stocks.supplier_division_id', $divisionId)
                      ->orWhere(function ($sq) use ($divisionId) {
                          $sq->whereNull('stocks.supplier_id')
                             ->where('products.supplier_division_id', $divisionId);
                      });
                });
            }

            $rows = $query->get();
            if ($rows->isEmpty()) {
                return;
            }

            // Kelompokkan berdasarkan pasangan (lead_time, target_days) agar hanya perlu sedikit bulk UPDATE query
            $groupedIds = [];
            $affectedBranches = [];
            foreach ($rows as $row) {
                $cycle = self::resolveInventoryCycle($row->eff_supplier_id, $row->eff_division_id, $row->branch_id);
                $key = $cycle['lead_time'] . '_' . $cycle['target_days'];
                $groupedIds[$key]['lead_time'] = $cycle['lead_time'];
                $groupedIds[$key]['target_days'] = $cycle['target_days'];
                $groupedIds[$key]['ids'][] = $row->id;
                if ($row->branch_id) {
                    $affectedBranches[$row->branch_id] = true;
                }
            }

            foreach ($groupedIds as $group) {
                foreach (array_chunk($group['ids'], 500) as $idChunk) {
                    DB::table('stocks')
                        ->whereIn('id', $idChunk)
                        ->update([
                            'lead_time' => $group['lead_time'],
                            'desired_inventory_days' => $group['target_days'],
                        ]);
                }
            }

            foreach (array_keys($affectedBranches) as $bId) {
                Cache::forget("suggested_orders_ai_{$bId}");
                Cache::forget("restock_needed_stock_ids_{$bId}");
            }
            Cache::forget("suggested_orders_ai_all");
            Cache::forget("restock_needed_stock_ids_all");

            // Otomatis picu kalkulasi ulang Min-Max Dinamis & Safety Stock untuk produk supplier ini
            app(\App\Services\DynamicMinMaxService::class)->recalculateForSupplier($supplierId, $divisionId, $branchId);
        } catch (\Throwable $e) {
            Log::warning("Gagal sinkronisasi siklus stok cabang untuk supplier {$supplierId}: " . $e->getMessage());
        }
    }

    public function clearCache(?string $branchId = null): void
    {
        self::clearCycleCache();
        $this->aiCache = [];
        $this->stockCalculationCache = [];
        $this->branchSales30DaysCache = [];
        $this->branchSales90DaysCache = [];
        $this->branchOnOrderCache = [];
        $this->branchWmaSalesCache = [];

        if ($branchId) {
            Cache::forget("suggested_orders_ai_{$branchId}");
            Cache::forget("restock_needed_stock_ids_{$branchId}");
        } else {
            Cache::forget("suggested_orders_ai_all");
            Cache::forget("restock_needed_stock_ids_all");
            try {
                $branchIds = \App\Models\Branch::pluck('id');
                foreach ($branchIds as $bId) {
                    Cache::forget("suggested_orders_ai_{$bId}");
                    Cache::forget("restock_needed_stock_ids_{$bId}");
                }
            } catch (\Exception $e) {
                // Ignore if database connection is not ready
            }
        }
    }

    public function getBranchSales30Days(?string $branchId = null): array
    {
        $cacheKey = $branchId ?: 'all';
        if (isset($this->branchSales30DaysCache[$cacheKey])) {
            return $this->branchSales30DaysCache[$cacheKey];
        }

        $thirtyDaysAgo = Carbon::now()->subDays(30);
        $query = DB::table('transaction_items')
            ->join('transactions', 'transaction_items.transaction_id', '=', 'transactions.id')
            ->where('transactions.created_at', '>=', $thirtyDaysAgo)
            ->where(function ($q) {
                $q->where('transactions.is_voided', 0)->orWhereNull('transactions.is_voided');
            });

        if ($branchId) {
            $query->where('transactions.branch_id', $branchId);
        }

        $sales = $query->groupBy('transaction_items.product_id')
            ->select('transaction_items.product_id', DB::raw('SUM(transaction_items.quantity) as total_qty'))
            ->pluck('total_qty', 'product_id')
            ->toArray();

        // Fallback & Continuous Time-Series:
        // Untuk cabang yang baru migrasi (< 30 hari), gabungkan kasir baru + sisa proporsi histori
        if ($branchId) {
            $earliestTx = DB::table('transactions')
                ->where('branch_id', $branchId)
                ->where(function ($q) {
                    $q->where('is_voided', 0)->orWhereNull('is_voided');
                })
                ->min('created_at');
            $earliestLive = $earliestTx ? Carbon::parse($earliestTx) : null;
            $now = Carbon::now();

            $latestPeriods = DB::table('product_monthly_sales_histories')
                ->where('branch_id', $branchId)
                ->select('year', 'month')
                ->distinct()
                ->orderByDesc('year')
                ->orderByDesc('month')
                ->take(3)
                ->get();

            if ($latestPeriods->isNotEmpty()) {
                $histSales = DB::table('product_monthly_sales_histories')
                    ->where('branch_id', $branchId)
                    ->where(function ($q) use ($latestPeriods) {
                        foreach ($latestPeriods as $p) {
                            $q->orWhere(function ($sq) use ($p) {
                                $sq->where('year', $p->year)->where('month', $p->month);
                            });
                        }
                    })
                    ->groupBy('product_id')
                    ->select('product_id', DB::raw('ROUND(AVG(quantity_sold), 1) as avg_monthly'))
                    ->pluck('avg_monthly', 'product_id')
                    ->toArray();

                $liveDays = $earliestLive ? min(30, max(1, (int)$earliestLive->diffInDays($now))) : 0;
                $remRatio = $earliestLive ? max(0, (30 - $liveDays) / 30) : 1.0;

                foreach ($histSales as $prodId => $avgQty) {
                    $liveVal = (float)($sales[$prodId] ?? 0);
                    $histVal = (float)$avgQty;
                    if ($earliestLive && $liveDays < 30) {
                        $sales[$prodId] = round($liveVal + ($remRatio * $histVal), 1);
                    } elseif (!isset($sales[$prodId]) || (float)$sales[$prodId] <= 0) {
                        $sales[$prodId] = $histVal;
                    }
                }
            }
        }

        $this->branchSales30DaysCache[$cacheKey] = $sales;
        return $sales;
    }

    public function getBranchSales90Days(?string $branchId = null): array
    {
        $cacheKey = $branchId ?: 'all';
        if (isset($this->branchSales90DaysCache[$cacheKey])) {
            return $this->branchSales90DaysCache[$cacheKey];
        }

        $ninetyDaysAgo = Carbon::now()->subDays(90);
        $query = DB::table('transaction_items')
            ->join('transactions', 'transaction_items.transaction_id', '=', 'transactions.id')
            ->where('transactions.created_at', '>=', $ninetyDaysAgo)
            ->where(function ($q) {
                $q->where('transactions.is_voided', 0)->orWhereNull('transactions.is_voided');
            });

        if ($branchId) {
            $query->where('transactions.branch_id', $branchId);
        }

        $sales = $query->groupBy('transaction_items.product_id')
            ->select('transaction_items.product_id', DB::raw('SUM(transaction_items.quantity) as total_qty'))
            ->pluck('total_qty', 'product_id')
            ->toArray();

        // Continuous Time-Series Stitching:
        // Only pull pre-migration months from ProductMonthlySalesHistory if the 90-day window reaches back before earliest live transaction
        if ($branchId) {
            $earliestTx = DB::table('transactions')
                ->where('branch_id', $branchId)
                ->where(function ($q) {
                    $q->where('is_voided', 0)->orWhereNull('is_voided');
                })
                ->min('created_at');
            $earliestLive = $earliestTx ? Carbon::parse($earliestTx) : null;

            // If branch is NOT live yet, or has been live for less than 90 days:
            if (!$earliestLive || $earliestLive->gt($ninetyDaysAgo)) {
                $refDate = Carbon::now();
                $preLiveCutoff = $earliestLive ? $earliestLive->copy()->startOfMonth() : $refDate;

                $preLivePeriods = [];
                for ($i = 1; $i <= 3; $i++) {
                    $dt = $refDate->copy()->subMonths($i);
                    if ($dt->lt($preLiveCutoff)) {
                        $preLivePeriods[] = ['year' => $dt->year, 'month' => $dt->month];
                    }
                }

                if (!empty($preLivePeriods)) {
                    $histQuery = DB::table('product_monthly_sales_histories')
                        ->where('branch_id', $branchId)
                        ->where(function ($q) use ($preLivePeriods) {
                            foreach ($preLivePeriods as $p) {
                                $q->orWhere(function ($sq) use ($p) {
                                    $sq->where('year', $p['year'])->where('month', $p['month']);
                                });
                            }
                        })
                        ->groupBy('product_id')
                        ->select('product_id', DB::raw('SUM(quantity_sold) as hist_qty'))
                        ->pluck('hist_qty', 'product_id');

                    foreach ($histQuery as $pId => $qty) {
                        $sales[$pId] = ((float)($sales[$pId] ?? 0)) + (float)$qty;
                    }
                }
            }
        }

        $this->branchSales90DaysCache[$cacheKey] = $sales;
        return $sales;
    }

    /**
     * Ekstrak isi kemasan karton/dus dari metadata atau teks nama produk (misal: /24, /12, P10/25, ISI 40).
     */
    public static function extractCartonQuantity($product): ?int
    {
        if (!$product) return null;

        // 1. Cek metadata eksplisit
        $meta = is_array($product->metadata) ? $product->metadata : (json_decode($product->metadata ?? '[]', true) ?? []);
        if (!empty($meta['carton_quantity']) && (int)$meta['carton_quantity'] > 1) {
            return (int)$meta['carton_quantity'];
        }
        if (!empty($meta['pcs_per_carton']) && (int)$meta['pcs_per_carton'] > 1) {
            return (int)$meta['pcs_per_carton'];
        }

        // 2. Deteksi dari nama produk
        $name = $product->name ?? '';

        // Pola A: Angka dalam kurung/siku di dekat akhir nama: misal (24), [40], (12)*, (30)
        // Hindari kode produk 4 digit seperti (5078) atau (2184)
        if (preg_match('/[\(\[]\s*(\d{1,3})\s*[\)\]]\s*\*?\s*(?:\(\d+\))?\s*$/i', $name, $m)) {
            $val = (int)$m[1];
            if ($val >= 2 && $val <= 250) {
                return $val;
            }
        }

        // Pola B: Slash atau asterisk di dekat akhir nama: misal /24, /12, /6, /72, P10/25, *24
        // Jika ada beberapa slash (misal 900/380/12), ambil slash TERAKHIR yang merupakan kemasan dus
        if (preg_match_all('/(?:\/|\*)\s*(\d{1,3})\s*(?:PCS)?\s*(?:\(\d+\)|\*|\s*$)/i', $name, $allM)) {
            $last = end($allM[1]);
            $val = (int)$last;
            if ($val >= 2 && $val <= 250) {
                return $val;
            }
        }

        // Pola C: Keyword eksplisit: ISI 24, @24, X 24
        if (preg_match('/\b(?:isi|x|@)\s*(\d{1,3})\s*(?:pcs)?\b/i', $name, $m)) {
            $val = (int)$m[1];
            if ($val >= 2 && $val <= 250) {
                return $val;
            }
        }

        return null;
    }

    /**
     * Hitung total kuantitas barang yang sedang dipesan (PO On-Order / Dalam Perjalanan / Belum Diterima).
     */
    public function getBranchOnOrderQuantities(?string $branchId = null): array
    {
        $cacheKey = $branchId ?: 'all';
        if (isset($this->branchOnOrderCache[$cacheKey])) {
            return $this->branchOnOrderCache[$cacheKey];
        }

        $today = now()->toDateString();
        $query = DB::table('purchase_order_items')
            ->join('purchase_orders', 'purchase_order_items.purchase_order_id', '=', 'purchase_orders.id')
            ->whereIn('purchase_orders.status', ['approved', 'pending_approval', 'partially_received'])
            ->where(function ($sub) use ($today) {
                $sub->whereNull('purchase_orders.expired_date')
                    ->orWhereDate('purchase_orders.expired_date', '>=', $today);
            });

        if ($branchId) {
            $query->where('purchase_orders.branch_id', $branchId);
        }

        $onOrder = $query->groupBy('purchase_order_items.product_id')
            ->select(
                'purchase_order_items.product_id',
                DB::raw('SUM(GREATEST(0, purchase_order_items.quantity_ordered - COALESCE(purchase_order_items.quantity_received, 0))) as total_on_order')
            )
            ->pluck('total_on_order', 'product_id')
            ->map(fn($v) => (float)$v)
            ->toArray();

        $this->branchOnOrderCache[$cacheKey] = $onOrder;
        return $onOrder;
    }

    /**
     * Hitung Weighted Moving Average (WMA 3 Bulan) sesuai Sheet 2 Forecast_PO.xlsx:
     * P1 (30 hari terakhir): Bobot 3 (50%)
     * P2 (31-60 hari lalu):  Bobot 2 (33.3%)
     * P3 (61-90 hari lalu):  Bobot 1 (16.7%)
     * WMA Monthly = (3*P1 + 2*P2 + 1*P3) / 6
     * ADS = WMA Monthly / 30
     */
    public function getBranchWmaSales(?string $branchId = null): array
    {
        $cacheKey = $branchId ?: 'all';
        if (isset($this->branchWmaSalesCache[$cacheKey])) {
            return $this->branchWmaSalesCache[$cacheKey];
        }

        $now = Carbon::now();
        $thirtyDaysAgo = $now->copy()->subDays(30);
        $sixtyDaysAgo = $now->copy()->subDays(60);
        $ninetyDaysAgo = $now->copy()->subDays(90);

        // Ambil transaksi live POS 3 periode
        $queryBase = DB::table('transaction_items')
            ->join('transactions', 'transaction_items.transaction_id', '=', 'transactions.id')
            ->where(function ($q) {
                $q->where('transactions.is_voided', 0)->orWhereNull('transactions.is_voided');
            });
        if ($branchId) {
            $queryBase->where('transactions.branch_id', $branchId);
        }

        $p1Sales = (clone $queryBase)
            ->whereBetween('transactions.created_at', [$thirtyDaysAgo, $now])
            ->groupBy('transaction_items.product_id')
            ->select('transaction_items.product_id', DB::raw('SUM(transaction_items.quantity) as qty'))
            ->pluck('qty', 'product_id')
            ->toArray();

        $p2Sales = (clone $queryBase)
            ->whereBetween('transactions.created_at', [$sixtyDaysAgo, $thirtyDaysAgo])
            ->groupBy('transaction_items.product_id')
            ->select('transaction_items.product_id', DB::raw('SUM(transaction_items.quantity) as qty'))
            ->pluck('qty', 'product_id')
            ->toArray();

        $p3Sales = (clone $queryBase)
            ->whereBetween('transactions.created_at', [$ninetyDaysAgo, $sixtyDaysAgo])
            ->groupBy('transaction_items.product_id')
            ->select('transaction_items.product_id', DB::raw('SUM(transaction_items.quantity) as qty'))
            ->pluck('qty', 'product_id')
            ->toArray();

        // Sambung histori Excel sebelum migrasi jika cabang aktif < 90 hari
        if ($branchId) {
            $earliestTx = DB::table('transactions')
                ->where('branch_id', $branchId)
                ->where(function ($q) {
                    $q->where('is_voided', 0)->orWhereNull('is_voided');
                })
                ->min('created_at');
            $earliestLive = $earliestTx ? Carbon::parse($earliestTx) : null;

            if (!$earliestLive || $earliestLive->gt($ninetyDaysAgo)) {
                $preLiveCutoff = $earliestLive ? $earliestLive->copy()->startOfMonth() : $now;
                $liveDays = $earliestLive ? min(30, max(1, (int)$earliestLive->diffInDays($now))) : 0;
                $remRatio = $earliestLive ? max(0, (30 - $liveDays) / 30) : 1.0;

                for ($m = 1; $m <= 3; $m++) {
                    $dt = $now->copy()->subMonths($m);
                    if ($dt->lt($preLiveCutoff)) {
                        $hist = DB::table('product_monthly_sales_histories')
                            ->where('branch_id', $branchId)
                            ->where('year', $dt->year)
                            ->where('month', $dt->month)
                            ->groupBy('product_id')
                            ->select('product_id', DB::raw('SUM(quantity_sold) as qty'))
                            ->pluck('qty', 'product_id');

                        foreach ($hist as $pId => $qty) {
                            if ($m == 1) {
                                if ($earliestLive && $liveDays < 30) {
                                    $p1Sales[$pId] = round(((float)($p1Sales[$pId] ?? 0)) + ($remRatio * (float)$qty), 1);
                                } elseif (empty($p1Sales[$pId])) {
                                    $p1Sales[$pId] = (float)$qty;
                                }
                            } elseif ($m == 2 && empty($p2Sales[$pId])) {
                                $p2Sales[$pId] = (float)$qty;
                            } elseif ($m == 3 && empty($p3Sales[$pId])) {
                                $p3Sales[$pId] = (float)$qty;
                            }
                        }
                    }
                }
            }
        }

        $allProductIds = array_unique(array_merge(
            array_keys($p1Sales),
            array_keys($p2Sales),
            array_keys($p3Sales)
        ));

        $wmaResult = [];
        foreach ($allProductIds as $pId) {
            $v1 = (float)($p1Sales[$pId] ?? 0);
            $v2 = (float)($p2Sales[$pId] ?? 0);
            $v3 = (float)($p3Sales[$pId] ?? 0);

            // Rumus Sheet 2: WMA 3 Periode dengan Bobot 3, 2, 1
            $wmaMonthly = round(((3 * $v1) + (2 * $v2) + (1 * $v3)) / 6, 2);
            $ads = round($wmaMonthly / 30, 2);

            $wmaResult[$pId] = [
                'p1' => $v1,
                'p2' => $v2,
                'p3' => $v3,
                'total_90d' => round($v1 + $v2 + $v3, 1),
                'wma_monthly' => $wmaMonthly,
                'ads' => $ads,
            ];
        }

        $this->branchWmaSalesCache[$cacheKey] = $wmaResult;
        return $wmaResult;
    }

    protected function fetchFromAI(?string $branchId = null): array
    {
        return [];
    }

    public function calculateForBranch(string $branchId, array $filters = []): array
    {
        $query = Stock::query()
            ->where('branch_id', $branchId)
            ->where('is_active', true)
            ->whereHas('product', fn($q) => $q->where('is_active', true));

        if (!empty($filters['supplier_id'])) {
            $query->where(function ($q) use ($filters) {
                $q->where(function ($sq) use ($filters) {
                    $sq->where('stocks.supplier_id', $filters['supplier_id']);
                    if (!empty($filters['supplier_division_id'])) {
                        $sq->where('stocks.supplier_division_id', $filters['supplier_division_id']);
                    }
                })->orWhere(function ($sq) use ($filters) {
                    $sq->whereNull('stocks.supplier_id')
                       ->whereHas('product', function ($pq) use ($filters) {
                           $pq->where('supplier_id', $filters['supplier_id']);
                           if (!empty($filters['supplier_division_id'])) {
                               $pq->where('supplier_division_id', $filters['supplier_division_id']);
                           }
                       });
                });
            });
        }

        if (!empty($filters['product_id'])) {
            $query->where('product_id', $filters['product_id']);
        }

        $stocks = $query->with(['product'])->get();
        $suggestions = [];

        foreach ($stocks as $stock) {
            $res = $this->calculateForStock($stock);
            if ($res['suggested_qty'] > 0 || $res['status'] !== 'OK') {
                $suggestions[] = $res;
            }
        }

        return $suggestions;
    }

    public function calculateForStock(Stock $stock): array
    {
        $cacheKey = $stock->id ?? ($stock->branch_id . '_' . $stock->product_id);
        if (isset($this->stockCalculationCache[$cacheKey])) {
            return $this->stockCalculationCache[$cacheKey];
        }

        $effectiveSupplierId = $stock->supplier_id ?: ($stock->product->supplier_id ?? null);
        $effectiveDivisionId = $stock->supplier_id ? $stock->supplier_division_id : ($stock->product->supplier_division_id ?? null);

        // Ambil kuantitas PO yang sedang berjalan (On-Order) dan estimasi isi karton
        $onOrderMap = $this->getBranchOnOrderQuantities($stock->branch_id);
        $onOrderQty = (float)($onOrderMap[$stock->product_id] ?? 0);
        $cartonSize = self::extractCartonQuantity($stock->product);

        // Smart Calculation: WMA 3 Bulan (Sesuai Sheet 2 Weight Moving Average di Forecast_PO.xlsx)
        // Stok Layak Jual (Salable Stock) = Total Fisik dikurangi Barang Karantina BS
        $physical_qty = (float)$stock->quantity_on_hand;
        $damaged_qty = (float)($stock->quantity_damaged ?? 0);
        $current_qty = max(0, $physical_qty - $damaged_qty);

        $wmaSales = $this->getBranchWmaSales($stock->branch_id);
        $prodWma = $wmaSales[$stock->product_id] ?? null;

        $ads = $prodWma ? (float)$prodWma['ads'] : 0.0;
        $sales30Days = $prodWma ? (float)$prodWma['p1'] : 0.0;
        $sales90Days = $prodWma ? (float)$prodWma['total_90d'] : 0.0;
        $wmaMonthly = $prodWma ? (float)$prodWma['wma_monthly'] : 0.0;

        if ($effectiveSupplierId) {
            $cycle = self::resolveInventoryCycle($effectiveSupplierId, $effectiveDivisionId, $stock->branch_id);
            $leadTime = (int)$cycle['lead_time'];
            $targetDays = (int)$cycle['target_days'];
        } else {
            $leadTime = (int)($stock->lead_time > 0 ? $stock->lead_time : ($stock->product->lead_time_days ?? 3));
            $targetDays = (int)($stock->desired_inventory_days > 0 ? $stock->desired_inventory_days : 14);
        }

        $safetyStock = (float)ceil($ads * max(2, $leadTime));
        $reorderPoint = (float)max(0, ceil(($ads * $leadTime) + $safetyStock));
        $targetQty = (float)round($ads * $targetDays);

        $suggested_qty = 0;
        $status = 'OK';
        $isOosWithHistory = false;

        // 1. FILTER KETAT: Jika produk TIDAK ADA PENJUALAN dalam 90 hari terakhir (WMA = 0 / 90d = 0),
        //    maka pada mode WMA saran order = 0 (Dead Stock tidak disarankan reorder).
        if ($sales90Days <= 0 && $ads <= 0) {
            $suggested_qty = 0;
            $status = 'OK';
        }
        // 2. FILTER SLOW MOVING: Jika 30 hari terakhir TIDAK ADA PENJUALAN (sales30Days = 0),
        //    produk HANYA boleh disarankan order jika riwayat 90 hari aktif signifikan (>= 10 pcs, Pasokan Macet/OOS).
        //    Jika sales 90 hari < 10 pcs (slow moving / penjualan lesu), saran order = 0.
        elseif ($sales30Days <= 0 && $sales90Days < 10) {
            $suggested_qty = 0;
            $status = 'OK';
        }
        // 3. JIKA STOK MINUS (Koreksi Selisih Kasir)
        elseif ($current_qty < 0) {
            $grossNeed = abs($current_qty) + max(1, $targetQty);
            $suggested_qty = max(0, $grossNeed - $onOrderQty);
            $status = $suggested_qty > 0 ? 'CRITICAL' : 'OK';
        }
        // 4. JIKA STOK 0 (HABIS)
        elseif ($current_qty == 0) {
            if ($sales30Days > 0 && $ads > 0) {
                // Ada penjualan aktif di 30 hari terakhir
                $grossNeed = max(1, $targetQty);
                $suggested_qty = max(0, $grossNeed - $onOrderQty);
                $status = $suggested_qty > 0 ? 'CRITICAL' : 'OK';
            } elseif ($sales90Days >= 10) {
                // Pasokan Macet (OOS): 30 hari 0 karena barang kosong, tapi 90 hari terbukti aktif
                $isOosWithHistory = true;
                $activeAds = round($sales90Days / 90, 2);
                $targetOos = (float)max(1, round($activeAds * $targetDays));
                $suggested_qty = max(0, $targetOos - $onOrderQty);
                $status = $suggested_qty > 0 ? 'CRITICAL' : 'OK';
            } else {
                $suggested_qty = 0;
                $status = 'OK';
            }
        }
        // 5. JIKA STOK MASIH ADA TETAPI DI BAWAH REORDER POINT
        elseif ($current_qty <= $reorderPoint && $ads > 0 && $sales30Days > 0) {
            $grossNeed = max(0, $targetQty - $current_qty);
            $suggested_qty = max(0, $grossNeed - $onOrderQty);
            $status = $suggested_qty > 0 ? 'REORDER' : 'OK';
        }
        // 6. STOK CUKUP
        else {
            $suggested_qty = 0;
            $status = 'OK';
        }

        // Format Saran Kemasan Dus / Karton
        $cartonSuggestedText = null;
        if ($suggested_qty > 0 && $cartonSize && $cartonSize > 1) {
            $dusCount = (int)ceil($suggested_qty / $cartonSize);
            $cartonSuggestedText = "{$dusCount} Dus (" . ($dusCount * $cartonSize) . " pcs)";
        }

        $result = [
            'product_id' => $stock->product_id,
            'supplier_id' => $effectiveSupplierId,
            'supplier_division_id' => $effectiveDivisionId,
            'sku' => $stock->product->sku ?? '-',
            'name' => $stock->product->name ?? '-',
            'current_qty' => $current_qty,
            'physical_qty' => $physical_qty,
            'salable_qty' => $current_qty,
            'damaged_qty' => $damaged_qty,
            'on_order_qty' => $onOrderQty,
            'carton_size' => $cartonSize,
            'carton_suggested_text' => $cartonSuggestedText,
            'ads' => $ads,
            'wma_monthly' => $wmaMonthly,
            'sales_30d' => $sales30Days,
            'sales_90d' => $sales90Days,
            'is_oos_with_history' => $isOosWithHistory,
            'reorder_point' => $reorderPoint,
            'target_days' => $targetDays,
            'suggested_qty' => $suggested_qty,
            'status' => $status,
        ];

        $this->stockCalculationCache[$cacheKey] = $result;
        return $result;
    }

    public function getRestockNeededStockIds(?string $branchId = null): array
    {
        $cacheKey = "restock_needed_stock_ids_" . ($branchId ?: 'all');
        return Cache::remember($cacheKey, now()->addMinutes(15), function () use ($branchId) {
            $query = Stock::query()
                ->where('is_active', true)
                ->whereHas('product', fn($q) => $q->where('is_active', true));

            if ($branchId) {
                $query->where('branch_id', $branchId);
            }

            $stocks = $query->with(['product'])->get();
            $neededStockIds = [];

            foreach ($stocks as $stock) {
                $result = $this->calculateForStock($stock);
                if ($result['suggested_qty'] > 0 || $result['status'] !== 'OK') {
                    $neededStockIds[] = $stock->id;
                }
            }

            return $neededStockIds;
        });
    }

    /**
     * Build smart insight badges (retur, slow moving, OOS, kemasan dus, PO jalan) for PO items.
     *
     * @return array<string, array<string, mixed>>
     */
    public function getPoItemInsights(\App\Models\PurchaseOrder $po): array
    {
        $po->loadMissing(['items.product']);
        $branchId = $po->branch_id;
        $productIds = $po->items->pluck('product_id')->filter()->unique()->values()->all();
        if (empty($productIds)) {
            return [];
        }

        $stocks = Stock::whereIn('product_id', $productIds)
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->get()
            ->groupBy('product_id');

        $sales30Map = $this->getBranchSales30Days($branchId);
        $sales90Map = $this->getBranchSales90Days($branchId);
        $onOrderMap = $branchId ? $this->getBranchOnOrderQuantities($branchId) : [];

        // Latest purchase return per product in last 90 days
        $returnsRaw = DB::table('purchase_return_items')
            ->join('purchase_returns', 'purchase_return_items.purchase_return_id', '=', 'purchase_returns.id')
            ->whereIn('purchase_return_items.product_id', $productIds)
            ->when($branchId, fn ($q) => $q->where('purchase_returns.branch_id', $branchId))
            ->where('purchase_returns.return_date', '>=', now()->subDays(90)->toDateString())
            ->whereIn('purchase_returns.status', ['approved', 'completed', 'APPROVED', 'COMPLETED', 'returned', 'RETURNED'])
            ->orderByDesc('purchase_returns.return_date')
            ->select('purchase_return_items.product_id', 'purchase_return_items.quantity', 'purchase_returns.return_date')
            ->get()
            ->groupBy('product_id');

        $earliestTx = $branchId
            ? DB::table('transactions')
                ->where('branch_id', $branchId)
                ->where(fn ($q) => $q->where('is_voided', 0)->orWhereNull('is_voided'))
                ->min('created_at')
            : null;
        $earliestLive = $earliestTx ? Carbon::parse($earliestTx) : null;

        $insights = [];
        foreach ($po->items as $item) {
            $pid = $item->product_id;
            $product = $item->product;
            if (!$pid || !$product) {
                continue;
            }

            $stockRows = $stocks->get($pid);
            $stockModel = $stockRows?->first();
            $currentStock = $stockRows ? (float) $stockRows->sum('quantity_on_hand') : 0.0;
            $minQty = (float) ($stockModel->min_qty ?? 0);
            $safetyStock = (float) ($stockModel->safety_stock ?? 0);

            $avgBln = ($item->sales_30d !== null && (float) $item->sales_30d > 0)
                ? (float) $item->sales_30d
                : (float) ($sales30Map[$pid] ?? 0);
            $sales90d = (float) ($sales90Map[$pid] ?? 0);

            $lastReturn = null;
            $retRow = $returnsRaw->get($pid)?->first();
            if ($retRow) {
                $retDate = Carbon::parse($retRow->return_date);
                $lastReturn = [
                    'qty' => (float) $retRow->quantity,
                    'days_ago' => (int) $retDate->diffInDays(now()),
                    'date' => $retRow->return_date,
                ];
            }

            $isEmptyDueToReturn = false;
            if ($currentStock <= 0 && $lastReturn !== null && $avgBln <= 0 && $sales90d < 10) {
                $hasNewReceipt = DB::table('goods_receipt_items')
                    ->join('goods_receipts', 'goods_receipt_items.goods_receipt_id', '=', 'goods_receipts.id')
                    ->where('goods_receipt_items.product_id', $pid)
                    ->when($branchId, fn ($q) => $q->where('goods_receipts.branch_id', $branchId))
                    ->where('goods_receipts.receipt_date', '>', $lastReturn['date'])
                    ->whereIn('goods_receipts.status', ['COMPLETED', 'completed', 'APPROVED', 'approved', 'received'])
                    ->exists();
                $isEmptyDueToReturn = !$hasNewReceipt;
            }

            $isStockCritical = ($currentStock <= 0)
                || ($minQty > 0 && $currentStock <= $minQty)
                || ($safetyStock > 0 && $currentStock <= $safetyStock);

            $isOosWithHistory = !$isEmptyDueToReturn && $avgBln <= 0 && $isStockCritical && $sales90d >= 10;

            $qtySaran = (float) ($item->quantity_suggested ?? 0);
            $isSlowMovingAlert = !$isEmptyDueToReturn
                && !$isOosWithHistory
                && ($qtySaran > 0 || ($minQty > 0 && $currentStock < $minQty))
                && $sales90d < 10
                && $avgBln <= 2;

            $lastSaleDate = null;
            $daysSinceLastSale = null;
            $sales180d = null;
            if (($isSlowMovingAlert || $isOosWithHistory) && $branchId) {
                $salesMeta = DB::table('all_sales_items')
                    ->where('branch_id', $branchId)
                    ->where('product_id', $pid)
                    ->where('quantity', '>', 0)
                    ->selectRaw('MAX(transaction_date) as last_sale_at, SUM(CASE WHEN transaction_date >= ? THEN quantity ELSE 0 END) as qty_180d', [
                        now()->subDays(180)->toDateTimeString(),
                    ])
                    ->first();

                $live180d = (float) ($salesMeta->qty_180d ?? 0);
                if (!empty($salesMeta->last_sale_at)) {
                    $lastSaleCarbon = Carbon::parse($salesMeta->last_sale_at);
                    $lastSaleDate = $lastSaleCarbon->format('d/m/Y');
                    $daysSinceLastSale = (int) $lastSaleCarbon->diffInDays(now());
                }

                $hist180d = 0.0;
                if (!$earliestLive || $earliestLive->gt(now()->subDays(180))) {
                    $sixMonthsAgo = now()->subMonths(6)->startOfMonth();
                    $hist180d = (float) DB::table('product_monthly_sales_histories')
                        ->where('branch_id', $branchId)
                        ->where('product_id', $pid)
                        ->whereRaw('(year * 100 + month) >= ?', [(int) $sixMonthsAgo->format('Ym')])
                        ->when($earliestLive, fn ($q) => $q->whereRaw('(year * 100 + month) < ?', [(int) $earliestLive->format('Ym')]))
                        ->sum('quantity_sold');
                }
                $sales180d = (int) round($live180d + $hist180d);
            }

            $cartonSize = self::extractCartonQuantity($product);
            $cartonText = null;
            $basisQty = $qtySaran > 0 ? $qtySaran : (float) $item->quantity_ordered;
            if ($basisQty > 0 && $cartonSize && $cartonSize > 1) {
                $dusCount = (int) ceil($basisQty / $cartonSize);
                $cartonText = "{$dusCount} Dus (" . ($dusCount * $cartonSize) . " pcs)";
            }

            $insights[$pid] = [
                'current_stock' => $currentStock,
                'avg_sales_per_month' => $avgBln,
                'sales_90d' => round($sales90d, 1),
                'sales_180d' => $sales180d,
                'last_sale_date' => $lastSaleDate,
                'days_since_last_sale' => $daysSinceLastSale,
                'last_return' => $lastReturn,
                'is_empty_due_to_return' => $isEmptyDueToReturn,
                'is_oos_with_history' => $isOosWithHistory,
                'is_slow_moving_alert' => $isSlowMovingAlert,
                'carton_text' => $cartonText,
                'on_order_qty' => (float) ($onOrderMap[$pid] ?? 0),
            ];
        }

        return $insights;
    }

    /**
     * Summarize PO cash-flow and slow-moving/over-order risk for Buyer & Approver views.
     *
     * @return array<string, mixed>
     */
    public function summarizePoRisk(\App\Models\PurchaseOrder $po, ?array $insights = null): array
    {
        $po->loadMissing(['items']);
        $insights ??= $this->getPoItemInsights($po);

        $totalCount = 0;
        $totalAmount = 0.0;
        $overCount = 0;
        $overExcessQty = 0.0;
        $overExcessAmount = 0.0;
        $slowCount = 0;
        $slowAmount = 0.0;
        $deadCount = 0;
        $deadAmount = 0.0;

        foreach ($po->items as $item) {
            $qty = (float) ($item->quantity_ordered ?? 0);
            if ($qty <= 0) {
                continue;
            }
            $totalCount++;
            $subtotal = (float) ($item->subtotal ?? 0);
            $totalAmount += $subtotal;

            $qtySaran = (float) ($item->quantity_suggested ?? 0);
            if ($qty > $qtySaran) {
                $overCount++;
                $excess = $qty - $qtySaran;
                $overExcessQty += $excess;
                $unitNet = $qty > 0 ? ($subtotal / $qty) : (float) ($item->unit_cost ?? 0);
                $overExcessAmount += ($excess * $unitNet);
            }

            $meta = $insights[$item->product_id] ?? [];
            $isDead = ((float) ($meta['sales_90d'] ?? 0) <= 0) && ((float) ($meta['avg_sales_per_month'] ?? 0) <= 0);
            $isSlowOrDead = !empty($meta['is_empty_due_to_return'])
                || !empty($meta['is_slow_moving_alert'])
                || $isDead;

            if ($isSlowOrDead) {
                $slowCount++;
                $slowAmount += $subtotal;
            }
            if ($isDead) {
                $deadCount++;
                $deadAmount += $subtotal;
            }
        }

        $slowPercent = $totalAmount > 0 ? round(($slowAmount / $totalAmount) * 100, 1) : 0.0;
        $healthyCount = max(0, $totalCount - $slowCount);
        $healthyAmount = max(0.0, $totalAmount - $slowAmount);
        $healthyPercent = $totalAmount > 0 ? round(($healthyAmount / $totalAmount) * 100, 1) : 0.0;

        return [
            'total_count' => $totalCount,
            'total_amount' => $totalAmount,
            'over_count' => $overCount,
            'over_excess_qty' => $overExcessQty,
            'over_excess_amount' => $overExcessAmount,
            'slow_count' => $slowCount,
            'slow_amount' => $slowAmount,
            'slow_percent' => $slowPercent,
            'dead_count' => $deadCount,
            'dead_amount' => $deadAmount,
            'healthy_count' => $healthyCount,
            'healthy_amount' => $healthyAmount,
            'healthy_percent' => $healthyPercent,
        ];
    }
}
