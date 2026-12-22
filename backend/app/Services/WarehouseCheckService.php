<?php

namespace App\Services;

use App\Models\Branch;
use App\Models\PurchaseOrder;
use App\Models\Supplier;
use App\Models\User;
use App\Models\WarehouseCheck;
use App\Models\WarehouseCheckItem;
use Illuminate\Support\Facades\Cache;

class WarehouseCheckService
{
    /**
     * Ambil data PO aktif, supplier (urut A-Z), dan riwayat pengecekan terbaru untuk cabang terkait.
     */
    public function getSyncData(?User $user, ?string $requestedBranchId = null): array
    {
        $poQuery = PurchaseOrder::with(['items.product', 'supplier'])
            ->whereIn('status', ['approved', 'APPROVED', 'partially_received', 'PARTIALLY_RECEIVED'])
            ->activeForReceiving(30);

        $branches = collect();
        $effectiveBranchId = null;

        if ($user && $user->branch_id) {
            $effectiveBranchId = $user->branch_id;
            $poQuery->where('branch_id', $effectiveBranchId);
        } else {
            $branches = Branch::orderBy('name')->get(['id', 'name', 'code']);
            if ($requestedBranchId) {
                $effectiveBranchId = $requestedBranchId;
                $poQuery->where('branch_id', $effectiveBranchId);
            }
        }

        $allPos = $poQuery->orderBy('created_at', 'desc')->get();
        $purchaseOrders = $allPos->filter(fn ($po) => $po->remainingQuantity() > 0)->values();

        $supplierIds = $purchaseOrders->pluck('supplier_id')->filter()->unique();
        $suppliers = Supplier::whereIn('id', $supplierIds)
            ->orderBy('name', 'asc')
            ->get(['id', 'name', 'code']);

        // Preload editable check terbaru per PO agar scan bisa melanjutkan draft/revisi
        $poIds = $purchaseOrders->pluck('id');
        $editableChecksByPo = WarehouseCheck::with('items')
            ->whereIn('purchase_order_id', $poIds)
            ->whereIn('status', ['rejected', 'pending_approval', 'pending', 'approved'])
            ->orderBy('created_at', 'desc')
            ->get()
            ->groupBy('purchase_order_id')
            ->map(fn ($group) => $group->first());

        $poPayload = $purchaseOrders->map(function (PurchaseOrder $po) use ($editableChecksByPo) {
            $targetCheck = $editableChecksByPo->get($po->id);
            return [
                'id' => $po->id,
                'po_number' => $po->po_number,
                'supplier_id' => $po->supplier_id,
                'supplier_name' => $po->supplier?->name ?? 'Supplier Umum',
                'branch_id' => $po->branch_id,
                'status' => $po->status,
                'created_at' => $po->created_at?->toIso8601String(),
                'remaining_qty' => $po->remainingQuantity(),
                'target_check_id' => $targetCheck?->id,
                'target_check_status' => $targetCheck?->status,
                'target_check_notes' => $targetCheck?->notes,
                'items' => $this->buildPoScanItems($po, $targetCheck),
            ];
        })->values();

        $recentChecksQuery = WarehouseCheck::with(['purchaseOrder.supplier', 'checker', 'items'])
            ->orderBy('created_at', 'desc');

        if ($effectiveBranchId) {
            $recentChecksQuery->where('branch_id', $effectiveBranchId);
        }

        $recentChecks = $recentChecksQuery->take(10)->get();

        return [
            'branches' => $branches,
            'suppliers' => $suppliers,
            'purchase_orders' => $purchaseOrders,
            'purchase_orders_payload' => $poPayload,
            'recent_checks' => $recentChecks,
        ];
    }

    /**
     * Susun daftar item PO lengkap dengan barcode tambahan dan sisa qty yang belum dicek.
     */
    public function buildPoScanItems(PurchaseOrder $po, ?WarehouseCheck $targetCheck = null): array
    {
        $po->loadMissing(['items.product']);

        $previousScans = [];
        if ($targetCheck) {
            $targetCheck->loadMissing('items');
            foreach ($targetCheck->items as $item) {
                $previousScans[$item->product_id] = floatval($item->qty_scanned);
            }
        }

        $previousChecksQuery = WarehouseCheck::with('items')
            ->where('purchase_order_id', $po->id)
            ->whereIn('status', ['pending', 'pending_approval', 'approved', 'processed']);

        if ($targetCheck) {
            $previousChecksQuery->where('id', '!=', $targetCheck->id);
        }

        $alreadyScanned = [];
        foreach ($previousChecksQuery->get() as $c) {
            foreach ($c->items as $item) {
                $alreadyScanned[$item->product_id] = ($alreadyScanned[$item->product_id] ?? 0) + $item->qty_scanned;
            }
        }

        return $po->items->map(function ($item) use ($previousScans, $alreadyScanned) {
            $remainingQty = max(0, floatval($item->quantity_ordered) - ($alreadyScanned[$item->product_id] ?? 0));
            $meta = $item->product?->metadata;
            $addBarcodes = [];

            if (is_array($meta) && !empty($meta['additional_barcodes'])) {
                if (is_array($meta['additional_barcodes'])) {
                    $addBarcodes = $meta['additional_barcodes'];
                } elseif (is_string($meta['additional_barcodes'])) {
                    $addBarcodes = array_map('trim', explode(',', $meta['additional_barcodes']));
                }
            }

            return [
                'product_id' => $item->product_id,
                'barcode' => $item->product?->barcode,
                'sku' => $item->product?->sku,
                'additional_barcodes' => array_values(array_filter($addBarcodes)),
                'name' => $item->product?->name ?? '-',
                'qty_po' => $remainingQty,
                'qty_scanned' => $previousScans[$item->product_id] ?? 0,
            ];
        })->values()->all();
    }

    /**
     * Simpan hasil pengecekan gudang dengan lock per-PO dan validasi sisa qty PO.
     *
     * @return array{ok: bool, status_type: string, message: string, check?: WarehouseCheck, draft_keys?: array}
     */
    public function submitCheck(?User $user, PurchaseOrder $po, array $scannedItems, ?string $checkId = null, ?string $notes = null): array
    {
        if (empty($scannedItems)) {
            return [
                'ok' => false,
                'status_type' => 'error',
                'message' => 'Tidak ada barang yang di-scan.',
            ];
        }

        $lock = Cache::lock("wh_check_submit_{$po->id}", 15);
        if (!$lock->get()) {
            return [
                'ok' => false,
                'status_type' => 'warning',
                'message' => 'Proses simpan pengecekan sedang berlangsung, mohon tunggu.',
            ];
        }

        try {
            $check = null;
            if ($checkId) {
                $check = WarehouseCheck::where('id', $checkId)->where('purchase_order_id', $po->id)->first();
            }
            if (!$check) {
                $check = WarehouseCheck::where('purchase_order_id', $po->id)
                    ->whereIn('status', ['rejected', 'pending_approval', 'pending', 'approved'])
                    ->latest()
                    ->first();
            }

            if ($check && $check->isEditable()) {
                $check->cancelPendingApprovals();
                $check->update([
                    'checked_by' => $user?->id,
                    'status' => 'pending',
                    'notes' => $notes,
                ]);
                $check->items()->delete();
            } else {
                $check = WarehouseCheck::create([
                    'purchase_order_id' => $po->id,
                    'branch_id' => $po->branch_id,
                    'checked_by' => $user?->id,
                    'status' => 'pending',
                    'notes' => $notes,
                ]);
            }

            $hasOverQty = false;
            $previousChecks = WarehouseCheck::with('items')
                ->where('purchase_order_id', $po->id)
                ->where('id', '!=', $check->id)
                ->whereIn('status', ['pending', 'pending_approval', 'approved', 'processed'])
                ->get();

            $alreadyScanned = [];
            foreach ($previousChecks as $c) {
                foreach ($c->items as $item) {
                    $alreadyScanned[$item->product_id] = ($alreadyScanned[$item->product_id] ?? 0) + $item->qty_scanned;
                }
            }

            foreach ($scannedItems as $productId => $qtyScanned) {
                $poItem = $po->items()->where('product_id', $productId)->first();
                $qtyOrdered = $poItem ? $poItem->quantity_ordered : 0;
                $qtyAlreadyScanned = $alreadyScanned[$productId] ?? 0;
                $remainingQty = max(0, $qtyOrdered - $qtyAlreadyScanned);

                WarehouseCheckItem::create([
                    'warehouse_check_id' => $check->id,
                    'product_id' => $productId,
                    'qty_po' => $remainingQty,
                    'qty_scanned' => $qtyScanned,
                ]);

                if ($qtyScanned > $remainingQty) {
                    $hasOverQty = true;
                }
            }

            $draftKeysToClear = array_values(array_unique(array_filter([
                'wh_scan_draft_po_' . $po->id . '_check_new',
                $checkId ? ('wh_scan_draft_po_' . $po->id . '_check_' . $checkId) : null,
                'wh_scan_draft_po_' . $po->id . '_check_' . $check->id,
            ])));

            if ($hasOverQty) {
                $check->requestApproval('Revisi: Terdapat kuantitas barang yang melebihi sisa PO.', 1);
                return [
                    'ok' => true,
                    'status_type' => 'warning',
                    'message' => 'Pengecekan berhasil disimpan, namun karena ada barang yang melebihi Sisa PO, membutuhkan Otorisasi Supervisor.',
                    'check' => $check->fresh(),
                    'draft_keys' => $draftKeysToClear,
                ];
            }

            $check->update(['status' => 'approved']);
            return [
                'ok' => true,
                'status_type' => 'success',
                'message' => 'Pengecekan berhasil disimpan dan Disetujui (Sesuai Sisa PO). Silakan infokan EDP untuk memproses GR.',
                'check' => $check->fresh(),
                'draft_keys' => $draftKeysToClear,
            ];
        } finally {
            try {
                $lock->release();
            } catch (\Throwable $e) {
            }
        }
    }
}
