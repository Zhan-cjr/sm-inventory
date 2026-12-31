<?php

namespace App\Services;

use App\Models\BranchMigration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class BranchMigrationImportParserService
{
    public function __construct(
        protected BranchMigrationSpreadsheetReader $reader,
        protected BranchMigrationMatcherService $matcher,
        protected BranchMigrationSalesFilterService $salesFilter
    ) {}

    public function initializeAnalysis(BranchMigration $migration, ?array $customMapping = null): void
    {
        $filePath = $this->reader->resolveFilePath($migration->file_path);
        if (!$filePath || !file_exists($filePath)) {
            $migration->updateQuietly([
                'status' => 'FAILED',
                'error_message' => 'Berkas file Excel/CSV tidak ditemukan di penyimpanan server.',
            ]);
            return;
        }

        $preview = $this->reader->readPreviewRows($filePath, 12);
        if (empty($preview) || count($preview) < 2) {
            $migration->updateQuietly([
                'status' => 'FAILED',
                'error_message' => 'Berkas Excel kosong atau tidak memiliki baris data.',
            ]);
            return;
        }

        $detected = $this->reader->detectHeaderAndColumns($preview);
        $existingConfig = is_array($migration->mapping_config) ? $migration->mapping_config : [];
        $mapping = array_merge($detected['mapping'], $existingConfig, $customMapping ?? []);

        $allRows = $this->reader->readAllRows($filePath);
        $headerRowIdx = max(0, ((int) ($mapping['header_row'] ?? 1)) - 1);
        $totalDataRows = max(0, count($allRows) - ($headerRowIdx + 1));

        $salesIdx = $this->salesFilter->buildAndCacheSalesIndex($migration, $mapping['sales_files'] ?? null, $mapping);
        $migration->items()->delete();

        $mapping['cursor_offset'] = 0;
        $mapping['header_labels'] = $detected['header_labels'];
        $mapping['skip_zero_stock_no_sales'] = (bool) ($mapping['skip_zero_stock_no_sales'] ?? true);
        $mapping['sales_files_loaded'] = $salesIdx['files_loaded'] ?? 0;
        $mapping['sales_sheets_loaded'] = $salesIdx['sheets_loaded'] ?? 0;

        $migration->updateQuietly([
            'status' => 'ANALYZING',
            'total_rows' => $totalDataRows,
            'processed_count' => 0,
            'matched_exact_count' => 0,
            'matched_similarity_count' => 0,
            'collision_count' => 0,
            'new_product_count' => 0,
            'error_message' => null,
            'mapping_config' => $mapping,
        ]);
    }

    public function processNextChunk(BranchMigration $migration, int $chunkSize = 1500): array
    {
        $filePath = $this->reader->resolveFilePath($migration->file_path);
        if (!$filePath || !file_exists($filePath)) {
            $migration->updateQuietly(['status' => 'FAILED', 'error_message' => 'Berkas file tidak ditemukan.']);
            return ['done' => true, 'processed' => 0];
        }

        $allRows = $this->reader->readAllRows($filePath);
        $config = is_array($migration->mapping_config) ? $migration->mapping_config : [];
        if (empty($config) || !isset($config['name'])) {
            $detected = $this->reader->detectHeaderAndColumns(array_slice($allRows, 0, 12));
            $config = array_merge($detected['mapping'], $config);
        }

        $headerRowIdx = max(0, ((int) ($config['header_row'] ?? 1)) - 1);
        $dataStartIdx = $headerRowIdx + 1;
        $totalFileRows = count($allRows);
        $totalDataRows = max(0, $totalFileRows - $dataStartIdx);

        $cursorOffset = (int) ($config['cursor_offset'] ?? 0);
        $startIdx = $dataStartIdx + $cursorOffset;

        if ($startIdx >= $totalFileRows) {
            $migration->updateQuietly(['status' => 'READY_FOR_REVIEW']);
            $migration->updateCounters();
            return ['done' => true, 'processed' => $migration->processed_count];
        }

        $this->matcher->ensureCatalogIndexed();
        $salesIndex = $this->salesFilter->loadCachedSalesIndex($migration);
        $enforceZeroStockFilter = (bool) ($config['skip_zero_stock_no_sales'] ?? true);

        $hasRawSubCol = Schema::hasColumn('branch_migration_items', 'raw_sub_category');
        $hasDivCol = Schema::hasColumn('branch_migration_items', 'mapped_supplier_division_id');
        $hasMappedSubCol = Schema::hasColumn('branch_migration_items', 'mapped_sub_category');
        $hasCostTaxCol = Schema::hasColumn('branch_migration_items', 'raw_cost_price_tax');
        $hasIsTaxableCol = Schema::hasColumn('branch_migration_items', 'is_taxable');

        $endIdx = min($totalFileRows, $startIdx + $chunkSize);
        $now = now();
        $insertBatch = [];

        $colName = $this->toNullableInt($config['name'] ?? null);
        $colBarcode = $this->toNullableInt($config['barcode'] ?? null);
        $colSku = $this->toNullableInt($config['sku'] ?? null);
        $colCost = $this->toNullableInt($config['cost'] ?? null);
        $colCostTax = $this->toNullableInt($config['cost_tax'] ?? null);
        $colPrice = $this->toNullableInt($config['price'] ?? null);
        $colStock = $this->toNullableInt($config['stock'] ?? null);
        $colUom = $this->toNullableInt($config['uom'] ?? null);
        $colSupplier = $this->toNullableInt($config['supplier'] ?? null);
        $colCategory = $this->toNullableInt($config['category'] ?? null);
        $colSubCategory = $this->toNullableInt($config['sub_category'] ?? null);

        for ($i = $startIdx; $i < $endIdx; $i++) {
            $row = $allRows[$i] ?? [];
            $rawName = $colName !== null ? trim((string) ($row[$colName] ?? '')) : '';
            $rawBarcode = $colBarcode !== null ? trim((string) ($row[$colBarcode] ?? '')) : '';
            $rawSku = $colSku !== null ? trim((string) ($row[$colSku] ?? '')) : '';

            if ($rawName === '' || preg_match('/^(TOTAL|GRAND\s*TOTAL|SUBTOTAL)$/i', $rawName)) {
                continue;
            }
            $effectiveBarcode = $rawBarcode !== '' ? $rawBarcode : $rawSku;

            $rawCost = $colCost !== null ? $this->cleanNumber($row[$colCost] ?? 0) : 0.0;
            $rawCostTax = $colCostTax !== null ? $this->cleanNumber($row[$colCostTax] ?? 0) : 0.0;
            if ($rawCostTax <= 0 && $rawCost > 0) {
                $rawCostTax = $rawCost;
            } elseif ($rawCost <= 0 && $rawCostTax > 0) {
                $rawCost = $rawCostTax;
            }
            $isTaxable = ($rawCost > 0 && $rawCostTax > 0 && abs($rawCostTax - $rawCost) >= 0.01);

            $rawPrice = $colPrice !== null ? $this->cleanNumber($row[$colPrice] ?? 0) : 0.0;
            $rawStock = $colStock !== null ? $this->cleanNumber($row[$colStock] ?? 0) : 0.0;
            $rawUom = $colUom !== null ? (trim((string) ($row[$colUom] ?? '')) ?: 'PCS') : 'PCS';
            $rawSupplier = $colSupplier !== null ? trim((string) ($row[$colSupplier] ?? '')) : null;
            $rawCategory = $colCategory !== null ? trim((string) ($row[$colCategory] ?? '')) : null;
            $rawSubCat = $colSubCategory !== null ? trim((string) ($row[$colSubCategory] ?? '')) : null;

            $match = $this->matcher->matchRow($effectiveBarcode, $rawName, $rawCost, $rawPrice, $rawSupplier, $rawCategory, $rawSubCat, $config, $rawSku);

            $salesEval = $this->salesFilter->evaluateItem(
                $rawStock, $rawCategory, $rawSku, $effectiveBarcode,
                $match['matched_product_id'], $match['suggested_action'], $match['notes'] ?? null,
                $salesIndex, $enforceZeroStockFilter
            );

            $itemRow = [
                'id' => (string) Str::uuid(),
                'branch_migration_id' => $migration->id,
                'row_index' => $i + 1,
                'raw_barcode' => $effectiveBarcode !== '' ? mb_substr($effectiveBarcode, 0, 100) : null,
                'raw_name' => mb_substr($rawName, 0, 255),
                'raw_cost_price' => $rawCost,
                'raw_selling_price' => $rawPrice,
                'raw_stock_qty' => $rawStock,
                'raw_uom' => mb_substr($rawUom, 0, 50),
                'raw_supplier' => $rawSupplier ? mb_substr($rawSupplier, 0, 255) : null,
                'raw_category' => $rawCategory ? mb_substr($rawCategory, 0, 255) : null,
                'mapped_supplier_id' => $match['mapped_supplier_id'],
                'mapped_category_id' => $match['mapped_category_id'],
                'matched_product_id' => $match['matched_product_id'],
                'match_type' => $match['match_type'],
                'match_score' => $match['match_score'],
                'suggested_action' => $salesEval['suggested_action'],
                'user_action' => 'AUTO',
                'is_reviewed' => false,
                'is_executed' => false,
                'notes' => $salesEval['notes'],
                'created_at' => $now,
                'updated_at' => $now,
            ];

            if ($hasRawSubCol) $itemRow['raw_sub_category'] = $rawSubCat ? mb_substr($rawSubCat, 0, 255) : null;
            if ($hasDivCol) $itemRow['mapped_supplier_division_id'] = $match['mapped_supplier_division_id'] ?? null;
            if ($hasMappedSubCol) $itemRow['mapped_sub_category'] = $match['mapped_sub_category'] ?? null;
            if ($hasCostTaxCol) $itemRow['raw_cost_price_tax'] = $rawCostTax;
            if ($hasIsTaxableCol) $itemRow['is_taxable'] = $isTaxable;

            $insertBatch[] = $itemRow;
        }

        if (!empty($insertBatch)) {
            foreach (array_chunk($insertBatch, 500) as $chunk) {
                DB::table('branch_migration_items')->insert($chunk);
            }
        }

        $newOffset = $endIdx - $dataStartIdx;
        $isDone = $endIdx >= $totalFileRows;
        $config['cursor_offset'] = $newOffset;

        $migration->updateCounters();
        $migration->updateQuietly([
            'status' => $isDone ? 'READY_FOR_REVIEW' : 'ANALYZING',
            'total_rows' => $isDone ? $migration->total_rows : max($totalDataRows, $migration->total_rows),
            'processed_count' => $isDone ? $migration->total_rows : min($newOffset, $totalDataRows),
            'mapping_config' => $config,
        ]);

        return ['done' => $isDone, 'processed' => $newOffset, 'total' => $totalDataRows];
    }

    /**
     * Re-evaluate matching (national brand dictionary + supplier resolver) on unreviewed items ONLY,
     * preserving all manual user review decisions (is_reviewed = true).
     */
    public function refreshUnreviewedMatches(BranchMigration $migration): array
    {
        $this->matcher->ensureCatalogIndexed();
        $salesIndex = $this->salesFilter->loadCachedSalesIndex($migration);
        $config = is_array($migration->mapping_config) ? $migration->mapping_config : [];
        $enforceZeroStockFilter = (bool) ($config['skip_zero_stock_no_sales'] ?? true);

        $hasRawSubCol = Schema::hasColumn('branch_migration_items', 'raw_sub_category');
        $hasDivCol = Schema::hasColumn('branch_migration_items', 'mapped_supplier_division_id');
        $hasMappedSubCol = Schema::hasColumn('branch_migration_items', 'mapped_sub_category');

        $upgradedToMatch = 0;
        $supplierResolved = 0;

        $items = DB::table('branch_migration_items')
            ->where('branch_migration_id', $migration->id)
            ->where('is_reviewed', false)
            ->where('is_executed', false)
            ->orderBy('row_index')
            ->get();

        foreach ($items as $item) {
            $rawSubCat = $hasRawSubCol ? ($item->raw_sub_category ?? null) : null;
            $match = $this->matcher->matchRow(
                $item->raw_barcode,
                (string) $item->raw_name,
                (float) $item->raw_cost_price,
                (float) $item->raw_selling_price,
                $item->raw_supplier,
                $item->raw_category,
                $rawSubCat,
                $config,
                $item->raw_sku ?? null
            );

            $salesEval = $this->salesFilter->evaluateItem(
                (float) $item->raw_stock_qty,
                $item->raw_category,
                $item->raw_barcode,
                $item->raw_barcode,
                $match['matched_product_id'],
                $match['suggested_action'],
                $match['notes'] ?? null,
                $salesIndex,
                $enforceZeroStockFilter
            );

            if ($item->match_type === 'NEW_PRODUCT' && $match['match_type'] !== 'NEW_PRODUCT') {
                $upgradedToMatch++;
            }
            if (empty($item->mapped_supplier_id) && !empty($match['mapped_supplier_id'])) {
                $supplierResolved++;
            }

            $payload = [
                'mapped_supplier_id' => $match['mapped_supplier_id'],
                'mapped_category_id' => $match['mapped_category_id'],
                'matched_product_id' => $match['matched_product_id'],
                'match_type' => $match['match_type'],
                'match_score' => $match['match_score'],
                'suggested_action' => $salesEval['suggested_action'],
                'notes' => $salesEval['notes'],
                'updated_at' => now(),
            ];
            if ($hasDivCol) {
                $payload['mapped_supplier_division_id'] = $match['mapped_supplier_division_id'] ?? null;
            }
            if ($hasMappedSubCol) {
                $payload['mapped_sub_category'] = $match['mapped_sub_category'] ?? null;
            }

            if (
                $item->mapped_supplier_id === $payload['mapped_supplier_id']
                && $item->mapped_category_id === $payload['mapped_category_id']
                && $item->matched_product_id === $payload['matched_product_id']
                && $item->match_type === $payload['match_type']
                && (float) $item->match_score === (float) $payload['match_score']
                && $item->suggested_action === $payload['suggested_action']
                && (string) $item->notes === (string) $payload['notes']
            ) {
                continue;
            }

            DB::table('branch_migration_items')->where('id', $item->id)->update($payload);
        }

        $migration->updateCounters();

        return [
            'upgraded_to_match' => $upgradedToMatch,
            'supplier_resolved' => $supplierResolved,
        ];
    }

    protected function toNullableInt(mixed $val): ?int
    {
        if ($val === null || $val === '' || $val === 'none') return null;
        return is_numeric($val) ? (int) $val : null;
    }

    public function cleanNumber(mixed $val): float
    {
        if (is_null($val) || $val === '') return 0.0;
        if (is_numeric($val)) return (float) $val;
        $str = trim((string) $val);
        $str = preg_replace('/(?<=\d)\.(?=\d{3}(?:[,\.]|$))/', '', $str);
        $str = str_replace(',', '.', $str);
        $str = preg_replace('/[^0-9\.\-]/', '', $str);
        return is_numeric($str) ? (float) $str : 0.0;
    }
}
