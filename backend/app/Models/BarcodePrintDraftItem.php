<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BarcodePrintDraftItem extends Model
{
    use HasUuids;

    protected $fillable = [
        'barcode_print_draft_id',
        'product_id',
        'copies',
        'scanned_barcode',
    ];

    protected $casts = [
        'copies' => 'integer',
    ];

    public function draft(): BelongsTo
    {
        return $this->belongsTo(BarcodePrintDraft::class, 'barcode_print_draft_id');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
