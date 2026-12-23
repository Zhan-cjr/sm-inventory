<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;

class Holiday extends Model
{
    use HasUuids;

    protected $fillable = [
        'date',
        'name',
        'is_national',
    ];

    protected $casts = [
        'date' => 'date',
        'is_national' => 'boolean',
    ];

    protected static function booted(): void
    {
        static::saved(fn () => Cache::forget('holidays:all_dates'));
        static::deleted(fn () => Cache::forget('holidays:all_dates'));
    }

    /**
     * Return an associative map ['Y-m-d' => true] of all holidays in the given range.
     */
    public static function getHolidayDatesInRange(Carbon $start, Carbon $end): array
    {
        $all = self::getAllHolidayDateMap();
        $startStr = $start->toDateString();
        $endStr = $end->toDateString();

        $filtered = [];
        foreach ($all as $dateStr => $flag) {
            if ($dateStr >= $startStr && $dateStr <= $endStr) {
                $filtered[$dateStr] = true;
            }
        }

        return $filtered;
    }

    /**
     * Cached map of all holiday dates ['Y-m-d' => true].
     */
    public static function getAllHolidayDateMap(): array
    {
        try {
            if (!Schema::hasTable('holidays')) {
                return [];
            }

            return Cache::remember('holidays:all_dates', 600, function () {
                return self::query()
                    ->pluck('date')
                    ->mapWithKeys(fn ($d) => [Carbon::parse($d)->toDateString() => true])
                    ->all();
            });
        } catch (\Throwable $e) {
            return [];
        }
    }
}
