<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class BarcodePrintDraft extends Model
{
    use HasUuids;

    protected $fillable = [
        'draft_number',
        'title',
        'branch_id',
        'user_id',
        'status',
        'notes',
        'printed_at',
        'printed_by',
    ];

    protected $casts = [
        'printed_at' => 'datetime',
    ];

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function printedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'printed_by');
    }

    public function items(): HasMany
    {
        return $this->hasMany(BarcodePrintDraftItem::class);
    }

    public static function generateDraftNumber(): string
    {
        $prefix = 'BPD-' . now()->format('Ymd') . '-';
        $latest = static::where('draft_number', 'like', $prefix . '%')
            ->orderByDesc('draft_number')
            ->value('draft_number');

        $seq = 1;
        if ($latest && preg_match('/(\d{4})$/', $latest, $m)) {
            $seq = ((int) $m[1]) + 1;
        }

        return $prefix . str_pad((string) $seq, 4, '0', STR_PAD_LEFT);
    }
}
