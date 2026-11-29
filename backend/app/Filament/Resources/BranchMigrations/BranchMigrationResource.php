<?php

namespace App\Filament\Resources\BranchMigrations;

use App\Filament\Resources\BranchMigrations\Pages\CreateBranchMigration;
use App\Filament\Resources\BranchMigrations\Pages\ListBranchMigrations;
use App\Filament\Resources\BranchMigrations\Pages\MapEntitiesBranchMigration;
use App\Filament\Resources\BranchMigrations\Pages\ViewBranchMigration;
use App\Filament\Resources\BranchMigrations\RelationManagers\ItemsRelationManager;
use App\Models\Branch;
use App\Models\BranchMigration;
use App\Models\Organization;
use App\Services\BranchMigrationSpreadsheetReader;
use Filament\Actions\DeleteAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\HtmlString;

class BranchMigrationResource extends Resource
{
    protected static ?string $model = BranchMigration::class;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-arrow-path-rounded-square';

    protected static \UnitEnum|string|null $navigationGroup = 'PERSEDIAAN';

    protected static ?int $navigationSort = 15;

    protected static ?string $navigationLabel = 'Migrasi Cabang Baru';

    protected static ?string $modelLabel = 'Sesi Migrasi Cabang';

    protected static ?string $pluralModelLabel = 'Migrasi Cabang';

    public static function canViewAny(): bool
    {
        $user = Auth::user();
        if (!$user) return false;
        if ($user->hasRole(['superadmin', 'super_admin', 'super-admin'])) return true;
        return $user->can('ViewAny:BranchMigration') || $user->can('view_any_branch::migration');
    }

    public static function canCreate(): bool
    {
        $user = Auth::user();
        if (!$user) return false;
        if ($user->hasRole(['superadmin', 'super_admin', 'super-admin'])) return true;
        return $user->can('Create:BranchMigration') || $user->can('create_branch::migration');
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('1. Informasi Sesi & Unggah File Excel')
                ->description('Pilih cabang sasaran dan unggah file Excel/CSV data barang dari sistem lama. Sistem akan membaca daftar kolom secara otomatis.')
                ->columns(2)
                ->schema([
                    Select::make('organization_id')
                        ->label('Organisasi')
                        ->options(Organization::pluck('name', 'id'))
                        ->default(fn () => Auth::user()?->organization_id ?? Organization::first()?->id)
                        ->required()
                        ->searchable(),
                    Select::make('branch_id')
                        ->label('Cabang Sasaran Migrasi')
                        ->options(Branch::withoutGlobalScope('non_legacy')->pluck('name', 'id'))
                        ->required()
                        ->searchable()
                        ->preload(),
                    TextInput::make('file_name')
                        ->label('Judul / Catatan Sesi')
                        ->placeholder('Contoh: Migrasi Data Toko Warkon Nov 2026')
                        ->required()
                        ->columnSpan(2),
                    FileUpload::make('file_path')
                        ->label('File Excel / CSV Data Barang Cabang Lama')
                        ->disk('local')
                        ->directory('branch-migrations')
                        ->acceptedFileTypes([
                            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                            'application/vnd.ms-excel',
                            'text/csv',
                        ])
                        ->required()
                        ->live()
                        ->afterStateUpdated(function ($state, callable $set, callable $get) {
                            $reader = app(BranchMigrationSpreadsheetReader::class);
                            $path = $reader->resolveFilePath($state);
                            if (!$path || !file_exists($path)) {
                                return;
                            }
                            $previewRows = $reader->readPreviewRows($path, 12);
                            if (empty($previewRows)) {
                                return;
                            }
                            $detected = $reader->detectHeaderAndColumns($previewRows);
                            $map = $detected['mapping'];
                            $set('mapping_config.header_row', $detected['header_row']);
                            $set('mapping_config.barcode', $map['barcode']);
                            $set('mapping_config.sku', $map['sku']);
                            $set('mapping_config.name', $map['name']);
                            $set('mapping_config.uom', $map['uom']);
                            $set('mapping_config.cost', $map['cost']);
                            $set('mapping_config.cost_tax', $map['cost_tax']);
                            $set('mapping_config.stock', $map['stock']);
                            $set('mapping_config.price', $map['price']);
                            $set('mapping_config.supplier', $map['supplier']);
                            $set('mapping_config.category', $map['category']);
                            $set('mapping_config.sub_category', $map['sub_category']);

                            if (blank($get('file_name'))) {
                                $set('file_name', 'Migrasi ' . pathinfo($path, PATHINFO_FILENAME));
                            }
                        })
                        ->columnSpan(2)
                        ->helperText('Setelah file terunggah, periksa dan sesuaikan Pemetaan Kolom di bawah sebelum memulai analisis.'),
                    FileUpload::make('mapping_config.sales_files')
                        ->label('File Excel Histori Penjualan 12 Bulan (Bisa Multi-File & Multi-Sheet — Opsional)')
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
                            $preview = $reader->readPreviewRows($path, 18);
                            if (empty($preview)) return;
                            $det = $reader->detectSalesHeaderAndColumns($preview);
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
                        ->columnSpan(2)
                        ->helperText('Bisa pilih atau drag banyak file sekaligus (misalnya 12 file bulanan terpisah seperti di Migrasi Histori Penjualan, atau 1 file rekap multi-sheet). File tambahan dapat dipilih bertahap tanpa menimpa file sebelumnya.'),
                    Toggle::make('mapping_config.skip_zero_stock_no_sales')
                        ->label('Otomatis Skip Barang Qty <= 0 Tanpa Penjualan (6 Bulan Non-Seasonal / 12 Bulan Seasonal)')
                        ->default(true)
                        ->columnSpan(2),
                ]),

            Section::make('2. Pemetaan Kolom Excel Data Barang & Pratinjau')
                ->description('Pastikan setiap atribut menunjuk ke kolom Excel yang tepat agar Nama Barang, Supplier, Stok, dan Harga tidak tertukar.')
                ->schema([
                    Grid::make(3)->schema([
                        TextInput::make('mapping_config.header_row')->label('Baris Header Tabel')->numeric()->default(1)->minValue(1)->maxValue(20)->live()->required(),
                        Select::make('mapping_config.barcode')->label('Kolom Barcode Utama')->options(fn (callable $get) => static::getDetectedColumnOptions($get))->placeholder('-- Pilih Kolom Barcode --')->live(),
                        Select::make('mapping_config.sku')->label('Kolom Kode Barang / PLU Lama')->options(fn (callable $get) => static::getDetectedColumnOptions($get))->placeholder('-- Opsional (Fallback Barcode) --')->live(),
                        Select::make('mapping_config.name')->label('Kolom Nama Barang (Wajib)')->options(fn (callable $get) => static::getDetectedColumnOptions($get))->required()->live(),
                        Select::make('mapping_config.cost')->label('Kolom Harga Beli / HPP')->options(fn (callable $get) => static::getDetectedColumnOptions($get))->placeholder('-- Pilih Kolom HPP --')->live(),
                        Select::make('mapping_config.cost_tax')->label('Kolom HPP + PPN')->options(fn (callable $get) => static::getDetectedColumnOptions($get))->placeholder('-- Opsional (Beda = Kena PPN) --')->live(),
                        Select::make('mapping_config.price')->label('Kolom Harga Jual Cabang')->options(fn (callable $get) => static::getDetectedColumnOptions($get))->required()->live(),
                        Select::make('mapping_config.stock')->label('Kolom Stok Akhir (Qty / QOH)')->options(fn (callable $get) => static::getDetectedColumnOptions($get))->required()->live(),
                        Select::make('mapping_config.uom')->label('Kolom Satuan (UOM)')->options(fn (callable $get) => static::getDetectedColumnOptions($get))->placeholder('-- Default: PCS --')->live(),
                        Select::make('mapping_config.supplier')->label('Kolom Supplier / Pemasok')->options(fn (callable $get) => static::getDetectedColumnOptions($get))->placeholder('-- Pilih Kolom Supplier --')->live(),
                        Select::make('mapping_config.category')->label('Kolom Kategori / Golongan')->options(fn (callable $get) => static::getDetectedColumnOptions($get))->placeholder('-- Pilih Kolom Golongan --')->live(),
                        Select::make('mapping_config.sub_category')->label('Kolom Sub-Kategori / Sub Gol')->options(fn (callable $get) => static::getDetectedColumnOptions($get))->placeholder('-- Pilih Kolom Sub Gol --')->live(),
                    ]),

                    Placeholder::make('preview_mapped_rows')
                        ->label('Pratinjau Hasil Pemetaan Data Barang (3 Baris Pertama)')
                        ->content(fn (callable $get): HtmlString => static::renderMappingPreviewHtml($get))
                        ->columnSpanFull(),
                ]),

            Section::make('3. Pemetaan Kolom File Excel Histori Penjualan & Pratinjau')
                ->description('Sesuaikan baris header dan kolom untuk file Excel Riwayat Penjualan (muncul saat file penjualan diunggah).')
                ->visible(fn (callable $get) => !empty($get('mapping_config.sales_files')))
                ->schema([
                    Grid::make(5)->schema([
                        TextInput::make('mapping_config.sales_header_row')->label('Baris Header Penjualan')->numeric()->default(8)->minValue(1)->maxValue(30)->live(),
                        Select::make('mapping_config.sales_col_barcode')->label('Kolom Barcode')->options(fn (callable $get) => static::getDetectedSalesColumnOptions($get))->placeholder('-- Pilih Kolom Barcode --')->live(),
                        Select::make('mapping_config.sales_col_sku')->label('Kolom Kode Brg / SKU')->options(fn (callable $get) => static::getDetectedSalesColumnOptions($get))->placeholder('-- Pilih Kolom Kode Brg --')->live(),
                        Select::make('mapping_config.sales_col_name')->label('Kolom Nama Barang')->options(fn (callable $get) => static::getDetectedSalesColumnOptions($get))->placeholder('-- Opsional --')->live(),
                        Select::make('mapping_config.sales_col_qty')->label('Kolom Qty Terjual (Wajib)')->options(fn (callable $get) => static::getDetectedSalesColumnOptions($get))->placeholder('-- Pilih Kolom Qty --')->live(),
                    ]),
                    Placeholder::make('preview_sales_mapped_rows')
                        ->label('Pratinjau Hasil Pemetaan File Penjualan (3 Baris Pertama)')
                        ->content(fn (callable $get): HtmlString => static::renderSalesMappingPreviewHtml($get))
                        ->columnSpanFull(),
                ]),
        ]);
    }

    public static function getDetectedSalesColumnOptions(callable $get): array
    {
        $reader = app(BranchMigrationSpreadsheetReader::class);
        $path = $reader->resolveFilePath($get('mapping_config.sales_files'));
        if (!$path || !file_exists($path)) {
            $fallback = [];
            for ($i = 0; $i < 12; $i++) $fallback[$i] = 'Kolom ' . $reader->columnLetterFromIndex($i);
            return $fallback;
        }
        $headerRow = (int) ($get('mapping_config.sales_header_row') ?: 0);
        $preview = $reader->readPreviewRows($path, max(20, $headerRow + 5));
        return $reader->detectSalesHeaderAndColumns($preview, $headerRow > 0 ? $headerRow : null)['column_options'];
    }

    public static function renderSalesMappingPreviewHtml(callable $get): HtmlString
    {
        $reader = app(BranchMigrationSpreadsheetReader::class);
        $allFiles = $reader->resolveAllFiles($get('mapping_config.sales_files'));
        if (empty($allFiles)) {
            return new HtmlString('<div style="color:#64748b;font-size:0.82rem;">Unggah satu atau beberapa file Excel penjualan untuk melihat daftar berkas dan pratinjau pemetaan kolomnya.</div>');
        }

        $fileBadges = '';
        foreach ($allFiles as $f) {
            $safeName = e($f['name']);
            $fileBadges .= "<span style='display:inline-flex;align-items:center;padding:2px 8px;border-radius:9999px;background:#e0f2fe;color:#0369a1;font-size:0.74rem;font-weight:600;border:1px solid #bae6fd;'>📄 {$safeName}</span>";
        }
        $filesBanner = "<div style='margin-bottom:0.55rem;display:flex;flex-wrap:wrap;gap:0.35rem;align-items:center;'><span style='font-size:0.78rem;font-weight:700;color:#0f172a;'>📂 " . count($allFiles) . " File Penjualan Siap Diproses:</span>{$fileBadges}</div>";

        $path = $allFiles[0]['path'];
        $firstFileName = e($allFiles[0]['name']);
        $preview = $reader->readPreviewRows($path, 22);
        $headerRowIdx = max(0, ((int) ($get('mapping_config.sales_header_row') ?: 8)) - 1);
        $sampleRows = array_slice(array_values(array_filter(
            array_slice($preview, $headerRowIdx + 1, 8),
            fn (array $r) => count(array_filter($r, fn ($v) => trim((string) $v) !== '')) > 0
        )), 0, 3);

        if (empty($sampleRows)) {
            return new HtmlString($filesBanner . '<div style="color:#ef4444;font-size:0.82rem;">Tidak ada baris data setelah baris header #' . ($headerRowIdx + 1) . ' pada berkas ' . $firstFileName . '. Sesuaikan angka Baris Header Penjualan.</div>');
        }

        $cols = [
            'Barcode' => $get('mapping_config.sales_col_barcode'),
            'Kode Brg / SKU' => $get('mapping_config.sales_col_sku'),
            'Nama Barang' => $get('mapping_config.sales_col_name'),
            'Qty Terjual' => $get('mapping_config.sales_col_qty'),
        ];

        $html = $filesBanner . '<div style="overflow-x:auto;border:1px solid #cbd5e1;border-radius:0.5rem;"><table style="width:100%;border-collapse:collapse;font-size:0.8rem;"><thead><tr style="background:#0f172a;color:#fff;text-align:left;">';
        foreach ($cols as $label => $colIdx) {
            $letter = ($colIdx !== null && $colIdx !== '') ? ' (' . $reader->columnLetterFromIndex((int) $colIdx) . ')' : ' (-)';
            $html .= "<th style='padding:6px 10px;border-right:1px solid #334155;'>{$label}{$letter}</th>";
        }
        $html .= '</tr></thead><tbody>';
        foreach ($sampleRows as $r) {
            $html .= '<tr style="border-top:1px solid #e2e8f0;">';
            foreach ($cols as $colIdx) {
                $val = ($colIdx !== null && $colIdx !== '' && isset($r[(int) $colIdx])) ? e((string) $r[(int) $colIdx]) : '<span style="color:#94a3b8;">-</span>';
                $html .= "<td style='padding:6px 10px;border-right:1px solid #e2e8f0;'>{$val}</td>";
            }
            $html .= '</tr>';
        }
        $html .= '</tbody></table></div>';
        return new HtmlString($html);
    }

    public static function getDetectedColumnOptions(callable $get): array
    {
        $reader = app(BranchMigrationSpreadsheetReader::class);
        $path = $reader->resolveFilePath($get('file_path'));
        if (!$path || !file_exists($path)) {
            $fallback = [];
            for ($i = 0; $i < 15; $i++) {
                $fallback[$i] = 'Kolom ' . $reader->columnLetterFromIndex($i);
            }
            return $fallback;
        }

        $headerRow = (int) ($get('mapping_config.header_row') ?: 0);
        $preview = $reader->readPreviewRows($path, max(15, $headerRow + 5));
        $detected = $reader->detectHeaderAndColumns($preview, $headerRow > 0 ? $headerRow : null);
        return $detected['column_options'];
    }

    protected static function renderMappingPreviewHtml(callable $get): HtmlString
    {
        $reader = app(BranchMigrationSpreadsheetReader::class);
        $path = $reader->resolveFilePath($get('file_path'));
        if (!$path || !file_exists($path)) {
            return new HtmlString('<div style="padding:0.75rem;border:1px dashed #94a3b8;border-radius:0.5rem;color:#64748b;font-size:0.85rem;">Unggah file Excel terlebih dahulu untuk melihat pratinjau pemetaan kolom secara langsung.</div>');
        }

        $preview = $reader->readPreviewRows($path, 12);
        $headerRowIdx = max(0, ((int) ($get('mapping_config.header_row') ?: 1)) - 1);
        $sampleRows = array_slice($preview, $headerRowIdx + 1, 3);

        if (empty($sampleRows)) {
            return new HtmlString('<div style="color:#ef4444;font-size:0.85rem;">Tidak ada baris data ditemukan setelah baris header.</div>');
        }

        $cols = [
            'Barcode' => $get('mapping_config.barcode'),
            'Kd Brg' => $get('mapping_config.sku'),
            'Nama Barang' => $get('mapping_config.name'),
            'Satuan' => $get('mapping_config.uom'),
            'HPP (Beli)' => $get('mapping_config.cost'),
            'HPP + PPN' => $get('mapping_config.cost_tax'),
            'Stok (Qty)' => $get('mapping_config.stock'),
            'Harga Jual' => $get('mapping_config.price'),
            'Supplier' => $get('mapping_config.supplier'),
            'Golongan' => $get('mapping_config.category'),
            'Sub Gol' => $get('mapping_config.sub_category'),
        ];

        $html = '<div style="overflow-x:auto;border:1px solid #cbd5e1;border-radius:0.5rem;"><table style="width:100%;border-collapse:collapse;font-size:0.8rem;">';
        $html .= '<thead><tr style="background:#1e293b;color:#fff;text-align:left;">';
        foreach ($cols as $label => $colIdx) {
            $letter = ($colIdx !== null && $colIdx !== '') ? ' (' . $reader->columnLetterFromIndex((int) $colIdx) . ')' : ' (-)';
            $html .= "<th style='padding:6px 10px;border-right:1px solid #334155;'>{$label}{$letter}</th>";
        }
        $html .= '</tr></thead><tbody>';

        foreach ($sampleRows as $r) {
            $html .= '<tr style="border-top:1px solid #e2e8f0;">';
            foreach ($cols as $colIdx) {
                $val = ($colIdx !== null && $colIdx !== '' && isset($r[(int) $colIdx])) ? e((string) $r[(int) $colIdx]) : '<span style="color:#94a3b8;">-</span>';
                $html .= "<td style='padding:6px 10px;border-right:1px solid #e2e8f0;'>{$val}</td>";
            }
            $html .= '</tr>';
        }
        $html .= '</tbody></table></div>';

        return new HtmlString($html);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->components([
            Placeholder::make('progress_dashboard')
                ->hiddenLabel()
                ->content(fn (BranchMigration $record) => view('filament.pages.branch-migration-progress', ['record' => $record]))
                ->columnSpanFull(),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('created_at')->label('Tanggal Sesi')->dateTime('d M Y, H:i')->sortable(),
                TextColumn::make('branch.name')->label('Cabang Sasaran')->searchable()->sortable(),
                TextColumn::make('file_name')->label('Sesi / File')->searchable()->limit(30),
                TextColumn::make('total_rows')->label('Total Baris')->numeric()->sortable(),
                TextColumn::make('matched_exact_count')->label('Cocok Barcode')->color('success')->numeric(),
                TextColumn::make('matched_similarity_count')->label('Mirip Nama & Harga')->color('info')->numeric(),
                TextColumn::make('collision_count')->label('Konflik')->color('danger')->numeric(),
                TextColumn::make('new_product_count')->label('Master Baru')->color('warning')->numeric(),
                TextColumn::make('status')->label('Status')->badge()->color(fn (string $state): string => match ($state) {
                    'COMPLETED' => 'success',
                    'READY_FOR_REVIEW' => 'info',
                    'ANALYZING', 'EXECUTING' => 'warning',
                    'FAILED' => 'danger',
                    default => 'gray',
                }),
            ])
            ->recordActions([
                ViewAction::make()->label('Buka Sesi')->button()->color('info')->size('xs'),
                DeleteAction::make()
                    ->label('Hapus')
                    ->size('xs')
                    ->visible(fn (BranchMigration $record): bool => !in_array($record->status, ['COMPLETED', 'EXECUTING'], true)),
            ])
            ->defaultSort('created_at', 'desc');
    }

    public static function getRelations(): array
    {
        return [ItemsRelationManager::class];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListBranchMigrations::route('/'),
            'create' => CreateBranchMigration::route('/create'),
            'view' => ViewBranchMigration::route('/{record}'),
            'entity-mapping' => MapEntitiesBranchMigration::route('/{record}/entity-mapping'),
        ];
    }
}
