<?php

namespace App\Services;

use App\Models\Holiday;
use Carbon\Carbon;
use Illuminate\Support\Facades\Http;

class BusinessDayService
{
    /**
     * Add $businessDays working days to $startDate, skipping Saturdays, Sundays, and Holidays.
     */
    public static function addBusinessDays(Carbon|string $startDate, int $businessDays): Carbon
    {
        $date = Carbon::parse($startDate)->startOfDay();
        if ($businessDays <= 0) {
            return $date;
        }

        $estimatedCalendarDays = ($businessDays * 2) + 30;
        $holidays = Holiday::getHolidayDatesInRange($date, $date->copy()->addDays($estimatedCalendarDays));

        $added = 0;
        $safety = 0;
        while ($added < $businessDays && $safety < 3650) {
            $date->addDay();
            $safety++;

            if (self::isBusinessDay($date, $holidays)) {
                $added++;
            }
        }

        return $date;
    }

    /**
     * Count working days strictly after $startDate up to and including $endDate.
     */
    public static function countBusinessDays(Carbon|string $startDate, Carbon|string $endDate): int
    {
        $start = Carbon::parse($startDate)->startOfDay();
        $end = Carbon::parse($endDate)->startOfDay();

        if ($end->lte($start)) {
            return 0;
        }

        $holidays = Holiday::getHolidayDatesInRange($start, $end);
        $count = 0;
        $cursor = $start->copy();

        while ($cursor->lt($end)) {
            $cursor->addDay();
            if (self::isBusinessDay($cursor, $holidays)) {
                $count++;
            }
        }

        return $count;
    }

    /**
     * Determine whether a date is a working day (Mon-Fri and not in holidays map).
     */
    public static function isBusinessDay(Carbon $date, ?array $holidays = null): bool
    {
        if ($date->isWeekend()) {
            return false;
        }

        $holidays ??= Holiday::getAllHolidayDateMap();
        return !isset($holidays[$date->toDateString()]);
    }

    /**
     * Sync Indonesian national holidays for a given year.
     * Primary source: api-harilibur.vercel.app; fallback: Google Calendar Indonesian Holidays ICS.
     *
     * @return array{ok: bool, synced: int, message: string}
     */
    public static function syncNationalHolidays(int $year): array
    {
        $synced = 0;

        try {
            $response = Http::timeout(10)->get('https://api-harilibur.vercel.app/api', [
                'year' => $year,
            ]);

            if ($response->successful() && is_array($response->json())) {
                foreach ($response->json() as $row) {
                    $dateStr = $row['holiday_date'] ?? null;
                    $name = $row['holiday_name'] ?? null;
                    $isNational = (bool) ($row['is_national_holiday'] ?? true);

                    if (!$dateStr || !$name || !$isNational) {
                        continue;
                    }

                    $normalizedDate = Carbon::parse($dateStr)->toDateString();
                    Holiday::updateOrCreate(
                        ['date' => $normalizedDate],
                        ['name' => trim($name), 'is_national' => true]
                    );
                    $synced++;
                }
            }
        } catch (\Throwable $e) {
            // Fallback ke Google Calendar ICS di bawah
        }

        if ($synced > 0) {
            return [
                'ok' => true,
                'synced' => $synced,
                'message' => "Berhasil sinkronisasi {$synced} hari libur nasional tahun {$year}.",
            ];
        }

        return self::syncFromGoogleCalendarIcs($year);
    }

    /**
     * Fallback sync using Google Calendar's official Indonesian Holidays public ICS feed.
     *
     * @return array{ok: bool, synced: int, message: string}
     */
    private static function syncFromGoogleCalendarIcs(int $year): array
    {
        try {
            $icsUrl = 'https://calendar.google.com/calendar/ical/id.indonesian%23holiday%40group.v.calendar.google.com/public/basic.ics';
            $response = Http::timeout(15)->get($icsUrl);

            if (!$response->successful()) {
                return [
                    'ok' => false,
                    'synced' => 0,
                    'message' => "Gagal mengambil data libur nasional tahun {$year} dari Google Calendar (HTTP {$response->status()}).",
                ];
            }

            $ics = str_replace(["\r\n ", "\n ", "\r\n\t", "\n\t"], '', $response->body());
            preg_match_all('/BEGIN:VEVENT(.*?)END:VEVENT/s', $ics, $matches);

            $synced = 0;
            $yearPrefix = (string) $year;

            foreach ($matches[1] ?? [] as $event) {
                if (!preg_match('/DTSTART;VALUE=DATE:(\d{8})/', $event, $dateMatch)) {
                    continue;
                }

                $rawDate = $dateMatch[1];
                if (!str_starts_with($rawDate, $yearPrefix)) {
                    continue;
                }

                preg_match('/DESCRIPTION:(.*)/', $event, $descMatch);
                $description = $descMatch[1] ?? '';
                if (!str_contains($description, 'Hari libur nasional')) {
                    continue;
                }

                preg_match('/SUMMARY:(.*)/', $event, $summaryMatch);
                $name = trim(str_replace('\,', ',', $summaryMatch[1] ?? ''));
                if ($name === '') {
                    continue;
                }

                $normalizedDate = Carbon::createFromFormat('Ymd', $rawDate)->toDateString();
                Holiday::updateOrCreate(
                    ['date' => $normalizedDate],
                    ['name' => $name, 'is_national' => true]
                );
                $synced++;
            }

            return [
                'ok' => true,
                'synced' => $synced,
                'message' => $synced > 0
                    ? "Berhasil sinkronisasi {$synced} hari libur nasional tahun {$year} (Google Calendar)."
                    : "Belum ada data hari libur nasional untuk tahun {$year}.",
            ];
        } catch (\Throwable $e) {
            return [
                'ok' => false,
                'synced' => 0,
                'message' => "Gagal koneksi saat sinkronisasi libur tahun {$year}: " . $e->getMessage(),
            ];
        }
    }
}
