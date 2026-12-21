<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class ProductMerge extends Model
{
    use HasUuids;

    protected $fillable = [
        'merge_number',
        'merge_date',
        'status',
        'notes',
        'created_by',
        'completed_at',
    ];

    protected $casts = [
        'merge_date' => 'date',
        'completed_at' => 'datetime',
    ];

    public function items()
    {
        return $this->hasMany(ProductMergeItem::class);
    }

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public static function generateMergeNumber(): string
    {
        $prefix = 'MRG-' . now()->format('dmy');
        $latest = static::where('merge_number', 'like', $prefix . '%')
            ->orderByDesc('merge_number')
            ->value('merge_number');

        $seq = 1;
        if ($latest && preg_match('/(\d{4})$/', $latest, $m)) {
            $seq = ((int) $m[1]) + 1;
        }

        return $prefix . str_pad((string) $seq, 4, '0', STR_PAD_LEFT);
    }
}
