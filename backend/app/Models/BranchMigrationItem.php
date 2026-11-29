<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BranchMigrationItem extends Model
{
    use HasUuids;

    protected $fillable = [
        'branch_migration_id',
        'row_index',
        'raw_barcode',
        'raw_name',
        'raw_cost_price',
        'raw_cost_price_tax',
        'is_taxable',
        'raw_selling_price',
        'raw_stock_qty',
        'raw_uom',
        'raw_supplier',
        'raw_category',
        'raw_sub_category',
        'mapped_supplier_id',
        'mapped_supplier_division_id',
        'mapped_category_id',
        'mapped_sub_category',
        'matched_product_id',
        'match_type',
        'match_score',
        'suggested_action',
        'user_action',
        'is_reviewed',
        'is_executed',
        'execution_meta',
        'notes',
    ];

    protected $casts = [
        'raw_cost_price' => 'decimal:2',
        'raw_cost_price_tax' => 'decimal:2',
        'is_taxable' => 'boolean',
        'raw_selling_price' => 'decimal:2',
        'raw_stock_qty' => 'decimal:3',
        'match_score' => 'decimal:2',
        'is_reviewed' => 'boolean',
        'is_executed' => 'boolean',
        'execution_meta' => 'array',
    ];

    public function migration(): BelongsTo
    {
        return $this->belongsTo(BranchMigration::class, 'branch_migration_id');
    }

    public function matchedProduct(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'matched_product_id');
    }

    public function mappedSupplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class, 'mapped_supplier_id');
    }

    public function mappedSupplierDivision(): BelongsTo
    {
        return $this->belongsTo(SupplierDivision::class, 'mapped_supplier_division_id');
    }

    public function mappedCategory(): BelongsTo
    {
        return $this->belongsTo(Category::class, 'mapped_category_id');
    }
}
