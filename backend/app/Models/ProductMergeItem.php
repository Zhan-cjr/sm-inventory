<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class ProductMergeItem extends Model
{
    use HasUuids;

    protected $fillable = [
        'product_merge_id',
        'source_product_id',
        'target_product_id',
        'branch_ids',
        'transfer_barcode_as_alias',
        'discontinue_source',
        'branches_moved',
        'total_qty_moved',
        'barcodes_added',
        'source_new_barcode',
        'status',
    ];

    protected $casts = [
        'branch_ids' => 'array',
        'barcodes_added' => 'array',
        'transfer_barcode_as_alias' => 'boolean',
        'discontinue_source' => 'boolean',
        'total_qty_moved' => 'decimal:3',
    ];

    public function merge()
    {
        return $this->belongsTo(ProductMerge::class, 'product_merge_id');
    }

    public function sourceProduct()
    {
        return $this->belongsTo(Product::class, 'source_product_id');
    }

    public function targetProduct()
    {
        return $this->belongsTo(Product::class, 'target_product_id');
    }
}
