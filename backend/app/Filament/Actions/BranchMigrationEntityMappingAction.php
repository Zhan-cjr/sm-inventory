<?php

namespace App\Filament\Actions;

use App\Filament\Resources\BranchMigrations\BranchMigrationResource;
use Filament\Actions\Action;

class BranchMigrationEntityMappingAction
{
    public static function make(callable $getRecord): Action
    {
        return Action::make('map_new_product_entities')
            ->label('Pemetaan Supplier & Kategori (Produk Baru)')
            ->icon('heroicon-o-arrows-right-left')
            ->color('warning')
            ->visible(fn () => !in_array($getRecord()->status, ['COMPLETED', 'EXECUTING'], true))
            ->url(fn () => BranchMigrationResource::getUrl('entity-mapping', ['record' => $getRecord()]));
    }
}
