<?php

namespace App\Filament\Resources\ProductMerges\Pages;

use App\Filament\Resources\ProductMerges\ProductMergeResource;
use Filament\Resources\Pages\ViewRecord;

class ViewProductMerge extends ViewRecord
{
    protected static string $resource = ProductMergeResource::class;
    protected string $view = 'filament.resources.product-merges.editor-page';
}
