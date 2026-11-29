<?php

namespace App\Services;

use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Reader\IReadFilter;

class BranchMigrationSpreadsheetReader
{
    public function resolveFilePath(mixed $state): ?string
    {
        if (empty($state)) return null;
        if ($state instanceof TemporaryUploadedFile) return $state->getRealPath();
        if (is_array($state)) {
            foreach ($state as $item) {
                $resolved = $this->resolveFilePath($item);
                if ($resolved) return $resolved;
            }
            return null;
        }

        if (is_string($state)) {
            if (file_exists($state)) return $state;
            if (Storage::disk('local')->exists($state)) return Storage::disk('local')->path($state);
            if (Storage::disk('public')->exists($state)) return Storage::disk('public')->path($state);
        }
        return null;
    }

    /**
     * Resolve all uploaded files from a single or multiple FileUpload state, preserving display names.
     *
     * @return array<int, array{path: string, name: string}>
     */
    public function resolveAllFiles(mixed $state): array
    {
        if (empty($state)) return [];
        $items = is_array($state) ? $state : [$state];
        $resolved = [];
        $seenPaths = [];

        foreach ($items as $item) {
            if ($item instanceof TemporaryUploadedFile) {
                $realPath = $item->getRealPath();
                if ($realPath && file_exists($realPath) && !isset($seenPaths[$realPath])) {
                    $seenPaths[$realPath] = true;
                    $resolved[] = [
                        'path' => $realPath,
                        'name' => $item->getClientOriginalName() ?: basename($realPath),
                    ];
                }
                continue;
            }

            if (is_array($item)) {
                foreach ($this->resolveAllFiles($item) as $sub) {
                    if (!isset($seenPaths[$sub['path']])) {
                        $seenPaths[$sub['path']] = true;
                        $resolved[] = $sub;
                    }
                }
                continue;
            }

            if (is_string($item) && $item !== '') {
                $path = $this->resolveFilePath($item);
                if ($path && file_exists($path) && !isset($seenPaths[$path])) {
                    $seenPaths[$path] = true;
                    $resolved[] = [
                        'path' => $path,
                        'name' => basename($item),
                    ];
                }
            }
        }

        return $resolved;
    }

    public function readPreviewRows(string $filePath, int $maxRows = 12): array
    {
        if (!file_exists($filePath)) return [];
        if (strtolower(pathinfo($filePath, PATHINFO_EXTENSION)) === 'xlsx') {
            $fastRows = $this->readXlsxXmlRows($filePath, $maxRows);
            if (!empty($fastRows)) return $fastRows;
        }

        $reader = IOFactory::createReaderForFile($filePath);
        $reader->setReadDataOnly(true);
        $reader->setReadFilter(new class($maxRows) implements IReadFilter {
            public function __construct(private int $limit) {}
            public function readCell(string $columnAddress, int $row, string $worksheetName = ''): bool
            {
                return $row <= $this->limit;
            }
        });
        return $reader->load($filePath)->getActiveSheet()->toArray(null, false, false, false);
    }

    public function readAllRows(string $filePath): array
    {
        if (!file_exists($filePath)) return [];
        if (strtolower(pathinfo($filePath, PATHINFO_EXTENSION)) === 'xlsx') {
            $fastRows = $this->readXlsxXmlRows($filePath, null);
            if (!empty($fastRows)) return $fastRows;
        }

        $reader = IOFactory::createReaderForFile($filePath);
        $reader->setReadDataOnly(true);
        return $reader->load($filePath)->getActiveSheet()->toArray(null, false, false, false);
    }

    protected function readXlsxXmlRows(string $filePath, ?int $maxRows = null): array
    {
        if (!class_exists(\ZipArchive::class)) return [];
        $zip = new \ZipArchive();
        if ($zip->open($filePath) !== true) return [];

        try {
            $sst = [];
            $sstXml = $zip->getFromName('xl/sharedStrings.xml');
            if ($sstXml !== false && ($sstDoc = @simplexml_load_string($sstXml))) {
                foreach ($sstDoc->si as $si) {
                    if (isset($si->t)) {
                        $sst[] = (string) $si->t;
                    } else {
                        $parts = [];
                        foreach ($si->r as $run) $parts[] = (string) $run->t;
                        $sst[] = implode('', $parts);
                    }
                }
            }

            $sheetXml = $zip->getFromName('xl/worksheets/sheet1.xml');
            if ($sheetXml === false || !($sheetDoc = @simplexml_load_string($sheetXml)) || !isset($sheetDoc->sheetData)) {
                return [];
            }

            $rows = [];
            foreach ($sheetDoc->sheetData->row as $row) {
                $rNum = (int) ($row['r'] ?? 0);
                if ($rNum > 0) {
                    while (count($rows) < $rNum - 1) {
                        $rows[] = array_fill(0, 12, '');
                        if ($maxRows !== null && count($rows) >= $maxRows) {
                            break 2;
                        }
                    }
                }

                $rowArr = [];
                $maxColIdx = 0;
                foreach ($row->c as $c) {
                    $colLetters = preg_replace('/[^A-Z]/', '', (string) $c['r']);
                    $colIdx = $this->columnIndexFromString($colLetters);
                    $maxColIdx = max($maxColIdx, $colIdx);
                    $rowArr[$colIdx] = $this->extractXmlCellText($c, $sst);
                }

                $normalizedRow = [];
                for ($i = 0; $i <= max($maxColIdx, 11); $i++) {
                    $normalizedRow[$i] = $rowArr[$i] ?? '';
                }
                $rows[] = $normalizedRow;
                if ($maxRows !== null && count($rows) >= $maxRows) break;
            }
            return $rows;
        } finally {
            $zip->close();
        }
    }

    /**
     * Extract cell text from an XLSX <c> node, supporting SharedStrings (t="s"),
     * plain inline strings (<is><t>), Accurate Online / JasperReports rich-text inline strings (<is><r><t>),
     * formula strings (t="str"), and numeric values (<v>).
     */
    public function extractXmlCellText(\SimpleXMLElement $c, array $sst): string
    {
        $type = (string) ($c['t'] ?? '');

        if ($type === 's') {
            $idxStr = isset($c->v) ? (string) $c->v : '';
            return ($idxStr !== '' && isset($sst[(int) $idxStr])) ? $sst[(int) $idxStr] : '';
        }

        if ($type === 'inlineStr' && isset($c->is)) {
            if (isset($c->is->t)) {
                return (string) $c->is->t;
            }
            if (isset($c->is->r)) {
                $parts = [];
                foreach ($c->is->r as $run) {
                    if (isset($run->t)) {
                        $parts[] = (string) $run->t;
                    }
                }
                return implode('', $parts);
            }
            return '';
        }

        return isset($c->v) ? (string) $c->v : '';
    }

    public function columnIndexFromString(string $letters): int
    {
        $letters = strtoupper($letters);
        $idx = 0;
        for ($i = 0, $len = strlen($letters); $i < $len; $i++) {
            $idx = $idx * 26 + (ord($letters[$i]) - 64);
        }
        return max(0, $idx - 1);
    }

    public function columnLetterFromIndex(int $index): string
    {
        $index++;
        $letter = '';
        while ($index > 0) {
            $mod = ($index - 1) % 26;
            $letter = chr(65 + $mod) . $letter;
            $index = (int) (($index - $mod) / 26);
        }
        return $letter;
    }

    public function detectHeaderAndColumns(array $previewRows, ?int $overrideHeaderRow = null): array
    {
        $headerRowIdx = 0;
        $bestScore = -1;

        if ($overrideHeaderRow !== null && $overrideHeaderRow >= 1 && isset($previewRows[$overrideHeaderRow - 1])) {
            $headerRowIdx = $overrideHeaderRow - 1;
        } else {
            foreach (array_slice($previewRows, 0, 10, true) as $rIdx => $row) {
                $score = 0;
                foreach ($row as $cell) {
                    $val = strtoupper(trim((string) $cell));
                    if (in_array($val, ['BARCODE', 'UPC/BARCODE', 'NM BRG', 'NAMA BARANG', 'KETERANGAN BARANG', 'HRG JUAL', 'HARGA JUAL', 'HRG BELI', 'SATUAN', 'GOLONGAN', 'QTY', 'KUANTITAS', 'STOK'])) {
                        $score += 2;
                    } elseif (preg_match('/(BARCODE|UPC|KODE\s*#|NAMA|KETERANGAN|HARGA|HRG|STOK|QTY|KUA|SATUAN|GOLONGAN|KATEGORI|SUPPLIER|PEMASOK)/i', $val)) {
                        $score += 1;
                    }
                }
                if ($score > $bestScore) {
                    $bestScore = $score;
                    $headerRowIdx = $rIdx;
                }
            }
        }

        $header = $previewRows[$headerRowIdx] ?? [];
        $sampleRow = $previewRows[$headerRowIdx + 1] ?? [];
        $map = [
            'header_row' => $headerRowIdx + 1,
            'sku' => null, 'barcode' => null, 'name' => null, 'uom' => null,
            'cost' => null, 'cost_tax' => null, 'stock' => null, 'price' => null, 'supplier' => null,
            'category' => null, 'sub_category' => null, 'min_qty' => null, 'max_qty' => null,
        ];

        foreach ($header as $idx => $rawCol) {
            $col = strtoupper(trim((string) $rawCol));
            if ($col === '') continue;

            if ($map['barcode'] === null && preg_match('/^(BARCODE|UPC\/BARCODE.*|UPC|KODE\s*BARCODE|EAN|NO\.?\s*BARCODE)$/i', $col)) $map['barcode'] = $idx;
            elseif ($map['sku'] === null && preg_match('/^(KD\s*BRG|KODE\s*BARANG|KODE\s*BRG|KODE\s*#.*|NO\.?\s*BARANG|ITEM\s*NO|PLU|SKU|KODE)$/i', $col)) $map['sku'] = $idx;
            elseif ($map['name'] === null && preg_match('/^(NM\s*BRG|NAMA\s*BARANG|KETERANGAN\s*BARANG|DESKRIPSI\s*BARANG|NAMA\s*PRODUK|NAMA\s*ITEM|PRODUK|DESKRIPSI)$/i', $col)) $map['name'] = $idx;
            elseif ($map['uom'] === null && preg_match('/^(SATUAN|SATUAN\s*#?1|UOM|UNIT|SAT)$/i', $col)) $map['uom'] = $idx;
            elseif ($map['cost_tax'] === null && preg_match('/(HRG\s*BELI|HARGA\s*BELI|HB|HPP|HARGA\s*POKOK|MODAL|COST).*(PPN|TAX|PAJAK)|^(HPP\s*\+?\s*PPN|HB\s*\+?\s*PPN)$/i', $col)) $map['cost_tax'] = $idx;
            elseif ($map['cost'] === null && !preg_match('/(PPN|TAX|PAJAK)/i', $col) && preg_match('/(HRG\s*BELI|HARGA\s*BELI|DEF\.?\s*HRG\.?\s*BELI|RATA-RATA\s*HARGA\s*B.*|BIAYA\s*RATA|NILAI\s*SATUAN|HPP|HARGA\s*POKOK|MODAL|COST)/i', $col)) $map['cost'] = $idx;
            elseif ($map['price'] === null && preg_match('/(HRG\s*JUAL|HARGA\s*JUAL|DEF\.?\s*HRG\.?\s*JUAL|DEF\.?\s*HR.*|SELLING\s*PRICE|HARGA\s*1|JUAL)/i', $col)) $map['price'] = $idx;
            elseif ($map['min_qty'] === null && preg_match('/(QTY\s*MIN|MIN\s*QTY|STOK\s*MIN|MIN\s*STOK)/i', $col)) $map['min_qty'] = $idx;
            elseif ($map['max_qty'] === null && preg_match('/(QTY\s*MAX|MAX\s*QTY|STOK\s*MAX|MAX\s*STOK)/i', $col)) $map['max_qty'] = $idx;
            elseif ($map['stock'] === null && preg_match('/^(QTY|KUA|KUANTITAS|STOK|STOCK|STOK\s*AKHIR|QOH|JUMLAH|SALDO)$/i', $col)) $map['stock'] = $idx;
            elseif ($map['sub_category'] === null && preg_match('/^(SUB\s*GOL|SUB\s*GOLONGAN|SUB\s*KATEGORI|SUB\s*CATEGORY)$/i', $col)) $map['sub_category'] = $idx;
            elseif ($map['category'] === null && preg_match('/^(GOLONGAN|KATEGORI|KATEGORI\s*BARANG.*|CATEGORY|GOL|DEPARTEMEN)$/i', $col)) $map['category'] = $idx;
            elseif ($map['supplier'] === null && preg_match('/^(SUPPLIER|PEMASOK.*|NAMA\s*PEMASOK.*|VENDOR|NAMA\s*SUPPLIER.*)$/i', $col)) $map['supplier'] = $idx;
        }

        foreach ($header as $idx => $rawCol) {
            if (strtoupper(trim((string) $rawCol)) === 'NAMA') {
                if ($map['name'] === null) $map['name'] = $idx;
                elseif ($map['supplier'] === null && $map['name'] !== $idx) $map['supplier'] = $idx;
            }
        }

        $columnOptions = [];
        foreach ($header as $idx => $rawCol) {
            $letter = $this->columnLetterFromIndex((int) $idx);
            $colTitle = trim((string) $rawCol) ?: '(Tanpa Judul)';
            $sampleVal = trim((string) ($sampleRow[$idx] ?? ''));
            if (mb_strlen($sampleVal) > 28) $sampleVal = mb_substr($sampleVal, 0, 28) . '...';
            $columnOptions[$idx] = "Kolom {$letter}: {$colTitle}" . ($sampleVal !== '' ? " — Contoh: {$sampleVal}" : '');
        }

        return [
            'header_row' => $map['header_row'],
            'mapping' => $map,
            'column_options' => $columnOptions,
            'preview_rows' => array_slice($previewRows, $headerRowIdx + 1, 5),
            'header_labels' => $header,
        ];
    }

    /**
     * Detect header row & columns specifically for Sales History Excel files (Legacy POS & Accurate Online).
     */
    public function detectSalesHeaderAndColumns(array $previewRows, ?int $overrideHeaderRow = null): array
    {
        $headerRowIdx = 0;
        $bestScore = -1;

        if ($overrideHeaderRow !== null && $overrideHeaderRow >= 1 && isset($previewRows[$overrideHeaderRow - 1])) {
            $headerRowIdx = $overrideHeaderRow - 1;
        } else {
            foreach (array_slice($previewRows, 0, 18, true) as $rIdx => $row) {
                $score = 0;
                foreach ($row as $cell) {
                    $val = strtoupper(trim((string) $cell));
                    if ($val === '') continue;
                    if (preg_match('/^(KD\s*BRG|KODE\s*BARANG|KODE\s*#.*|NO\.?\s*BARANG|BARCODE|UPC\/BARCODE.*|NM\s*BRG|NAMA\s*BARANG|KETERANGAN\s*BARANG|QTY|KUA|KUANTITAS|JUMLAH|TERJUAL)$/i', $val)) {
                        $score += 3;
                    } elseif (preg_match('/(BARCODE|UPC|KODE|SKU|NAMA|KETERANGAN|QTY|KUA|KUANTITAS|TERJUAL)/i', $val)) {
                        $score += 1;
                    }
                }
                if ($score > $bestScore) {
                    $bestScore = $score;
                    $headerRowIdx = $rIdx;
                }
            }
        }

        $header = $previewRows[$headerRowIdx] ?? [];
        $sampleRows = array_values(array_filter(
            array_slice($previewRows, $headerRowIdx + 1, 8),
            fn (array $r) => count(array_filter($r, fn ($v) => trim((string) $v) !== '')) > 0
        ));
        $sampleRow = $sampleRows[0] ?? [];

        $map = [
            'header_row' => $headerRowIdx + 1,
            'sku' => null,
            'barcode' => null,
            'name' => null,
            'qty' => null,
        ];

        foreach ($header as $idx => $rawCol) {
            $col = strtoupper(trim((string) $rawCol));
            if ($col === '') continue;

            if ($map['barcode'] === null && preg_match('/^(BARCODE|UPC\/BARCODE.*|UPC|KODE\s*BARCODE|EAN|NO\.?\s*BARCODE)$/i', $col)) {
                $map['barcode'] = $idx;
            } elseif ($map['sku'] === null && preg_match('/^(KD\s*BRG|KODE\s*BARANG|KODE\s*BRG|KODE\s*#.*|NO\.?\s*BARANG|ITEM\s*NO|PLU|SKU|KODE)$/i', $col)) {
                $map['sku'] = $idx;
            } elseif ($map['name'] === null && preg_match('/^(NM\s*BRG|NAMA\s*BARANG|KETERANGAN\s*BARANG|KETERANGAN|DESKRIPSI\s*BARANG|NAMA\s*PRODUK|PRODUK|NAMA)$/i', $col)) {
                $map['name'] = $idx;
            } elseif ($map['qty'] === null && preg_match('/^(QTY|KUA|KUANTITAS|JUMLAH|QTY\s*TERJUAL|KUANTITAS\s*PENJUALAN|TERJUAL|QUANTITY)$/i', $col)) {
                $map['qty'] = $idx;
            }
        }

        $columnOptions = [];
        foreach ($header as $idx => $rawCol) {
            $letter = $this->columnLetterFromIndex((int) $idx);
            $colTitle = trim((string) $rawCol) ?: '(Tanpa Judul)';
            $sampleVal = trim((string) ($sampleRow[$idx] ?? ''));
            if (mb_strlen($sampleVal) > 28) $sampleVal = mb_substr($sampleVal, 0, 28) . '...';
            $columnOptions[$idx] = "Kolom {$letter}: {$colTitle}" . ($sampleVal !== '' ? " — Contoh: {$sampleVal}" : '');
        }

        return [
            'header_row' => $map['header_row'],
            'mapping' => $map,
            'column_options' => $columnOptions,
            'preview_rows' => array_slice($sampleRows, 0, 3),
            'header_labels' => $header,
        ];
    }
}
