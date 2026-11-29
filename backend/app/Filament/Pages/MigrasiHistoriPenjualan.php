<?php

namespace App\Filament\Pages;

use App\Models\Branch;
use App\Models\ProductMonthlySalesHistory;
use App\Models\Stock;
use App\Services\BranchMigrationSpreadsheetReader;
use App\Services\DynamicMinMaxService;
use App\Services\SalesHistoryImportService;
use BezhanSalleh\FilamentShield\Traits\HasPageShield;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Support\Facades\DB;
use Livewire\WithFileUploads;

class MigrasiHistoriPenjualan extends Page
{
    use HasPageShield, WithFileUploads;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-arrow-up-tray';
    protected static ?string $navigationLabel = 'Migrasi Histori Penjualan';
    protected static ?string $title = 'Migrasi Histori Penjualan & Min-Max Dinamis';
    protected static \UnitEnum|string|null $navigationGroup = 'PERSEDIAAN';
    protected static ?int $navigationSort = 4;
    protected static ?string $slug = 'migrasi-histori-penjualan';

    protected string $view = 'filament.pages.migrasi-histori-penjualan';

    public string $selected_branch_id = '';
    public $files = [];
    public ?array $preview_data = null;
    public ?array $import_result = null;
    public ?array $recalculate_result = null;
    public bool $auto_recalculate = true;
    public int $eval_months = 12;

    // Column mapping properties for uploaded Sales Excel
    public int $sales_header_row = 8;
    public string $sales_col_barcode = '';
    public string $sales_col_sku = '';
    public string $sales_col_name = '';
    public string $sales_col_qty = '';
    public array $detected_column_options = [];

    public function mount(): void
    {
        $defaultBranch = auth()->user()->branch_id ?? Branch::first()?->id ?? '';
        $this->selected_branch_id = (string)$defaultBranch;
    }

    public function updatedSelectedBranchId(): void
    {
        $this->preview_data = null;
        $this->import_result = null;
        $this->recalculate_result = null;
    }

    public function updatedFiles(): void
    {
        $this->preview_data = null;
        $this->import_result = null;
        $this->autoDetectSalesColumns();
    }

    public function updatedSalesHeaderRow(): void
    {
        $this->preview_data = null;
        $this->refreshColumnOptionsForHeaderRow();
    }

    protected function autoDetectSalesColumns(): void
    {
        if (empty($this->files)) {
            $this->detected_column_options = [];
            return;
        }

        try {
            $firstFile = is_array($this->files) ? reset($this->files) : $this->files;
            if (!$firstFile || !method_exists($firstFile, 'getRealPath')) return;

            $reader = app(BranchMigrationSpreadsheetReader::class);
            $rows = $reader->readPreviewRows($firstFile->getRealPath(), 20);
            if (empty($rows)) return;

            $detected = $reader->detectSalesHeaderAndColumns($rows);
            $map = $detected['mapping'];

            $this->sales_header_row = (int) ($detected['header_row'] ?? 8);
            $this->sales_col_barcode = $map['barcode'] !== null ? (string) $map['barcode'] : '';
            $this->sales_col_sku = $map['sku'] !== null ? (string) $map['sku'] : '';
            $this->sales_col_name = $map['name'] !== null ? (string) $map['name'] : '';
            $this->sales_col_qty = $map['qty'] !== null ? (string) $map['qty'] : '';
            $this->detected_column_options = $detected['column_options'] ?? [];
        } catch (\Throwable) {
            // Fallback silently if unreadable
        }
    }

    protected function refreshColumnOptionsForHeaderRow(): void
    {
        if (empty($this->files)) return;
        try {
            $firstFile = is_array($this->files) ? reset($this->files) : $this->files;
            if (!$firstFile || !method_exists($firstFile, 'getRealPath')) return;

            $reader = app(BranchMigrationSpreadsheetReader::class);
            $rows = $reader->readPreviewRows($firstFile->getRealPath(), max(22, $this->sales_header_row + 5));
            $hIdx = max(0, $this->sales_header_row - 1);
            $header = $rows[$hIdx] ?? [];
            $sample = $rows[$hIdx + 1] ?? [];

            $opts = [];
            foreach ($header as $idx => $rawCol) {
                $letter = $reader->columnLetterFromIndex((int) $idx);
                $title = trim((string) $rawCol) ?: '(Tanpa Judul)';
                $sVal = trim((string) ($sample[$idx] ?? ''));
                if (mb_strlen($sVal) > 25) $sVal = mb_substr($sVal, 0, 25) . '...';
                $opts[$idx] = "Kolom {$letter}: {$title}" . ($sVal !== '' ? " — Contoh: {$sVal}" : '');
            }
            if (!empty($opts)) {
                $this->detected_column_options = $opts;
            }
        } catch (\Throwable) {
        }
    }

    public function getMappingSampleRowsProperty(): array
    {
        if (empty($this->files)) return [];
        try {
            $firstFile = is_array($this->files) ? reset($this->files) : $this->files;
            if (!$firstFile || !method_exists($firstFile, 'getRealPath')) return [];

            $reader = app(BranchMigrationSpreadsheetReader::class);
            $rows = $reader->readPreviewRows($firstFile->getRealPath(), max(24, $this->sales_header_row + 6));
            $hIdx = max(0, $this->sales_header_row - 1);

            $samples = array_values(array_filter(
                array_slice($rows, $hIdx + 1, 8),
                fn (array $r) => count(array_filter($r, fn ($v) => trim((string) $v) !== '')) > 0
            ));
            return array_slice($samples, 0, 3);
        } catch (\Throwable) {
            return [];
        }
    }

    protected function getSalesMappingConfig(): array
    {
        return [
            'header_row' => $this->sales_header_row,
            'barcode' => $this->sales_col_barcode !== '' ? (int) $this->sales_col_barcode : null,
            'sku' => $this->sales_col_sku !== '' ? (int) $this->sales_col_sku : null,
            'name' => $this->sales_col_name !== '' ? (int) $this->sales_col_name : null,
            'qty' => $this->sales_col_qty !== '' ? (int) $this->sales_col_qty : null,
        ];
    }

    public function runPreview(?SalesHistoryImportService $importService = null): void
    {
        $importService = $importService ?? app(SalesHistoryImportService::class);

        if (empty($this->files)) {
            Notification::make()
                ->title('Pilih File Terlebih Dahulu')
                ->body('Silakan pilih satu atau beberapa file Excel (.xls / .xlsx) laporan penjualan lama.')
                ->warning()
                ->send();
            return;
        }

        if (empty($this->selected_branch_id)) {
            Notification::make()
                ->title('Pilih Cabang')
                ->body('Tentukan cabang target untuk migrasi data.')
                ->warning()
                ->send();
            return;
        }

        try {
            $filePaths = [];
            foreach ($this->files as $file) {
                $filePaths[] = $file->getRealPath();
            }

            $this->preview_data = $importService->preview($filePaths, $this->selected_branch_id, $this->getSalesMappingConfig());

            Notification::make()
                ->title('Pratinjau Selesai')
                ->body("Terdeteksi {$this->preview_data['total_sheets']} sheet dan {$this->preview_data['matched_records_count']} baris produk cocok.")
                ->success()
                ->send();
        } catch (\Throwable $e) {
            Notification::make()
                ->title('Gagal Membaca File')
                ->body($e->getMessage())
                ->danger()
                ->send();
        }
    }

    public function runImport(?SalesHistoryImportService $importService = null, ?DynamicMinMaxService $dynamicService = null): void
    {
        $importService = $importService ?? app(SalesHistoryImportService::class);
        $dynamicService = $dynamicService ?? app(DynamicMinMaxService::class);

        if (empty($this->files)) {
            Notification::make()->title('File Belum Dipilih')->warning()->send();
            return;
        }

        try {
            $filePaths = [];
            foreach ($this->files as $file) {
                $filePaths[] = $file->getRealPath();
            }

            $this->import_result = $importService->import($filePaths, $this->selected_branch_id, $this->getSalesMappingConfig());

            Notification::make()
                ->title('Import Data Berhasil!')
                ->body("Sebanyak " . ($this->import_result['saved_to_database'] ?? 0) . " data histori penjualan berhasil disimpan ke database analitik.")
                ->success()
                ->send();

            if ($this->auto_recalculate) {
                $this->runRecalculate($dynamicService);
            }
        } catch (\Throwable $e) {
            Notification::make()->title('Gagal Melakukan Import')->body($e->getMessage())->danger()->send();
        }
    }

    public function runRecalculate(?DynamicMinMaxService $dynamicService = null): void
    {
        $dynamicService = $dynamicService ?? app(DynamicMinMaxService::class);

        if (empty($this->selected_branch_id)) {
            Notification::make()->title('Pilih Cabang Terlebih Dahulu')->warning()->send();
            return;
        }

        try {
            $this->recalculate_result = $dynamicService->recalculateForBranch(
                $this->selected_branch_id,
                null,
                $this->eval_months
            );

            Notification::make()
                ->title('Kalkulasi Min-Max Dinamis Selesai')
                ->body("{$this->recalculate_result['total_stocks_updated']} stok produk di cabang ini telah diperbarui secara otomatis berbasis statistik.")
                ->success()
                ->send();
        } catch (\Throwable $e) {
            Notification::make()->title('Kalkulasi Gagal')->body($e->getMessage())->danger()->send();
        }
    }

    public function clearFiles(): void
    {
        $this->files = [];
        $this->preview_data = null;
        $this->import_result = null;
        $this->recalculate_result = null;
        $this->detected_column_options = [];
    }

    public function getBranchStatsProperty(): array
    {
        if (empty($this->selected_branch_id)) {
            return [
                'total_migration_records' => 0,
                'unique_products_migrated' => 0,
                'earliest_live_pos' => '-',
                'total_active_stocks' => 0,
            ];
        }

        $totalRecs = ProductMonthlySalesHistory::where('branch_id', $this->selected_branch_id)->count();
        $uniqueProds = ProductMonthlySalesHistory::where('branch_id', $this->selected_branch_id)->distinct('product_id')->count('product_id');

        $earliestLive = DB::table('transactions')
            ->where('branch_id', $this->selected_branch_id)
            ->where(function ($q) {
                $q->where('is_voided', 0)->orWhereNull('is_voided');
            })
            ->min('created_at');

        $activeStocks = Stock::where('branch_id', $this->selected_branch_id)->where('is_active', true)->count();

        return [
            'total_migration_records' => $totalRecs,
            'unique_products_migrated' => $uniqueProds,
            'earliest_live_pos' => $earliestLive ? \Carbon\Carbon::parse($earliestLive)->format('F Y') : 'Belum Ada Transaksi Riil',
            'total_active_stocks' => $activeStocks,
        ];
    }
}
