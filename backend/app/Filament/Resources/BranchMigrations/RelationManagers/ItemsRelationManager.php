<?php

namespace App\Filament\Resources\BranchMigrations\RelationManagers;

use App\Models\BranchMigration;
use App\Models\BranchMigrationItem;
use App\Models\Product;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

class ItemsRelationManager extends RelationManager
{
    protected static string $relationship = 'items';

    protected static ?string $title = 'Tabel Rekonsiliasi Produk Cabang vs Master Global';

    /**
     * Determine which logical bucket a record currently belongs to.
     */
    protected function resolveBucket(BranchMigrationItem $record): string
    {
        if ($record->user_action === 'SKIP' || ($record->user_action === 'AUTO' && $record->suggested_action === 'SKIP')) {
            return 'SKIP';
        }
        if ($record->is_reviewed) {
            if (in_array($record->user_action, ['MERGE_AS_ALIAS', 'UPDATE_STOCK'], true)) {
                return 'SAME';
            }
            if ($record->user_action === 'CREATE_NEW') {
                return 'NEW';
            }
        }
        if (in_array($record->match_type, ['EXACT_BARCODE', 'EXACT_NAME'], true)) {
            return 'SAME';
        }
        if ($record->match_type === 'NEW_PRODUCT') {
            return 'NEW';
        }
        return 'PENDING';
    }

    protected function syncAndNotify(string $title, string $type = 'success'): void
    {
        /** @var BranchMigration $owner */
        $owner = $this->getOwnerRecord();
        $owner->updateCounters();
        unset($this->cachedTabs);
        $this->dispatch('migration-counters-updated');

        $notif = Notification::make()->title($title);
        match ($type) {
            'warning' => $notif->warning(),
            'info' => $notif->info(),
            default => $notif->success(),
        };
        $notif->send();
    }

    public function getTabs(): array
    {
        /** @var BranchMigration $owner */
        $owner = $this->getOwnerRecord();
        $sql = BranchMigration::bucketSqlExpressions();
        $counts = $owner->getBucketCounts();

        return [
            'same' => Tab::make('1. Cocok / Dianggap Sama')
                ->badge((int) ($counts->same_count ?? 0))
                ->badgeColor('success')
                ->modifyQueryUsing(fn (Builder $query) => $query->whereRaw($sql['same'])),

            'similarity' => Tab::make('2. Mirip Nama')
                ->badge((int) ($counts->similarity_pending_count ?? 0))
                ->badgeColor('info')
                ->modifyQueryUsing(fn (Builder $query) => $query->whereRaw($sql['similarity_pending'])),

            'collision' => Tab::make('3. Konflik Barcode')
                ->badge((int) ($counts->collision_pending_count ?? 0))
                ->badgeColor('danger')
                ->modifyQueryUsing(fn (Builder $query) => $query->whereRaw($sql['collision_pending'])),

            'new_product' => Tab::make('4. Produk Baru / Beda')
                ->badge((int) ($counts->new_or_diff_count ?? 0))
                ->badgeColor('warning')
                ->modifyQueryUsing(fn (Builder $query) => $query->whereRaw($sql['new_or_diff'])),

            'skipped' => Tab::make('5. Skip Produk')
                ->badge((int) ($counts->skipped_count ?? 0))
                ->badgeColor('gray')
                ->modifyQueryUsing(fn (Builder $query) => $query->whereRaw($sql['skip'])),

            'reviewed' => Tab::make('Sudah Direview')
                ->badge((int) ($counts->reviewed_count ?? 0))
                ->badgeColor('primary')
                ->modifyQueryUsing(fn (Builder $query) => $query->where('is_reviewed', true)),
        ];
    }

    public function getDefaultActiveTab(): string | int | null
    {
        return 'similarity';
    }

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(
                \Illuminate\Support\Facades\Schema::hasColumn('branch_migration_items', 'mapped_supplier_division_id')
                    ? ['matchedProduct', 'mappedSupplier', 'mappedCategory', 'mappedSupplierDivision']
                    : ['matchedProduct', 'mappedSupplier', 'mappedCategory']
            ))
            ->columns([
                TextColumn::make('row_index')->label('#')->sortable()->width('50px'),
                TextColumn::make('raw_barcode')
                    ->label('Barcode Cabang')
                    ->searchable()
                    ->copyable()
                    ->placeholder('-')
                    ->description(fn (BranchMigrationItem $record): string => trim(($record->raw_category ?: '-') . ' • ' . ($record->raw_supplier ?: '-'))),
                TextColumn::make('raw_name')
                    ->label('Nama Barang Cabang')
                    ->searchable()
                    ->weight('bold')
                    ->wrap()
                    ->description(fn (BranchMigrationItem $record): ?string => $record->notes ? mb_substr($record->notes, 0, 115) : null),
                TextColumn::make('raw_selling_price')
                    ->label('Harga Cabang')
                    ->money('IDR', locale: 'id')
                    ->sortable()
                    ->description(function (BranchMigrationItem $record): string {
                        $hpp = (float) $record->raw_cost_price;
                        $hppTax = (float) ($record->raw_cost_price_tax ?? 0) > 0 ? (float) $record->raw_cost_price_tax : $hpp;
                        $isPpn = (bool) ($record->is_taxable ?? ($hpp > 0 && $hppTax > 0 && abs($hppTax - $hpp) >= 0.01));
                        if ($isPpn) {
                            return 'HPP: Rp ' . number_format($hpp, 0, ',', '.') . ' • +PPN: Rp ' . number_format($hppTax, 0, ',', '.') . ' (PPN)';
                        }
                        return 'HPP: Rp ' . number_format($hpp, 0, ',', '.') . ' (Non-PPN)';
                    }),
                TextColumn::make('raw_stock_qty')
                    ->label('Stok Cabang')
                    ->numeric(decimalPlaces: 0)
                    ->sortable()
                    ->suffix(fn (BranchMigrationItem $record): string => ' ' . ($record->raw_uom ?: 'PCS')),
                TextColumn::make('match_type')
                    ->label('Klasifikasi Awal')
                    ->badge()
                    ->color(fn (string $state): string => match ($state) {
                        'EXACT_BARCODE', 'EXACT_NAME' => 'success',
                        'SIMILARITY' => 'info',
                        'COLLISION' => 'danger',
                        'NEW_PRODUCT' => 'warning',
                        default => 'gray',
                    })
                    ->formatStateUsing(fn (string $state, BranchMigrationItem $record): string => match ($state) {
                        'EXACT_BARCODE' => 'Cocok Barcode (100%)',
                        'EXACT_NAME' => 'Cocok Nama (100%)',
                        'SIMILARITY' => 'Mirip (' . number_format((float) $record->match_score, 0) . '%)',
                        'COLLISION' => 'Konflik Barcode',
                        'NEW_PRODUCT' => 'Produk Baru',
                        default => $state,
                    }),
                TextColumn::make('matchedProduct.name')
                    ->label('Target Master / Pemetaan Baru')
                    ->state(function (BranchMigrationItem $record): string {
                        if ($this->resolveBucket($record) === 'NEW' || !$record->matchedProduct) {
                            $supName = $record->mappedSupplier?->name;
                            $divName = $record->mapped_supplier_division_id ? $record->mappedSupplierDivision?->name : null;
                            return $supName ? '🆕 ' . $supName . ($divName ? " (@{$divName})" : '') : '⚠️ Supplier Belum Dipetakan';
                        }
                        return $record->matchedProduct->name;
                    })
                    ->wrap()
                    ->description(function (BranchMigrationItem $record): ?string {
                        if ($this->resolveBucket($record) === 'NEW' || !$record->matchedProduct) {
                            $catName = $record->mappedCategory?->name ?: '⚠️ Tanpa Kategori';
                            $subCat = $record->mapped_sub_category ?: ($record->raw_sub_category ?? null);
                            return "Kategori: {$catName}" . ($subCat ? " › {$subCat}" : '');
                        }
                        $gBc = $record->matchedProduct->barcode ?: $record->matchedProduct->sku;
                        $gPrice = number_format((float) $record->matchedProduct->selling_price, 0, ',', '.');
                        return "Global [{$gBc}] • Harga: Rp {$gPrice}";
                    }),
                TextColumn::make('effective_action')
                    ->label('Status & Keputusan')
                    ->state(fn (BranchMigrationItem $record): string => $record->user_action !== 'AUTO' ? $record->user_action : $record->suggested_action)
                    ->badge()
                    ->color(fn (string $state): string => match ($state) {
                        'UPDATE_STOCK', 'MERGE_AS_ALIAS' => 'success',
                        'CREATE_NEW' => 'warning',
                        'SKIP' => 'gray',
                        default => 'danger',
                    })
                    ->formatStateUsing(fn (string $state, BranchMigrationItem $record): string => ($record->is_reviewed ? '✓ Direview: ' : '') . match ($state) {
                        'UPDATE_STOCK' => 'Sama (Update Stok)',
                        'MERGE_AS_ALIAS' => 'Sama (Gabung + Multi-Barcode)',
                        'CREATE_NEW' => 'Beda (Buat Master Baru)',
                        'SKIP' => 'Skip Produk',
                        default => $state,
                    }),
                IconColumn::make('is_executed')
                    ->label('Eksekusi')
                    ->boolean()
                    ->trueIcon('heroicon-o-check-circle')
                    ->falseIcon('heroicon-o-clock'),
            ])
            ->filters([])
            ->recordActions([
                Action::make('mark_as_same')
                    ->label('Anggap Sama')
                    ->icon('heroicon-o-check-circle')
                    ->color('success')
                    ->button()
                    ->size('xs')
                    ->visible(fn (BranchMigrationItem $record) => !$record->is_executed && $record->matched_product_id !== null && $this->resolveBucket($record) !== 'SAME')
                    ->action(function (BranchMigrationItem $record) {
                        $record->updateQuietly(['user_action' => 'MERGE_AS_ALIAS', 'is_reviewed' => true]);
                        $this->syncAndNotify('Dipindahkan ke Tab 1. Cocok / Dianggap Sama (Multi-Barcode)');
                    }),
                Action::make('mark_as_different')
                    ->label('Beda (Buat Baru)')
                    ->icon('heroicon-o-plus-circle')
                    ->color('warning')
                    ->button()
                    ->size('xs')
                    ->visible(fn (BranchMigrationItem $record) => !$record->is_executed && $this->resolveBucket($record) !== 'NEW')
                    ->action(function (BranchMigrationItem $record) {
                        $record->updateQuietly(['user_action' => 'CREATE_NEW', 'is_reviewed' => true]);
                        $this->syncAndNotify('Dipindahkan ke Tab 4. Produk Baru / Beda', 'warning');
                    }),
                Action::make('choose_global_manual')
                    ->label('Pilih Global')
                    ->icon('heroicon-o-magnifying-glass')
                    ->color('gray')
                    ->visible(fn (BranchMigrationItem $record) => !$record->is_executed)
                    ->form([
                        Select::make('matched_product_id')
                            ->label('Cari & Pilih Produk Master Global')
                            ->searchable()
                            ->getSearchResultsUsing(fn (string $search): array => Product::where('name', 'like', "%{$search}%")
                                ->orWhere('barcode', 'like', "%{$search}%")
                                ->limit(30)
                                ->get()
                                ->mapWithKeys(fn (Product $p) => [$p->id => "[{$p->barcode}] {$p->name} — Rp " . number_format((float) $p->selling_price, 0, ',', '.')])
                                ->toArray())
                            ->required(),
                    ])
                    ->action(function (BranchMigrationItem $record, array $data) {
                        $record->updateQuietly([
                            'matched_product_id' => $data['matched_product_id'],
                            'user_action' => 'MERGE_AS_ALIAS',
                            'is_reviewed' => true,
                        ]);
                        $this->syncAndNotify('Ditautkan & dipindahkan ke Tab 1. Cocok / Dianggap Sama');
                    }),
                Action::make('mark_as_skip')
                    ->label('Skip')
                    ->icon('heroicon-o-no-symbol')
                    ->color('gray')
                    ->visible(fn (BranchMigrationItem $record) => !$record->is_executed && $this->resolveBucket($record) !== 'SKIP')
                    ->action(function (BranchMigrationItem $record) {
                        $record->updateQuietly(['user_action' => 'SKIP', 'is_reviewed' => true]);
                        $this->syncAndNotify('Dipindahkan ke Tab 5. Skip Produk', 'info');
                    }),
            ])
            ->toolbarActions([
                BulkAction::make('bulk_merge_alias')
                    ->label('Anggap Sama (Pindah ke Tab 1)')
                    ->icon('heroicon-o-check-circle')
                    ->color('success')
                    ->visible(fn () => !in_array($this->getOwnerRecord()->status, ['COMPLETED', 'EXECUTING'], true))
                    ->action(function (Collection $records) {
                        $records->each(fn (BranchMigrationItem $record) => (!$record->is_executed && $record->matched_product_id) ? $record->updateQuietly(['user_action' => 'MERGE_AS_ALIAS', 'is_reviewed' => true]) : null);
                        $this->syncAndNotify('Item terpilih dipindahkan ke Tab 1. Cocok / Dianggap Sama');
                    }),
                BulkAction::make('bulk_mark_new')
                    ->label('Anggap Beda / Baru (Pindah ke Tab 4)')
                    ->icon('heroicon-o-plus-circle')
                    ->color('warning')
                    ->visible(fn () => !in_array($this->getOwnerRecord()->status, ['COMPLETED', 'EXECUTING'], true))
                    ->action(function (Collection $records) {
                        $records->each(fn (BranchMigrationItem $record) => !$record->is_executed ? $record->updateQuietly(['user_action' => 'CREATE_NEW', 'is_reviewed' => true]) : null);
                        $this->syncAndNotify('Item terpilih dipindahkan ke Tab 4. Produk Baru / Beda', 'warning');
                    }),
                BulkAction::make('bulk_skip')
                    ->label('Skip Terpilih (Pindah ke Tab 5)')
                    ->icon('heroicon-o-no-symbol')
                    ->color('gray')
                    ->visible(fn () => !in_array($this->getOwnerRecord()->status, ['COMPLETED', 'EXECUTING'], true))
                    ->action(function (Collection $records) {
                        $records->each(fn (BranchMigrationItem $record) => !$record->is_executed ? $record->updateQuietly(['user_action' => 'SKIP', 'is_reviewed' => true]) : null);
                        $this->syncAndNotify('Item terpilih dipindahkan ke Tab 5. Skip Produk', 'info');
                    }),
            ])
            ->defaultPaginationPageOption(25)
            ->defaultSort('row_index', 'asc');
    }
}
