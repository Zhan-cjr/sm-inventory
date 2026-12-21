<?php

namespace App\Filament\Resources\ProductMerges\Pages;

use App\Filament\Resources\ProductMerges\ProductMergeResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListProductMerges extends ListRecords
{
    protected static string $resource = ProductMergeResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()->label('Buat Penggabungan Produk'),
        ];
    }
}
