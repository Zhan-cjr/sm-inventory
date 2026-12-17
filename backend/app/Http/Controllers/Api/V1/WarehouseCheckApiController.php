<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\PurchaseOrder;
use App\Services\WarehouseCheckService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class WarehouseCheckApiController extends Controller
{
    public function __construct(protected WarehouseCheckService $service)
    {
    }

    private function ensureAuthorized($user): ?JsonResponse
    {
        if (!$user || (!$user->can('ViewAny:WarehouseCheck') && !$user->can('Create:WarehouseCheck') && !$user->can('Update:WarehouseCheck'))) {
            return response()->json([
                'success' => false,
                'message' => 'Anda tidak memiliki izin akses Pengecekan Gudang.',
            ], 403);
        }

        return null;
    }

    /**
     * Ambil seluruh data PO aktif, supplier, item + barcode, dan riwayat check untuk mode offline PWA.
     */
    public function syncData(Request $request): JsonResponse
    {
        $user = $request->user();
        if ($denied = $this->ensureAuthorized($user)) {
            return $denied;
        }

        $branchId = $request->query('branch_id');
        $data = $this->service->getSyncData($user, $branchId);

        $recentChecks = $data['recent_checks']->map(function ($rc) {
            return [
                'id' => $rc->id,
                'purchase_order_id' => $rc->purchase_order_id,
                'po_number' => $rc->purchaseOrder?->po_number ?? '-',
                'supplier_name' => $rc->purchaseOrder?->supplier?->name ?? 'Supplier Umum',
                'status' => $rc->status,
                'checker_name' => $rc->checker?->name ?? '-',
                'created_at' => $rc->created_at?->toIso8601String(),
                'is_editable' => $rc->isEditable(),
                'items_count' => $rc->items->count(),
            ];
        })->values();

        return response()->json([
            'success' => true,
            'synced_at' => now()->toIso8601String(),
            'data' => [
                'branches' => $data['branches']->values(),
                'suppliers' => $data['suppliers']->values(),
                'purchase_orders' => $data['purchase_orders_payload'],
                'recent_checks' => $recentChecks,
            ],
        ]);
    }

    /**
     * Simpan hasil pengecekan gudang dari PWA Admin (wajib online).
     */
    public function submit(Request $request, string $po_id): JsonResponse
    {
        $user = $request->user();
        if ($denied = $this->ensureAuthorized($user)) {
            return $denied;
        }

        $po = PurchaseOrder::findOrFail($po_id);

        if ($user->branch_id && $po->branch_id !== $user->branch_id) {
            return response()->json([
                'success' => false,
                'message' => 'PO bukan milik cabang Anda.',
            ], 403);
        }

        $scannedItems = $request->input('scanned_items');
        if (is_string($scannedItems)) {
            $scannedItems = json_decode($scannedItems, true);
        }

        if (!is_array($scannedItems) || empty($scannedItems)) {
            return response()->json([
                'success' => false,
                'message' => 'Tidak ada barang yang di-scan.',
            ], 422);
        }

        $result = $this->service->submitCheck(
            $user,
            $po,
            $scannedItems,
            $request->input('check_id'),
            $request->input('notes')
        );

        if (!$result['ok']) {
            return response()->json([
                'success' => false,
                'status_type' => $result['status_type'],
                'message' => $result['message'],
            ], $result['status_type'] === 'warning' ? 409 : 422);
        }

        return response()->json([
            'success' => true,
            'status_type' => $result['status_type'],
            'message' => $result['message'],
            'data' => [
                'check_id' => $result['check']?->id,
                'status' => $result['check']?->status,
            ],
        ]);
    }
}
