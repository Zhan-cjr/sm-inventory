<?php

namespace App\Services;

use App\Models\BranchMigration;
use App\Models\Product;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

class BranchMigrationRollbackService
{
    /**
     * Safely rollback a COMPLETED BranchMigration session back to READY_FOR_REVIEW.
     *
     * @return array{deleted_products: int, deleted_stocks: int, restored_stocks: int, removed_barcodes: int}
     */
    public function rollback(BranchMigration $migration): array
    {
        if ($migration->status !== 'COMPLETED') {
            throw new RuntimeException('Hanya sesi migrasi berstatus COMPLETED yang dapat di-rollback.');
        }

        // Collect audit trail snapshots in chronological execution order (row_index ASC)
        $createdProductIds = [];
        $createdStockIds = [];
        $stocksToRestore = []; // keyed by stock_id -> earliest pre-migration snapshot
        $addedBarcodesByProduct = []; // product_id => [barcode, ...]

        DB::table('branch_migration_items')
            ->select(['id', 'row_index', 'matched_product_id', 'execution_meta'])
            ->where('branch_migration_id', $migration->id)
            ->where('is_executed', true)
            ->whereNotNull('execution_meta')
            ->orderBy('row_index', 'asc')
            ->chunk(1000, function ($rows) use (
                &$createdProductIds,
                &$createdStockIds,
                &$stocksToRestore,
                &$addedBarcodesByProduct
            ) {
                foreach ($rows as $row) {
                    $meta = is_string($row->execution_meta)
                        ? json_decode($row->execution_meta, true)
                        : (array) $row->execution_meta;

                    if (!is_array($meta)) {
                        continue;
                    }

                    if (!empty($meta['created_product_id'])) {
                        $createdProductIds[$meta['created_product_id']] = true;
                    }

                    $stockId = $meta['stock_id'] ?? null;
                    if ($stockId) {
                        if (!empty($meta['stock_was_created'])) {
                            $createdStockIds[$stockId] = true;
                            unset($stocksToRestore[$stockId]);
                        } elseif (!isset($createdStockIds[$stockId]) && !isset($stocksToRestore[$stockId]) && !empty($meta['prev_stock'])) {
                            $stocksToRestore[$stockId] = $meta['prev_stock'];
                        }
                    }

                    if (!empty($meta['added_barcode']) && !empty($row->matched_product_id)) {
                        $addedBarcodesByProduct[$row->matched_product_id][] = (string) $meta['added_barcode'];
                    }
                }
            });

        $createdProductList = array_keys($createdProductIds);
        $createdStockList = array_keys($createdStockIds);

        // Safety Guard 1: Check if target branch already has live POS / GR / Stock Adjustment activity after migration started
        $this->assertNoLiveBranchTransactions($migration);

        // Safety Guard 2: Check if any newly created master product already has transactions across ANY branch
        if (!empty($createdProductList)) {
            $this->assertProductsHaveNoHistory($createdProductList);
        }

        $stats = [
            'deleted_products' => 0,
            'deleted_stocks' => 0,
            'restored_stocks' => 0,
            'removed_barcodes' => 0,
        ];

        DB::transaction(function () use (
            $migration,
            $createdProductList,
            $createdStockList,
            $stocksToRestore,
            $addedBarcodesByProduct,
            &$stats
        ) {
            // 0. Remove Kartu Stok (inventory_logs) entries created by this migration session
            $docCode = 'MIG-' . strtoupper(substr(str_replace('-', '', (string) $migration->id), 0, 8));
            DB::table('inventory_logs')
                ->where('branch_id', $migration->branch_id)
                ->where('reference_doc_type', 'BRANCH_MIGRATION')
                ->where('reference_doc_id', $docCode)
                ->delete();

            // 1. Delete newly created branch stocks in fast chunks
            if (!empty($createdStockList)) {
                foreach (array_chunk($createdStockList, 500) as $chunk) {
                    $stats['deleted_stocks'] += DB::table('stocks')->whereIn('id', $chunk)->delete();
                }
            }

            // 2. Restore pre-existing branch stocks to their exact pre-migration state
            foreach ($stocksToRestore as $stockId => $prev) {
                $updateData = [
                    'quantity_on_hand' => (int) ($prev['quantity_on_hand'] ?? 0),
                    'cost_price' => $prev['cost_price'] ?? 0,
                    'cost_price_tax' => $prev['cost_price_tax'] ?? 0,
                    'selling_price' => $prev['selling_price'] ?? 0,
                    'harga_jual_1' => $prev['harga_jual_1'] ?? 0,
                    'margin_gol_1' => $prev['margin_gol_1'] ?? 0,
                    'updated_at' => now(),
                ];
                if (array_key_exists('is_active', $prev)) {
                    $updateData['is_active'] = (bool) $prev['is_active'];
                }
                $updated = DB::table('stocks')
                    ->where('id', $stockId)
                    ->update($updateData);
                $stats['restored_stocks'] += $updated;
            }

            // 3. Remove multi-barcode aliases added during this session
            foreach ($addedBarcodesByProduct as $productId => $barcodes) {
                if (in_array($productId, $createdProductList, true)) {
                    continue; // Whole product will be deleted in step 4
                }

                $uniqueBarcodes = array_values(array_unique($barcodes));
                $stats['removed_barcodes'] += DB::table('product_barcodes')
                    ->where('product_id', $productId)
                    ->whereIn('barcode', $uniqueBarcodes)
                    ->delete();

                $prodRow = DB::table('products')->select(['id', 'metadata'])->where('id', $productId)->first();
                if ($prodRow && $prodRow->metadata) {
                    $meta = json_decode($prodRow->metadata, true);
                    if (is_array($meta) && !empty($meta['additional_barcodes']) && is_array($meta['additional_barcodes'])) {
                        $filtered = array_values(array_diff($meta['additional_barcodes'], $uniqueBarcodes));
                        $meta['additional_barcodes'] = $filtered;
                        DB::table('products')
                            ->where('id', $productId)
                            ->update([
                                'metadata' => json_encode($meta),
                                'updated_at' => now(),
                            ]);
                    }
                }
            }

            // 4. Delete newly created master products cleanly (including Scout index removal via Eloquent)
            if (!empty($createdProductList)) {
                foreach (array_chunk($createdProductList, 500) as $chunk) {
                    // Detach staging references first
                    DB::table('branch_migration_items')
                        ->where('branch_migration_id', $migration->id)
                        ->whereIn('matched_product_id', $chunk)
                        ->update(['matched_product_id' => null]);

                    if (Schema::hasTable('product_barcodes')) {
                        DB::table('product_barcodes')->whereIn('product_id', $chunk)->delete();
                    }
                    if (Schema::hasTable('product_monthly_sales_histories')) {
                        DB::table('product_monthly_sales_histories')
                            ->whereIn('product_id', $chunk)
                            ->where('source', 'MIGRATION')
                            ->delete();
                    }
                    DB::table('stocks')->whereIn('product_id', $chunk)->delete();

                    $products = Product::whereIn('id', $chunk)->get();
                    foreach ($products as $product) {
                        $product->delete();
                        $stats['deleted_products']++;
                    }
                }
            }

            // 5. Reset staging items execution flags & reopen session to READY_FOR_REVIEW
            DB::table('branch_migration_items')
                ->where('branch_migration_id', $migration->id)
                ->update([
                    'is_executed' => false,
                    'execution_meta' => null,
                    'updated_at' => now(),
                ]);

            $migration->updateQuietly([
                'status' => 'READY_FOR_REVIEW',
                'processed_count' => 0,
            ]);
            $migration->updateCounters();
        });

        $this->clearBranchCaches($migration->branch_id);

        return $stats;
    }

    protected function assertNoLiveBranchTransactions(BranchMigration $migration): void
    {
        if (!$migration->branch_id) {
            return;
        }

        $checks = [
            'transactions' => 'Transaksi Kasir (POS)',
            'goods_receipts' => 'Penerimaan Barang (GR)',
            'stock_adjustments' => 'Koreksi Stok',
        ];

        $found = [];
        foreach ($checks as $table => $label) {
            if (Schema::hasTable($table) && Schema::hasColumn($table, 'branch_id')) {
                $cnt = DB::table($table)
                    ->where('branch_id', $migration->branch_id)
                    ->where('created_at', '>=', $migration->created_at)
                    ->count();
                if ($cnt > 0) {
                    $found[] = "{$cnt} {$label}";
                }
            }
        }

        if (!empty($found)) {
            throw new RuntimeException(
                'Rollback ditolak demi keamanan saldo stok! Cabang ini sudah memiliki aktivitas operasional aktif setelah migrasi: '
                . implode(', ', $found)
                . '. Gunakan menu Koreksi Stok / Master Produk secara manual.'
            );
        }
    }

    protected function assertProductsHaveNoHistory(array $productIds): void
    {
        $historyTables = [
            'transaction_items' => 'Transaksi Penjualan',
            'purchase_order_items' => 'Purchase Order (PO)',
            'goods_receipt_items' => 'Penerimaan Barang (GR)',
            'stock_adjustment_items' => 'Koreksi Stok',
        ];

        foreach ($historyTables as $table => $label) {
            if (!Schema::hasTable($table)) {
                continue;
            }
            $usedCount = DB::table($table)
                ->whereIn('product_id', $productIds)
                ->distinct('product_id')
                ->count('product_id');

            if ($usedCount > 0) {
                throw new RuntimeException(
                    "Rollback ditolak! Terdapat {$usedCount} produk baru hasil migrasi ini yang sudah tercatat di {$label}."
                );
            }
        }
    }

    protected function clearBranchCaches(?string $branchId): void
    {
        Cache::forget('ecommerce_products_all');
        if ($branchId) {
            Cache::forget('ecommerce_products_' . $branchId);
            Cache::forget('pos_products_json_gz_branch_' . $branchId);
        }
    }
}
