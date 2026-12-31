<?php

namespace App\Services;

use App\Models\BranchMigration;
use App\Models\BranchMigrationItem;
use App\Models\InventoryLog;
use App\Models\Product;
use App\Models\Stock;
use App\Models\StockBatch;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class BranchMigrationExecutionService
{
    public function __construct(
        protected BranchMigrationSupplierResolverService $supplierResolver,
        protected BranchMigrationCategoryResolverService $categoryResolver
    ) {}

    public function executeNextChunk(BranchMigration $migration, int $chunkSize = 150): array
    {
        $lock = Cache::lock("branch_migration_exec_{$migration->id}", 120);
        if (!$lock->get()) {
            return ['done' => false, 'executed' => 0, 'failed' => 0, 'errors' => [], 'locked' => true];
        }

        try {
            $items = $migration->items()
                ->where('is_executed', false)
                ->orderBy('row_index')
                ->limit($chunkSize)
                ->get();

            if ($items->isEmpty()) {
                $migration->updateCounters();
                $migration->updateQuietly(['status' => 'COMPLETED']);
                $this->clearBranchCaches($migration->branch_id);
                return ['done' => true, 'executed' => 0, 'failed' => 0, 'errors' => []];
            }

            $result = $this->executeItems($migration, $items);
            $remaining = $migration->items()->where('is_executed', false)->count();
            $isDone = $remaining === 0;

            if ($isDone) {
                $migration->updateQuietly(['status' => 'COMPLETED']);
                $this->clearBranchCaches($migration->branch_id);
            }

            return [
                'done' => $isDone,
                'executed' => $result['executed'],
                'failed' => $result['failed'],
                'remaining' => $remaining,
                'errors' => $result['errors'],
            ];
        } finally {
            $lock->release();
        }
    }

    public function executeItems(BranchMigration $migration, iterable $items): array
    {
        $executedCount = 0;
        $failedCount = 0;
        $errors = [];

        foreach ($items as $item) {
            /** @var BranchMigrationItem $item */
            if ($item->is_executed) continue;

            $effectiveAction = $item->user_action !== 'AUTO' ? $item->user_action : $item->suggested_action;
            if ($effectiveAction === 'SKIP') {
                $item->updateQuietly([
                    'is_reviewed' => true,
                    'is_executed' => true,
                    'execution_meta' => ['action_taken' => 'SKIP'],
                ]);
                $executedCount++;
                continue;
            }

            try {
                DB::transaction(function () use ($migration, $item, $effectiveAction) {
                    if (in_array($effectiveAction, ['UPDATE_STOCK', 'MERGE_AS_ALIAS'], true) && $item->matched_product_id) {
                        $execMeta = $this->handleMergeOrUpdateStock($migration, $item, $effectiveAction);
                    } else {
                        $execMeta = $this->handleCreateNewProduct($migration, $item);
                    }
                    $item->updateQuietly([
                        'matched_product_id' => $item->matched_product_id,
                        'is_reviewed' => true,
                        'is_executed' => true,
                        'execution_meta' => $execMeta,
                    ]);
                });
                $executedCount++;
            } catch (\Throwable $e) {
                $failedCount++;
                $errors[] = "Baris #{$item->row_index} ({$item->raw_name}): " . $e->getMessage();
                $item->updateQuietly([
                    'is_executed' => true,
                    'notes' => ($item->notes ? $item->notes . ' | ' : '') . '❌ Gagal: ' . $e->getMessage(),
                ]);
            }
        }

        $migration->updateCounters();
        return ['executed' => $executedCount, 'failed' => $failedCount, 'errors' => $errors];
    }

    protected function handleMergeOrUpdateStock(BranchMigration $migration, BranchMigrationItem $item, string $effectiveAction): array
    {
        $product = Product::findOrFail($item->matched_product_id);
        $reactivatedProduct = false;
        if (!$product->is_active) {
            $product->is_active = true;
            $product->save();
            $reactivatedProduct = true;
        }

        $stock = Stock::firstOrNew([
            'branch_id' => $migration->branch_id,
            'product_id' => $product->id,
        ]);

        $stockWasCreated = !$stock->exists;
        $prevStock = $stock->exists ? [
            'quantity_on_hand' => (int) $stock->quantity_on_hand,
            'cost_price' => $stock->cost_price,
            'cost_price_tax' => $stock->cost_price_tax,
            'selling_price' => $stock->selling_price,
            'harga_jual_1' => $stock->harga_jual_1,
            'margin_gol_1' => $stock->margin_gol_1,
            'is_active' => (bool) $stock->is_active,
        ] : null;

        $cost = (float) $item->raw_cost_price;
        $costTax = (float) ($item->raw_cost_price_tax ?? 0) > 0 ? (float) $item->raw_cost_price_tax : $cost;
        $sellingPrice = (float) $item->raw_selling_price;

        $qtyBefore = $stockWasCreated ? 0 : (int) ($prevStock['quantity_on_hand'] ?? 0);
        $qtyAfter = (int) round((float) $item->raw_stock_qty);

        $stock->is_active = true;
        $stock->quantity_on_hand = $qtyAfter;
        if ($sellingPrice > 0) {
            $stock->selling_price = $sellingPrice;
            $stock->harga_jual_1 = $sellingPrice;
        }
        if ($cost > 0) {
            $stock->cost_price = $cost;
            $stock->cost_price_tax = $costTax;
            if ($sellingPrice > 0 && $costTax > 0) {
                $stock->margin_gol_1 = round((($sellingPrice - $costTax) / $costTax) * 100, 2);
            }
        }
        $stock->syncCycleFromSupplier($product);
        $stock->saveQuietly();

        $inventoryLogId = $this->recordMigrationInventoryLog(
            $migration,
            $product->id,
            $qtyBefore,
            $qtyAfter,
            $stockWasCreated
        );

        $batchCost = (float) ($product->is_taxable
            ? ($costTax > 0 ? $costTax : ($cost > 0 ? $cost : ($stock->cost_price_tax ?: $stock->cost_price)))
            : ($cost > 0 ? $cost : ($costTax > 0 ? $costTax : ($stock->cost_price ?: $stock->cost_price_tax))));
        $this->recordMigrationInitialBatch(
            $migration,
            $product->id,
            $qtyAfter,
            $batchCost,
            $stockWasCreated
        );

        $addedBarcode = null;
        $cleanBarcode = trim((string) $item->raw_barcode);
        if ($cleanBarcode !== '' && $cleanBarcode !== (string) $product->barcode) {
            $alreadyOnProduct = DB::table('product_barcodes')
                ->where('product_id', $product->id)
                ->where('barcode', $cleanBarcode)
                ->exists();
            $usedElsewhere = DB::table('products')->where('id', '!=', $product->id)->where('barcode', $cleanBarcode)->exists()
                || DB::table('product_barcodes')->where('product_id', '!=', $product->id)->where('barcode', $cleanBarcode)->exists();

            if (!$usedElsewhere) {
                if (!$alreadyOnProduct) {
                    DB::table('product_barcodes')->insertOrIgnore([
                        'product_id' => $product->id,
                        'organization_id' => $migration->organization_id,
                        'barcode' => $cleanBarcode,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                    $addedBarcode = $cleanBarcode;
                }

                $meta = is_array($product->metadata) ? $product->metadata : [];
                $addCodes = isset($meta['additional_barcodes']) && is_array($meta['additional_barcodes']) ? $meta['additional_barcodes'] : [];
                if (!in_array($cleanBarcode, $addCodes, true)) {
                    $addCodes[] = $cleanBarcode;
                    $meta['additional_barcodes'] = array_values(array_unique($addCodes));
                    DB::table('products')->where('id', $product->id)->update(['metadata' => json_encode($meta), 'updated_at' => now()]);
                    $addedBarcode ??= $cleanBarcode;
                }
            }
        }

        return [
            'action_taken' => $effectiveAction,
            'created_product_id' => null,
            'reactivated_product_id' => $reactivatedProduct ? $product->id : null,
            'stock_id' => $stock->id,
            'stock_was_created' => $stockWasCreated,
            'prev_stock' => $prevStock,
            'added_barcode' => $addedBarcode,
            'inventory_log_id' => $inventoryLogId,
        ];
    }

    protected function handleCreateNewProduct(BranchMigration $migration, BranchMigrationItem $item): array
    {
        $config = is_array($migration->mapping_config) ? $migration->mapping_config : [];
        $supRes = $this->supplierResolver->resolve($item->raw_supplier, $config['supplier_overrides'] ?? []);
        $catRes = $this->categoryResolver->resolve(
            $item->raw_category,
            $item->raw_sub_category ?? null,
            $config['category_overrides'] ?? [],
            $config['subcategory_overrides'] ?? []
        );

        $supplierId = $item->mapped_supplier_id ?: $supRes['supplier_id'];
        if ($supplierId) {
            $this->supplierResolver->enforceConsignmentFlagsIfPrefixMatches($supplierId);
        }
        $divisionId = $item->mapped_supplier_division_id ?: $supRes['division_id'];
        if ($supplierId && !$divisionId && !empty($supRes['parsed_division'])) {
            $divisionId = $this->supplierResolver->findOrCreateDivision($supplierId, $supRes['parsed_division'], $migration->branch_id);
        }

        $categoryId = $item->mapped_category_id ?: $catRes['category_id'];
        $subCategory = $item->mapped_sub_category ?: $catRes['sub_category'];

        $cost = (float) $item->raw_cost_price;
        $costTax = (float) ($item->raw_cost_price_tax ?? 0) > 0 ? (float) $item->raw_cost_price_tax : $cost;
        $sellingPrice = (float) $item->raw_selling_price;
        $isTaxable = (bool) ($item->is_taxable ?? ($cost > 0 && $costTax > 0 && abs($costTax - $cost) >= 0.01));
        $margin1 = ($costTax > 0 && $sellingPrice > 0) ? round((($sellingPrice - $costTax) / $costTax) * 100, 2) : 0;

        $cleanBarcode = trim((string) $item->raw_barcode);
        $finalBarcode = null;
        if ($cleanBarcode !== '') {
            $exists = DB::table('products')->where('barcode', $cleanBarcode)->exists()
                || DB::table('product_barcodes')->where('barcode', $cleanBarcode)->exists();
            if (!$exists) $finalBarcode = $cleanBarcode;
        }

        $name = preg_replace('/^TSL\.?\s+/i', 'TSM. ', trim($item->raw_name));

        $product = new Product();
        $product->organization_id = $migration->organization_id;
        $product->name = $name;
        $product->barcode = $finalBarcode;
        $product->sku = 'SKU-' . date('dmy') . strtoupper(Str::random(5));
        $product->product_type = 'physical';
        $product->unit_of_measure = $item->raw_uom ?: 'PCS';
        $product->supplier_id = $supplierId;
        $product->supplier_division_id = $divisionId;
        $product->category_id = $categoryId;
        $product->sub_category = $subCategory;
        $product->cost_price = $cost;
        $product->cost_price_tax = $costTax;
        $product->selling_price = $sellingPrice;
        $product->harga_jual_1 = $sellingPrice;
        $product->margin_gol_1 = $margin1;
        $product->qty_min_gol_1 = 1;
        $product->is_taxable = $isTaxable;
        $product->is_active = true;
        $product->save();

        $qtyAfter = (int) round((float) $item->raw_stock_qty);

        $stock = new Stock();
        $stock->branch_id = $migration->branch_id;
        $stock->product_id = $product->id;
        $stock->quantity_on_hand = $qtyAfter;
        $stock->cost_price = $cost;
        $stock->cost_price_tax = $costTax;
        $stock->selling_price = $sellingPrice;
        $stock->harga_jual_1 = $sellingPrice;
        $stock->margin_gol_1 = $margin1;
        $stock->qty_min_gol_1 = 1;
        $stock->syncCycleFromSupplier($product);
        $stock->saveQuietly();

        $inventoryLogId = $this->recordMigrationInventoryLog(
            $migration,
            $product->id,
            0,
            $qtyAfter,
            true
        );

        $batchCost = $isTaxable
            ? ($costTax > 0 ? $costTax : $cost)
            : ($cost > 0 ? $cost : $costTax);
        $this->recordMigrationInitialBatch(
            $migration,
            $product->id,
            $qtyAfter,
            $batchCost,
            true
        );

        $item->matched_product_id = $product->id;

        return [
            'action_taken' => 'CREATE_NEW',
            'created_product_id' => $product->id,
            'stock_id' => $stock->id,
            'stock_was_created' => true,
            'prev_stock' => null,
            'added_barcode' => null,
            'inventory_log_id' => $inventoryLogId,
        ];
    }

    protected function recordMigrationInventoryLog(
        BranchMigration $migration,
        string $productId,
        int $qtyBefore,
        int $qtyAfter,
        bool $stockWasCreated
    ): ?string {
        $change = $qtyAfter - $qtyBefore;
        if ($stockWasCreated && $qtyAfter === 0) {
            return null;
        }
        if (!$stockWasCreated && $change === 0) {
            return null;
        }

        $docCode = 'MIG-' . strtoupper(substr(str_replace('-', '', (string) $migration->id), 0, 8));
        $log = InventoryLog::create([
            'branch_id' => $migration->branch_id,
            'product_id' => $productId,
            'log_type' => $stockWasCreated ? 'INITIAL_STOCK' : 'ADJUSTMENT',
            'quantity_before' => $qtyBefore,
            'quantity_change' => $change,
            'quantity_after' => $qtyAfter,
            'reason_code' => 'BRANCH_MIGRATION',
            'reference_doc_type' => 'BRANCH_MIGRATION',
            'reference_doc_id' => $docCode,
            'recorded_by' => Auth::id() ?? $migration->created_by ?? '00000000-0000-0000-0000-000000000000',
            'notes' => 'Migrasi Cabang (' . ($migration->name ?: $docCode) . ')',
        ]);

        return $log->id;
    }

    protected function recordMigrationInitialBatch(
        BranchMigration $migration,
        string $productId,
        int $qtyAfter,
        float $batchCost,
        bool $stockWasCreated
    ): void {
        if ($qtyAfter <= 0) {
            return;
        }

        $existingRemaining = $stockWasCreated
            ? 0.0
            : (float) StockBatch::where('branch_id', $migration->branch_id)
                ->where('product_id', $productId)
                ->where('remaining_quantity', '>', 0)
                ->sum('remaining_quantity');

        $batchQty = $qtyAfter - $existingRemaining;
        if ($batchQty <= 0) {
            return;
        }

        $docCode = 'MIG-' . strtoupper(substr(str_replace('-', '', (string) $migration->id), 0, 8));
        StockBatch::create([
            'product_id' => $productId,
            'branch_id' => $migration->branch_id,
            'reference_doc_type' => 'BRANCH_MIGRATION',
            'reference_doc_id' => $docCode,
            'initial_quantity' => $batchQty,
            'remaining_quantity' => $batchQty,
            'cost_price' => max(0, $batchCost),
            'entry_date' => now(),
        ]);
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
