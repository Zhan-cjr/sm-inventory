<?php

namespace App\Filament\Resources\ProductMerges;

use App\Filament\Resources\ProductMerges\Pages\CreateProductMerge;
use App\Filament\Resources\ProductMerges\Pages\EditProductMerge;
use App\Filament\Resources\ProductMerges\Pages\ListProductMerges;
use App\Filament\Resources\ProductMerges\Pages\ViewProductMerge;
use App\Models\ProductMerge;
use BackedEnum;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class ProductMergeResource extends Resource
{
    protected static ?string $model = ProductMerge::class;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-arrows-right-left';

    protected static \UnitEnum|string|null $navigationGroup = 'PERSEDIAAN';

    protected static ?int $navigationSort = 16;

    protected static ?string $slug = 'penggabungan-produk';

    protected static ?string $navigationLabel = 'Penggabungan Produk';

    protected static ?string $modelLabel = 'Penggabungan Produk';

    protected static ?string $pluralModelLabel = 'Penggabungan Produk';

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('merge_number')
                    ->label('No Dokumen')
                    ->searchable()
                    ->sortable()
                    ->weight('bold'),
                TextColumn::make('merge_date')
                    ->label('Tanggal')
                    ->date('d M Y')
                    ->sortable(),
                TextColumn::make('items_count')
                    ->label('Jumlah Baris')
                    ->counts('items')
                    ->alignCenter(),
                TextColumn::make('items_sum_total_qty_moved')
                    ->label('Total Qty Dipindah')
                    ->sum('items', 'total_qty_moved')
                    ->numeric(decimalPlaces: 0)
                    ->alignRight(),
                TextColumn::make('status')
                    ->label('Status')
                    ->badge()
                    ->color(fn (string $state): string => match ($state) {
                        'COMPLETED' => 'success',
                        'DRAFT' => 'warning',
                        default => 'gray',
                    })
                    ->formatStateUsing(fn (string $state): string => $state === 'COMPLETED' ? 'Selesai' : 'Draft'),
                TextColumn::make('creator.name')
                    ->label('Dibuat Oleh')
                    ->placeholder('-'),
                TextColumn::make('notes')
                    ->label('Catatan')
                    ->limit(40)
                    ->placeholder('-'),
            ])
            ->defaultSort('created_at', 'desc')
            ->actions([
                ViewAction::make()->label('Lihat'),
                EditAction::make()
                    ->label('Ubah')
                    ->visible(fn (ProductMerge $record): bool => $record->status === 'DRAFT'),
                DeleteAction::make()
                    ->label('Hapus')
                    ->visible(fn (ProductMerge $record): bool => $record->status === 'DRAFT'),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListProductMerges::route('/'),
            'create' => CreateProductMerge::route('/create'),
            'view' => ViewProductMerge::route('/{record}'),
            'edit' => EditProductMerge::route('/{record}/edit'),
        ];
    }
}
