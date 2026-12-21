<?php

namespace App\Filament\Resources\PurchaseOrders\RelationManagers;

use Filament\Actions\AssociateAction;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\DissociateAction;
use Filament\Actions\DissociateBulkAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class ItemsRelationManager extends RelationManager
{
    protected static string $relationship = 'items';

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Select::make('product_id')
                    ->label('Produk')
                    ->relationship('product', 'name')
                    ->searchable()
                    ->getSearchResultsUsing(function (string $search): \Illuminate\Database\Eloquent\Builder {
                        $escaped = str_replace(['%', '_'], ['\\%', '\\_'], $search);
                        return \App\Models\Product::query()
                            ->where('barcode', 'like', "%{$escaped}%")
                            ->orWhere('sku', 'like', "%{$escaped}%")
                            ->orWhere('name', 'like', "%{$escaped}%")
                            ->orWhere('metadata', 'like', "%{$escaped}%")
                            ->orderByRaw("
                                CASE 
                                    WHEN barcode = ? OR sku = ? THEN 1
                                    WHEN barcode LIKE ? OR sku LIKE ? THEN 2
                                    WHEN barcode LIKE ? OR sku LIKE ? THEN 3
                                    WHEN name LIKE ? THEN 4
                                    ELSE 5
                                END
                            ", [$escaped, $escaped, "{$escaped}%", "{$escaped}%", "%{$escaped}%", "%{$escaped}%", "{$escaped}%"])
                            ->limit(50);
                    })
                    ->required(),
                TextInput::make('quantity_ordered')
                    ->required()
                    ->numeric(),
                TextInput::make('quantity_received')
                    ->required()
                    ->numeric()
                    ->default(0),
                TextInput::make('unit_cost')
                    ->required()
                    ->numeric()
                    ->prefix('Rp'),
                TextInput::make('discount_1')
                    ->label('Diskon 1 (%)')
                    ->numeric()
                    ->default(0),
                TextInput::make('discount_2')
                    ->label('Diskon 2 (%)')
                    ->numeric()
                    ->default(0),
                TextInput::make('discount_3')
                    ->label('Diskon 3 (%)')
                    ->numeric()
                    ->default(0),
                TextInput::make('subtotal')
                    ->required()
                    ->numeric()
                    ->prefix('Rp'),
            ]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('product_id')
            ->columns([
                TextColumn::make('id')
                    ->label('ID')
                    ->searchable(),
                TextColumn::make('product.name')
                    ->label('Produk')
                    ->description(fn (\App\Models\PurchaseOrderItem $record): ?string => $record->is_flagged_rejected
                        ? '⚠️ Ditandai Approver' . ($record->approver_reject_note ? ": {$record->approver_reject_note}" : '')
                        : null)
                    ->color(fn (\App\Models\PurchaseOrderItem $record): ?string => $record->is_flagged_rejected ? 'danger' : null)
                    ->searchable(),
                TextColumn::make('quantity_ordered')
                    ->numeric()
                    ->sortable(),
                TextColumn::make('quantity_received')
                    ->numeric()
                    ->sortable(),
                TextColumn::make('unit_cost')
                    ->label('Harga Satuan')
                    ->money('IDR')
                    ->sortable(),
                TextColumn::make('discount_1')
                    ->label('Disc 1 (%)'),
                TextColumn::make('discount_2')
                    ->label('Disc 2 (%)'),
                TextColumn::make('discount_3')
                    ->label('Disc 3 (%)'),
                TextColumn::make('subtotal')
                    ->label('Subtotal')
                    ->money('IDR')
                    ->sortable(),
                TextColumn::make('created_at')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('updated_at')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                //
            ])
            ->headerActions([
                CreateAction::make(),
                AssociateAction::make(),
            ])
            ->recordActions([
                EditAction::make(),
                DissociateAction::make(),
                DeleteAction::make(),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DissociateBulkAction::make(),
                    DeleteBulkAction::make(),
                ]),
            ]);
    }
}
