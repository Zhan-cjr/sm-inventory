<?php

namespace App\Filament\Resources\BranchMigrations\Pages;

use App\Filament\Actions\BranchMigrationEntityMappingAction;
use App\Filament\Resources\BranchMigrations\BranchMigrationResource;
use App\Models\BranchMigration;
use App\Services\BranchMigrationExecutionService;
use App\Services\BranchMigrationImportParserService;
use App\Services\BranchMigrationRollbackService;
use App\Services\BranchMigrationSpreadsheetReader;
use Filament\Actions\Action;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Schemas\Components\Grid;
use Illuminate\Support\HtmlString;
use Livewire\Attributes\On;

class ViewBranchMigration extends ViewRecord
{
    protected static string $resource = BranchMigrationResource::class;

    #[On('migration-counters-updated')]
    public function refreshMigrationStats(): void
    {
        $this->record->refresh();
    }

    public function tickProgress(): void
    {
        $this->record->refresh();

        if ($this->record->status === 'ANALYZING') {
            /** @var BranchMigrationImportParserService $parser */
            $parser = app(BranchMigrationImportParserService::class);
            $res = $parser->processNextChunk($this->record, 1500);
            $this->record->refresh();

            if (!empty($res['done'])) {
                Notification::make()
                    ->title('Analisis Pencocokan Selesai!')
                    ->body("Berhasil menganalisis {$this->record->total_rows} baris barang. Silakan periksa Pemetaan Supplier & Kategori untuk Produk Baru.")
                    ->success()
                    ->send();
                $this->js('window.location.reload()');
            }
        } elseif ($this->record->status === 'EXECUTING') {
            /** @var BranchMigrationExecutionService $executor */
            $executor = app(BranchMigrationExecutionService::class);
            $res = $executor->executeNextChunk($this->record, 400);
            $this->record->refresh();

            if (!empty($res['done'])) {
                Notification::make()
                    ->title('Migrasi Cabang Selesai Diterapkan!')
                    ->body('Seluruh stok cabang, multi-barcode, dan produk baru berhasil disimpan ke database.')
                    ->success()
                    ->send();
                $this->js('window.location.reload()');
            }
        }
    }

    protected function getColumnOptionsForRecord(): array
    {
        $reader = app(BranchMigrationSpreadsheetReader::class);
        $path = $reader->resolveFilePath($this->record->file_path);
        if (!$path || !file_exists($path)) return [];
        $preview = $reader->readPreviewRows($path, 12);
        return $reader->detectHeaderAndColumns($preview)['column_options'];
    }

    protected function getHeaderActions(): array
    {
        return [
            BranchMigrationEntityMappingAction::make(fn () => $this->record),

            Action::make('refresh_smart_matching')
                ->label('Segarkan Deteksi Brand & Supplier')
                ->icon('heroicon-o-sparkles')
                ->color('primary')
                ->visible(fn () => $this->record->status === 'READY_FOR_REVIEW')
                ->action(function () {
                    /** @var BranchMigrationImportParserService $parser */
                    $parser = app(BranchMigrationImportParserService::class);
                    $res = $parser->refreshUnreviewedMatches($this->record);
                    $this->record->refresh();

                    Notification::make()
                        ->title('Pencocokan Brand & Supplier Diperbarui!')
                        ->body("{$res['upgraded_to_match']} produk singkatan berhasil dicocokkan ke Master Global, dan {$res['supplier_resolved']} baris supplier otomatis tertaut ke Master Supplier (tanpa mengubah item yang sudah direview).")
                        ->success()
                        ->send();

                    $this->js('window.location.reload()');
                }),

            Action::make('remap_and_reanalyze')
                ->label('Ubah Mapping Kolom & Analisis Ulang')
                ->icon('heroicon-o-adjustments-horizontal')
                ->color('info')
                ->modalWidth('4xl')
                ->modalHeading('Sesuaikan Pemetaan Kolom Excel & Analisis Ulang')
                ->modalDescription('Pilih kolom Excel yang sesuai untuk masing-masing atribut, lalu klik Simpan untuk mengulang analisis pencocokan.')
                ->visible(fn () => !in_array($this->record->status, ['COMPLETED', 'EXECUTING'], true))
                ->fillForm(fn () => ['mapping_config' => $this->record->mapping_config ?? []])
                ->form(function () {
                    $opts = $this->getColumnOptionsForRecord();
                    return [
                        Grid::make(3)->schema([
                            TextInput::make('mapping_config.header_row')->label('Baris Header Tabel')->numeric()->default(1)->required(),
                            Select::make('mapping_config.barcode')->label('Kolom Barcode Utama')->options($opts)->placeholder('-- Pilih Kolom Barcode --'),
                            Select::make('mapping_config.sku')->label('Kolom Kode Barang / PLU')->options($opts)->placeholder('-- Opsional --'),
                            Select::make('mapping_config.name')->label('Kolom Nama Barang (Wajib)')->options($opts)->required(),
                            Select::make('mapping_config.cost')->label('Kolom Harga Beli / HPP')->options($opts)->placeholder('-- Pilih Kolom HPP --'),
                            Select::make('mapping_config.cost_tax')->label('Kolom HPP + PPN')->options($opts)->placeholder('-- Opsional (Beda = Kena PPN) --'),
                            Select::make('mapping_config.price')->label('Kolom Harga Jual Cabang')->options($opts)->required(),
                            Select::make('mapping_config.stock')->label('Kolom Stok Akhir (Qty)')->options($opts)->required(),
                            Select::make('mapping_config.uom')->label('Kolom Satuan (UOM)')->options($opts)->placeholder('-- Default: PCS --'),
                            Select::make('mapping_config.supplier')->label('Kolom Supplier / Pemasok')->options($opts)->placeholder('-- Pilih Kolom Supplier --'),
                            Select::make('mapping_config.category')->label('Kolom Kategori / Golongan')->options($opts)->placeholder('-- Pilih Kolom Golongan --'),
                            Select::make('mapping_config.sub_category')->label('Kolom Sub-Kategori / Sub Gol')->options($opts)->placeholder('-- Pilih Kolom Sub Gol --'),
                        ]),
                        FileUpload::make('mapping_config.sales_files')
                            ->label('File Excel Histori Penjualan 12 Bulan (Bisa Multi-File & Multi-Sheet)')
                            ->disk('local')
                            ->directory('branch-migrations/sales')
                            ->multiple()
                            ->appendFiles()
                            ->reorderable()
                            ->preserveFilenames()
                            ->maxFiles(24)
                            ->live()
                            ->afterStateUpdated(function ($state, callable $set) {
                                $reader = app(BranchMigrationSpreadsheetReader::class);
                                $path = $reader->resolveFilePath($state);
                                if (!$path || !file_exists($path)) return;
                                $det = $reader->detectSalesHeaderAndColumns($reader->readPreviewRows($path, 18));
                                $smap = $det['mapping'];
                                $set('mapping_config.sales_header_row', $det['header_row']);
                                $set('mapping_config.sales_col_barcode', $smap['barcode']);
                                $set('mapping_config.sales_col_sku', $smap['sku']);
                                $set('mapping_config.sales_col_name', $smap['name']);
                                $set('mapping_config.sales_col_qty', $smap['qty']);
                            })
                            ->acceptedFileTypes([
                                'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                                'application/vnd.ms-excel',
                                'text/csv',
                            ])
                            ->helperText('Bisa unggah banyak file bulanan terpisah sekaligus atau bertahap (maks. 24 file), maupun 1 file rekap multi-sheet.'),
                        Grid::make(5)
                            ->visible(fn (callable $get) => !empty($get('mapping_config.sales_files')))
                            ->schema([
                                TextInput::make('mapping_config.sales_header_row')->label('Baris Header Penjualan')->numeric()->default(8)->live(),
                                Select::make('mapping_config.sales_col_barcode')->label('Kolom Barcode Penjualan')->options(fn (callable $get) => BranchMigrationResource::getDetectedSalesColumnOptions($get))->placeholder('-- Pilih --')->live(),
                                Select::make('mapping_config.sales_col_sku')->label('Kolom Kode Brg Penjualan')->options(fn (callable $get) => BranchMigrationResource::getDetectedSalesColumnOptions($get))->placeholder('-- Pilih --')->live(),
                                Select::make('mapping_config.sales_col_name')->label('Kolom Nama Brg Penjualan')->options(fn (callable $get) => BranchMigrationResource::getDetectedSalesColumnOptions($get))->placeholder('-- Opsional --')->live(),
                                Select::make('mapping_config.sales_col_qty')->label('Kolom Qty Terjual')->options(fn (callable $get) => BranchMigrationResource::getDetectedSalesColumnOptions($get))->placeholder('-- Pilih --')->live(),
                            ]),
                        Placeholder::make('preview_sales_mapped_rows')
                            ->label('Daftar File & Pratinjau Pemetaan File Penjualan')
                            ->visible(fn (callable $get) => !empty($get('mapping_config.sales_files')))
                            ->content(fn (callable $get): HtmlString => BranchMigrationResource::renderSalesMappingPreviewHtml($get)),
                        Toggle::make('mapping_config.skip_zero_stock_no_sales')
                            ->label('Otomatis Skip Barang Qty <= 0 Tanpa Penjualan (6 Bulan Non-Seasonal / 12 Bulan Seasonal)')
                            ->default(true),
                    ];
                })
                ->action(function (array $data) {
                    /** @var BranchMigrationImportParserService $parser */
                    $parser = app(BranchMigrationImportParserService::class);
                    $parser->initializeAnalysis($this->record, $data['mapping_config'] ?? []);
                    $this->record->refresh();
                    Notification::make()->title('Pemetaan Diperbarui — Memulai Analisis Ulang')->info()->send();
                }),

            Action::make('execute_migration')
                ->label('Finalisasi & Terapkan ke Cabang')
                ->icon('heroicon-o-check-badge')
                ->color('success')
                ->requiresConfirmation()
                ->modalHeading('Terapkan Data Migrasi ke Master & Cabang')
                ->modalDescription('Pastikan Anda sudah memeriksa tombol "Pemetaan Supplier & Kategori (Produk Baru)" agar tidak ada produk baru yang belum terpetakan ke Supplier atau Kategori standar.')
                ->visible(fn () => $this->record->status === 'READY_FOR_REVIEW')
                ->action(function () {
                    $sql = BranchMigration::bucketSqlExpressions();
                    $unmappedSupCount = $this->record->items()
                        ->whereRaw($sql['new_or_diff'])
                        ->whereNotNull('raw_supplier')
                        ->where('raw_supplier', '!=', '')
                        ->whereNotIn('raw_supplier', ['-', '--', '0', 'PCS', 'PAK', 'PACK', 'BOX', 'DUS', 'KRT', 'LSN', 'LUSIN', 'RTG', 'BTL', 'SCH', 'SCT', 'KG', 'GR', 'ML'])
                        ->whereNull('mapped_supplier_id')
                        ->count();

                    if ($unmappedSupCount > 0) {
                        Notification::make()
                            ->title('Masih Ada Supplier Produk Baru Belum Dipetakan!')
                            ->body("Terdapat {$unmappedSupCount} baris produk baru yang supplier-nya belum terpetakan. Klik tombol kuning 'Pemetaan Supplier & Kategori (Produk Baru)' terlebih dahulu.")
                            ->warning()
                            ->persistent()
                            ->send();
                        return;
                    }

                    $this->record->updateQuietly(['status' => 'EXECUTING', 'processed_count' => 0]);
                    $this->record->refresh();
                    Notification::make()->title('Memulai Eksekusi Migrasi ke Database')->info()->send();
                }),

            Action::make('rollback_migration')
                ->label('Rollback / Batalkan Hasil Eksekusi')
                ->icon('heroicon-o-arrow-uturn-left')
                ->color('danger')
                ->requiresConfirmation()
                ->modalHeading('Rollback Hasil Migrasi & Buka Kunci Sesi?')
                ->modalDescription('Tindakan ini akan membatalkan seluruh perubahan dari sesi ini: menghapus produk baru yang dibuat sesi ini, mengembalikan/menghapus stok cabang ke kondisi sebelum migrasi, mencabut alias multi-barcode sesi ini, lalu membuka kembali sesi ke status READY_FOR_REVIEW agar dapat diubah pemetaannya atau dianalisis ulang dengan aman. Rollback otomatis ditolak apabila cabang sudah memiliki transaksi kasir atau penerimaan barang aktif.')
                ->modalSubmitActionLabel('Ya, Rollback Sesi Ini')
                ->visible(fn () => $this->record->status === 'COMPLETED')
                ->action(function () {
                    try {
                        /** @var BranchMigrationRollbackService $rollbackService */
                        $rollbackService = app(BranchMigrationRollbackService::class);
                        $stats = $rollbackService->rollback($this->record);
                        $this->record->refresh();

                        Notification::make()
                            ->title('Rollback Berhasil — Sesi Dibuka Kembali!')
                            ->body(sprintf(
                                '%d produk baru dihapus, %d stok baru dihapus, %d stok lama dipulihkan, dan %d multi-barcode dicabut. Silakan ubah mapping atau review ulang.',
                                $stats['deleted_products'],
                                $stats['deleted_stocks'],
                                $stats['restored_stocks'],
                                $stats['removed_barcodes']
                            ))
                            ->success()
                            ->persistent()
                            ->send();

                        $this->js('window.location.reload()');
                    } catch (\Throwable $e) {
                        Notification::make()
                            ->title('Rollback Tidak Dapat Dilakukan')
                            ->body($e->getMessage())
                            ->danger()
                            ->persistent()
                            ->send();
                    }
                }),

            Action::make('cancel_migration')
                ->label('Batalkan Sesi')
                ->icon('heroicon-o-x-circle')
                ->color('danger')
                ->requiresConfirmation()
                ->visible(fn () => in_array($this->record->status, ['READY_FOR_REVIEW', 'DRAFT', 'FAILED'], true))
                ->action(function () {
                    $this->record->updateQuietly(['status' => 'CANCELLED']);
                    Notification::make()->title('Sesi Migrasi Dibatalkan')->warning()->send();
                }),
        ];
    }
}
