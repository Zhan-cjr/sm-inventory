<?php

namespace App\Console\Commands;

use App\Models\PurchaseOrder;
use App\Services\BusinessDayService;
use Illuminate\Console\Command;

class RecalculatePoExpiredDates extends Command
{
    protected $signature = 'po:recalculate-expired {--dry-run : Pratinjau perubahan tanpa menyimpan ke database}';

    protected $description = 'Hitung ulang expired_date PO aktif berdasarkan hari kerja (skip Sabtu, Minggu, dan Hari Libur Nasional)';

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');

        $pos = PurchaseOrder::with(['supplier', 'approvals'])
            ->whereIn('status', [
                'pending_approval', 'PENDING_APPROVAL',
                'approved', 'APPROVED',
                'partially_received', 'PARTIALLY_RECEIVED',
            ])
            ->orderBy('po_date', 'desc')
            ->get();

        $updated = 0;
        $skipped = 0;

        foreach ($pos as $po) {
            $days = (int) ($po->supplier?->default_po_expired_days ?? 0);
            if ($days <= 0 || !$po->po_date) {
                $skipped++;
                continue;
            }

            $baseDate = $po->po_date;
            if (strtolower((string) $po->status) !== 'pending_approval') {
                $approvedLog = $po->approvals
                    ->where('status', 'approved')
                    ->sortByDesc('updated_at')
                    ->first();
                if ($approvedLog?->updated_at) {
                    $baseDate = $approvedLog->updated_at;
                }
            }

            $newExpired = BusinessDayService::addBusinessDays($baseDate, $days)->format('Y-m-d');
            $oldExpired = $po->expired_date?->toDateString();

            if ($newExpired === $oldExpired && (int) $po->po_expired_days === $days) {
                $skipped++;
                continue;
            }

            $this->line(sprintf(
                '%s [%s] | Acuan: %s (%d hk) | %s -> %s',
                $po->po_number,
                $po->status,
                $baseDate->format('Y-m-d'),
                $days,
                $oldExpired ?? 'NULL',
                $newExpired
            ));

            if (!$dryRun) {
                $po->updateQuietly([
                    'expired_date' => $newExpired,
                    'po_expired_days' => $days,
                ]);
            }

            $updated++;
        }

        $modeLabel = $dryRun ? 'DRY-RUN' : 'EXECUTED';
        $this->info("[{$modeLabel}] Selesai. Diperbarui: {$updated} PO, Dilewati: {$skipped} PO.");

        return self::SUCCESS;
    }
}
