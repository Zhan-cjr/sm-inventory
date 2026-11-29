<?php

namespace App\Services;

use App\Models\BranchMigration;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\IOFactory;

class BranchMigrationSalesFilterService
{
    public function __construct(
        protected BranchMigrationSpreadsheetReader $reader
    ) {}

    /**
     * Build and cache 6M and 12M sales lookup maps from uploaded Sales Excel(s) (multi-file & multi-sheet) + DB history.
     */
    public function buildAndCacheSalesIndex(BranchMigration $migration, mixed $salesFilesState = null, array $salesMapping = []): array
    {
        $index = [
            'bc_6m' => [],
            'bc_12m' => [],
            'kd_6m' => [],
            'kd_12m' => [],
            'prod_6m' => [],
            'prod_12m' => [],
            'files_loaded' => 0,
            'sheets_loaded' => 0,
        ];

        // 1. Load from DB product_monthly_sales_histories if available for this branch
        if ($migration->branch_id && DB::getSchemaBuilder()->hasTable('product_monthly_sales_histories')) {
            $cutoff6m = Carbon::now()->subMonths(6);
            $cutoff12m = Carbon::now()->subMonths(12);

            $rows = DB::table('product_monthly_sales_histories')
                ->where('branch_id', $migration->branch_id)
                ->where('quantity_sold', '>', 0)
                ->select(['product_id', 'year', 'month', 'quantity_sold'])
                ->get();

            foreach ($rows as $r) {
                $ym = Carbon::createFromDate((int) $r->year, max(1, min(12, (int) $r->month)), 1);
                $qty = (float) $r->quantity_sold;
                if ($ym->greaterThanOrEqualTo($cutoff12m)) {
                    $index['prod_12m'][$r->product_id] = ($index['prod_12m'][$r->product_id] ?? 0.0) + $qty;
                }
                if ($ym->greaterThanOrEqualTo($cutoff6m)) {
                    $index['prod_6m'][$r->product_id] = ($index['prod_6m'][$r->product_id] ?? 0.0) + $qty;
                }
            }
        }

        $config = is_array($migration->mapping_config) ? $migration->mapping_config : [];
        $effectiveSalesMap = [
            'header_row' => $salesMapping['sales_header_row'] ?? $config['sales_header_row'] ?? null,
            'sku' => $salesMapping['sales_col_sku'] ?? $config['sales_col_sku'] ?? null,
            'barcode' => $salesMapping['sales_col_barcode'] ?? $config['sales_col_barcode'] ?? null,
            'qty' => $salesMapping['sales_col_qty'] ?? $config['sales_col_qty'] ?? null,
        ];

        // 2. Extract sheets across ALL uploaded Sales Excel/CSV files first so 6M vs 12M works across multi-file uploads
        $files = $this->reader->resolveAllFiles($salesFilesState ?? ($config['sales_files'] ?? null));
        $extractedSheets = []; // each: ['rows' => array, 'period_ym' => ?int]

        foreach ($files as $fileInfo) {
            $fileSheets = $this->extractSheetsFromFile($fileInfo['path'], $fileInfo['name']);
            if (!empty($fileSheets)) {
                $index['files_loaded']++;
                foreach ($fileSheets as $sh) {
                    $extractedSheets[] = $sh;
                }
            }
        }

        if (!empty($extractedSheets)) {
            $this->accumulateExtractedSheets($extractedSheets, $index, $effectiveSalesMap);
        }

        $cachePath = $this->getCacheFilePath($migration->id);
        Storage::disk('local')->put($cachePath, json_encode($index));

        return $index;
    }

    public function loadCachedSalesIndex(BranchMigration $migration): array
    {
        $cachePath = $this->getCacheFilePath($migration->id);
        if (Storage::disk('local')->exists($cachePath)) {
            $decoded = json_decode(Storage::disk('local')->get($cachePath), true);
            if (is_array($decoded)) {
                return $decoded;
            }
        }
        return $this->buildAndCacheSalesIndex($migration);
    }

    protected function getCacheFilePath(string $migrationId): string
    {
        return "branch-migrations/sales-index-{$migrationId}.json";
    }

    /**
     * Extract all sheets from a single Excel/CSV file along with detected YYYYMM period (from sheet name or filename).
     *
     * @return array<int, array{rows: array, period_ym: ?int}>
     */
    protected function extractSheetsFromFile(string $filePath, string $displayFileName): array
    {
        $ext = strtolower(pathinfo($filePath, PATHINFO_EXTENSION));
        $filePeriod = $this->detectYearMonth($displayFileName);

        if ($ext === 'xlsx' && class_exists(\ZipArchive::class)) {
            $fastSheets = $this->extractXlsxSheets($filePath, $filePeriod);
            if ($fastSheets !== null) {
                return $fastSheets;
            }
        }

        $sheets = [];
        try {
            $reader = IOFactory::createReaderForFile($filePath);
            $reader->setReadDataOnly(true);
            $spreadsheet = $reader->load($filePath);

            foreach ($spreadsheet->getSheetNames() as $sIdx => $sName) {
                $rows = $spreadsheet->getSheet($sIdx)->toArray(null, false, false, false);
                if (empty($rows)) {
                    continue;
                }
                $period = $this->detectYearMonth((string) $sName) ?? $filePeriod;
                $sheets[] = [
                    'rows' => $rows,
                    'period_ym' => $period,
                ];
            }
        } catch (\Throwable) {
            // Ignore unreadable sales file
        }

        return $sheets;
    }

    /**
     * Fast Zip+XML reader extracting all sheets + sheet names from an .xlsx file.
     *
     * @return ?array<int, array{rows: array, period_ym: ?int}>
     */
    protected function extractXlsxSheets(string $filePath, ?int $fallbackFilePeriod): ?array
    {
        $zip = new \ZipArchive();
        if ($zip->open($filePath) !== true) {
            return null;
        }

        try {
            $sst = [];
            $sstXml = $zip->getFromName('xl/sharedStrings.xml');
            if ($sstXml !== false && ($sstDoc = @simplexml_load_string($sstXml))) {
                foreach ($sstDoc->si as $si) {
                    if (isset($si->t)) {
                        $sst[] = (string) $si->t;
                    } else {
                        $parts = [];
                        foreach ($si->r as $run) {
                            $parts[] = (string) $run->t;
                        }
                        $sst[] = implode('', $parts);
                    }
                }
            }

            $wbXml = $zip->getFromName('xl/workbook.xml');
            $relsXml = $zip->getFromName('xl/_rels/workbook.xml.rels');
            if ($wbXml === false || $relsXml === false) {
                return null;
            }

            $wbDoc = @simplexml_load_string($wbXml);
            $relsDoc = @simplexml_load_string($relsXml);
            if (!$wbDoc || !$relsDoc) {
                return null;
            }

            $relMap = [];
            foreach ($relsDoc->Relationship as $rel) {
                $relMap[(string) $rel['Id']] = 'xl/' . ltrim((string) $rel['Target'], '/');
            }

            $sheetEntries = [];
            foreach ($wbDoc->sheets->sheet as $sheetNode) {
                $sheetName = (string) ($sheetNode['name'] ?? '');
                $attrs = $sheetNode->attributes('http://schemas.openxmlformats.org/officeDocument/2006/relationships');
                $rId = (string) ($attrs['id'] ?? '');
                if ($rId !== '' && isset($relMap[$rId])) {
                    $sheetEntries[] = [
                        'name' => $sheetName,
                        'target' => $relMap[$rId],
                    ];
                }
            }

            $sheets = [];
            foreach ($sheetEntries as $entry) {
                $sheetXml = $zip->getFromName($entry['target']);
                if ($sheetXml === false || !($sheetDoc = @simplexml_load_string($sheetXml)) || !isset($sheetDoc->sheetData)) {
                    continue;
                }

                $sheetRows = [];
                foreach ($sheetDoc->sheetData->row as $row) {
                    $rNum = (int) ($row['r'] ?? 0);
                    if ($rNum > 0) {
                        while (count($sheetRows) < $rNum - 1) {
                            $sheetRows[] = array_fill(0, 9, '');
                        }
                    }

                    $rowArr = [];
                    $maxIdx = 0;
                    foreach ($row->c as $c) {
                        $colIdx = $this->reader->columnIndexFromString(preg_replace('/[^A-Z]/', '', (string) $c['r']));
                        $maxIdx = max($maxIdx, $colIdx);
                        $rowArr[$colIdx] = $this->reader->extractXmlCellText($c, $sst);
                    }
                    $norm = [];
                    for ($i = 0; $i <= max($maxIdx, 8); $i++) {
                        $norm[$i] = $rowArr[$i] ?? '';
                    }
                    $sheetRows[] = $norm;
                }

                if (!empty($sheetRows)) {
                    $sheets[] = [
                        'rows' => $sheetRows,
                        'period_ym' => $this->detectYearMonth($entry['name']) ?? $fallbackFilePeriod,
                    ];
                }
            }

            return $sheets;
        } finally {
            $zip->close();
        }
    }

    /**
     * Determine 6M vs 12M membership across ALL extracted sheets (from 1 or many files) and accumulate quantities.
     */
    protected function accumulateExtractedSheets(array $extractedSheets, array &$index, array $salesMap): void
    {
        $detectedPeriods = array_values(array_unique(array_filter(
            array_column($extractedSheets, 'period_ym'),
            fn ($p) => $p !== null
        )));
        rsort($detectedPeriods); // descending YYYYMM

        // Latest 6 distinct monthly periods if periods were detected from sheet/file names
        $recent6Periods = !empty($detectedPeriods)
            ? array_flip(array_slice($detectedPeriods, 0, 6))
            : [];

        $totalSheets = count($extractedSheets);
        $fallbackSixMonthStartIdx = max(0, $totalSheets - 6);

        foreach ($extractedSheets as $idx => $sheet) {
            $periodYm = $sheet['period_ym'];
            $is6m = !empty($recent6Periods)
                ? ($periodYm !== null ? isset($recent6Periods[$periodYm]) : ($idx >= $fallbackSixMonthStartIdx))
                : ($idx >= $fallbackSixMonthStartIdx);

            $cols = $this->resolveSheetColumns(array_slice($sheet['rows'], 0, 18), $salesMap);
            $this->accumulateSheetSalesRows($sheet['rows'], $is6m, $index, $cols);
            $index['sheets_loaded']++;
        }
    }

    /**
     * Detect YYYYMM integer (e.g. 202607) from sheet name or filename (Indonesian & English month names or MM-YYYY / YYYY-MM).
     */
    protected function detectYearMonth(string $rawName): ?int
    {
        $name = pathinfo(trim($rawName), PATHINFO_FILENAME);
        if ($name === '' || preg_match('/^(sheet|lembar|page|tab)\s*\d*$/i', $name)) {
            return null;
        }

        if (preg_match('/(?:^|[^0-9])(0?[1-9]|1[0-2])[-_\/](20\d{2})(?:$|[^0-9])/', $name, $m)) {
            return ((int) $m[2]) * 100 + ((int) $m[1]);
        }
        if (preg_match('/(?:^|[^0-9])(20\d{2})[-_\/](0?[1-9]|1[0-2])(?:$|[^0-9])/', $name, $m)) {
            return ((int) $m[1]) * 100 + ((int) $m[2]);
        }

        $monthPatterns = [
            'januari|january|jan' => 1,
            'februari|february|feb' => 2,
            'maret|march|mar' => 3,
            'april|apr' => 4,
            'mei|may' => 5,
            'juni|june|jun' => 6,
            'juli|july|jul' => 7,
            'agustus|august|ags|agu|aug' => 8,
            'september|sept|sep' => 9,
            'oktober|october|okt|oct' => 10,
            'november|nov' => 11,
            'desember|december|des|dec' => 12,
        ];

        foreach ($monthPatterns as $pattern => $mNum) {
            if (preg_match('/\b(' . $pattern . ')\b\D*(20\d{2}|\d{2})\b/i', $name, $m)) {
                $yr = (int) $m[2];
                if ($yr < 100) {
                    $yr += 2000;
                }
                return $yr * 100 + $mNum;
            }
            if (preg_match('/\b(20\d{2})\D*\b(' . $pattern . ')\b/i', $name, $m)) {
                return ((int) $m[1]) * 100 + $mNum;
            }
        }

        return null;
    }

    protected function resolveSheetColumns(array $sampleRows, array $salesMap): array
    {
        $hasExplicit = ($salesMap['qty'] !== null && $salesMap['qty'] !== '')
            && (($salesMap['barcode'] !== null && $salesMap['barcode'] !== '') || ($salesMap['sku'] !== null && $salesMap['sku'] !== ''));

        if ($hasExplicit) {
            return [
                'header_row_idx' => max(0, ((int) ($salesMap['header_row'] ?: 1)) - 1),
                'sku' => ($salesMap['sku'] !== null && $salesMap['sku'] !== '') ? (int) $salesMap['sku'] : null,
                'barcode' => ($salesMap['barcode'] !== null && $salesMap['barcode'] !== '') ? (int) $salesMap['barcode'] : null,
                'qty' => (int) $salesMap['qty'],
            ];
        }

        $det = $this->reader->detectSalesHeaderAndColumns($sampleRows);
        $map = $det['mapping'];
        return [
            'header_row_idx' => max(0, ((int) ($det['header_row'] ?? 8)) - 1),
            'sku' => $map['sku'] ?? 0,
            'barcode' => $map['barcode'] ?? 1,
            'qty' => $map['qty'] ?? 4,
        ];
    }

    protected function accumulateSheetSalesRows(array $rows, bool $is6m, array &$index, array $cols): void
    {
        $start = ($cols['header_row_idx'] ?? 0) + 1;
        $total = count($rows);
        $skuIdx = $cols['sku'];
        $bcIdx = $cols['barcode'];
        $qtyIdx = $cols['qty'];

        for ($i = $start; $i < $total; $i++) {
            $r = $rows[$i] ?? [];
            $kd = $skuIdx !== null ? trim((string) ($r[$skuIdx] ?? '')) : '';
            $bc = $bcIdx !== null ? trim((string) ($r[$bcIdx] ?? '')) : '';
            $qtyRaw = $qtyIdx !== null ? ($r[$qtyIdx] ?? '') : '';
            if (preg_match('/^(total|grand\s*total|subtotal)/i', $kd) || preg_match('/^(total|grand\s*total|subtotal)/i', $bc)) {
                break;
            }
            $this->recordSaleItem($kd, $bc, $qtyRaw, $is6m, $index);
        }
    }

    protected function recordSaleItem(string $kd, string $bc, mixed $qtyRaw, bool $is6m, array &$index): void
    {
        if (($kd === '' && $bc === '') || preg_match('/^(kd\s*brg|kode|no\.?\s*barang|barcode|upc)/i', $kd)) {
            return;
        }
        $qty = $this->sanitizeQty($qtyRaw);
        if ($qty <= 0) return;

        if ($kd !== '') {
            $index['kd_12m'][$kd] = ($index['kd_12m'][$kd] ?? 0.0) + $qty;
            if ($is6m) $index['kd_6m'][$kd] = ($index['kd_6m'][$kd] ?? 0.0) + $qty;
        }
        if ($bc !== '') {
            $index['bc_12m'][$bc] = ($index['bc_12m'][$bc] ?? 0.0) + $qty;
            if ($is6m) $index['bc_6m'][$bc] = ($index['bc_6m'][$bc] ?? 0.0) + $qty;
        }
    }

    protected function sanitizeQty(mixed $raw): float
    {
        if (is_numeric($raw)) return (float) $raw;
        if (empty($raw)) return 0.0;
        $str = preg_replace('/(?<=\d)\.(?=\d{3}(?:[,\.]|$))/', '', trim((string) $raw));
        $str = preg_replace('/[^\d\.\-]/', '', str_replace(',', '.', $str));
        return is_numeric($str) ? (float) $str : 0.0;
    }

    public function evaluateItem(
        float $stockQty,
        ?string $rawCategory,
        ?string $rawSku,
        ?string $rawBarcode,
        ?string $matchedProductId,
        string $currentSuggestedAction,
        ?string $currentNotes,
        array &$salesIndex,
        bool $enforceZeroStockFilter = true
    ): array {
        $kd = trim((string) $rawSku);
        $bc = trim((string) $rawBarcode);
        $isSeasonal = str_contains(strtoupper(trim((string) $rawCategory)), 'SEASONAL');

        $q6m = (float) (
            ($bc !== '' ? ($salesIndex['bc_6m'][$bc] ?? 0) : 0)
            ?: ($kd !== '' ? ($salesIndex['kd_6m'][$kd] ?? 0) : 0)
            ?: ($matchedProductId ? ($salesIndex['prod_6m'][$matchedProductId] ?? 0) : 0)
        );
        $q12m = (float) (
            ($bc !== '' ? ($salesIndex['bc_12m'][$bc] ?? 0) : 0)
            ?: ($kd !== '' ? ($salesIndex['kd_12m'][$kd] ?? 0) : 0)
            ?: ($matchedProductId ? ($salesIndex['prod_12m'][$matchedProductId] ?? 0) : 0)
        );

        $hasSalesData = !empty($salesIndex['bc_12m']) || !empty($salesIndex['kd_12m']) || !empty($salesIndex['prod_12m']);

        if ($stockQty <= 0 && $enforceZeroStockFilter && $hasSalesData) {
            if ($isSeasonal && $q12m <= 0) {
                return [
                    'suggested_action' => 'SKIP',
                    'notes' => "🚫 Auto-Skip (SEASONAL): Stok <= 0 & tidak ada penjualan 12 bulan terakhir. | " . ($currentNotes ?? ''),
                ];
            }
            if (!$isSeasonal && $q6m <= 0) {
                return [
                    'suggested_action' => 'SKIP',
                    'notes' => "🚫 Auto-Skip: Stok <= 0 & tidak ada penjualan 6 bulan terakhir. | " . ($currentNotes ?? ''),
                ];
            }
        }

        $salesNote = ($q6m > 0 || $q12m > 0)
            ? " [Terjual 6Bln: " . number_format($q6m, 0, ',', '.') . ", 12Bln: " . number_format($q12m, 0, ',', '.') . "]"
            : '';

        return [
            'suggested_action' => $currentSuggestedAction,
            'notes' => ($currentNotes ?? '') . $salesNote,
        ];
    }
}
