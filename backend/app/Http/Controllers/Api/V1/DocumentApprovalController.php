<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\Approval;

class DocumentApprovalController extends Controller
{
    public function pending(Request $request)
    {
        $user = auth()->user();
        $branchId = $request->query('branch_id');

        $allowedTypes = [];
        if ($user->hasCustomAuthorization('APPROVE_PO')) {
            $allowedTypes[] = \App\Models\PurchaseOrder::class;
        }
        if ($user->hasCustomAuthorization('APPROVE_STOCK_ADJUSTMENT')) {
            $allowedTypes[] = \App\Models\StockAdjustment::class;
        }
        if ($user->hasCustomAuthorization('APPROVE_GR_OVERQUANTITY')) {
            $allowedTypes[] = \App\Models\WarehouseCheck::class;
        }

        if (empty($allowedTypes)) {
            return response()->json(['data' => []]);
        }

        $query = Approval::with(['approvable', 'approvable.branch'])
            ->where('status', 'pending')
            ->whereIn('approvable_type', $allowedTypes);

        $approvals = $query->latest()->get();
        $approvals->load([
            'approvable' => function ($morphTo) {
                $morphTo->morphWith([
                    \App\Models\PurchaseOrder::class => ['creator', 'supplier', 'division'],
                    \App\Models\StockAdjustment::class => ['recorder'],
                    \App\Models\WarehouseCheck::class => ['checker', 'purchaseOrder.supplier']
                ]);
            }
        ]);

        $data = $approvals->map(function ($approval) {
            $model = $approval->approvable;
            if (!$model) return null;

            $type = 'Otorisasi Koreksi Stok';
            $number = '-';
            $total = 0;
            $userName = 'System';
            $supplierName = null;
            $branchName = $model->branch?->name;
            $overOrderReason = null;

            if (get_class($model) === \App\Models\PurchaseOrder::class) {
                $type = 'Otorisasi PO';
                $number = $model->po_number;
                $total = $model->total_amount;
                $userName = $model->creator?->name ?? 'System';
                $supplierName = $model->supplier?->name;
                if ($model->division?->name) {
                    $supplierName .= ' (' . $model->division->name . ')';
                }
                $overOrderReason = $model->over_order_reason;
            } elseif (get_class($model) === \App\Models\StockAdjustment::class) {
                $type = 'Otorisasi Koreksi Stok';
                $number = $model->adjustment_number;
                $total = $model->total_value;
                $userName = $model->recorder?->name ?? 'System';
            } elseif (get_class($model) === \App\Models\WarehouseCheck::class) {
                $type = 'Otorisasi Penerimaan Qty Gudang';
                $number = 'Cek PO: ' . ($model->purchaseOrder?->po_number ?? '-');
                // Target the items from the check to compute total quantity
                $total = $model->items->sum('qty_scanned');
                $userName = $model->checker?->name ?? 'System';
                $supplierName = $model->purchaseOrder?->supplier?->name;
            }

            return [
                'id' => $approval->id,
                'type' => $type,
                'number' => $number,
                'total' => $total,
                'created_by' => $userName,
                'supplier_name' => $supplierName,
                'notes' => $approval->notes,
                'over_order_reason' => $overOrderReason,
                'created_at' => $approval->created_at,
                'branch_name' => $branchName,
            ];
        })->filter()->values();

        return response()->json(['data' => $data]);
    }

    public function action(Request $request, $id, $action)
    {
        $approval = Approval::findOrFail($id);
        $user = auth()->user();

        // Check permission based on type
        $type = get_class($approval->approvable);
        if ($type === \App\Models\PurchaseOrder::class && !$user->hasCustomAuthorization('APPROVE_PO')) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }
        if ($type === \App\Models\StockAdjustment::class && !$user->hasCustomAuthorization('APPROVE_STOCK_ADJUSTMENT')) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }
        if ($type === \App\Models\WarehouseCheck::class && !$user->hasCustomAuthorization('APPROVE_GR_OVERQUANTITY')) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $notes = $request->input('notes');
        $flaggedItemIds = $request->input('flagged_item_ids', []);

        if ($action === 'approve') {
            $approval->approvable->approve($user->id, $notes ?: 'Disetujui dari Mobile App');
        } elseif ($action === 'reject') {
            $rejectNotes = $notes ?: 'Ditolak dari Mobile App';
            if ($approval->approvable instanceof \App\Models\PurchaseOrder && is_array($flaggedItemIds) && !empty($flaggedItemIds)) {
                $approval->approvable->rejectWithFlaggedItems($user->id, $rejectNotes, $flaggedItemIds);
            } else {
                $approval->approvable->reject($user->id, $rejectNotes);
            }
        } else {
            return response()->json(['message' => 'Invalid action'], 400);
        }

        return response()->json(['message' => 'Success']);
    }

    public function details($id)
    {
        $approval = Approval::with(['approvable'])->findOrFail($id);
        
        $model = $approval->approvable;
        if (!$model) {
            return response()->json(['message' => 'Document not found'], 404);
        }

        $modelClass = get_class($model);

        if ($modelClass === \App\Models\PurchaseOrder::class) {
            $model->load(['items.product:id,name,sku', 'supplier:id,name,default_inventory_days,default_lead_time_days', 'division:id,name', 'branch:id,name']);
            $supplierName = $model->supplier?->name;
            if ($model->division?->name) {
                $supplierName .= ' (' . $model->division->name . ')';
            }

            $suggestedService = app(\App\Services\SuggestedOrderService::class);
            $insights = $suggestedService->getPoItemInsights($model);
            $riskSummary = $suggestedService->summarizePoRisk($model, $insights);
            $visitCycleDays = (int) ($model->supplier?->default_inventory_days ?? 14);
            $leadTimeDays = (int) ($model->supplier?->default_lead_time_days ?? 0);

            return response()->json([
                'type' => 'Otorisasi PO',
                'number' => $model->po_number,
                'supplier' => $supplierName,
                'visit_cycle_days' => $visitCycleDays,
                'lead_time_days' => $leadTimeDays,
                'branch_id' => $model->branch_id,
                'branch_name' => $model->branch?->name,
                'date' => $model->po_date?->format('d-m-Y'),
                'total' => $model->total_amount,
                'notes' => $model->notes,
                'over_order_reason' => $model->over_order_reason,
                'approval_notes' => $approval->notes,
                'revision_summary' => $model->revision_summary,
                'risk_summary' => $riskSummary,
                'items' => $model->items
                    ->sortBy(function ($item) {
                        return match ($item->revision_status) {
                            'revised_rejected' => 0,
                            'modified' => 1,
                            'added' => 2,
                            default => 3,
                        };
                    })
                    ->values()
                    ->map(function ($item) use ($insights) {
                    $meta = $insights[$item->product_id] ?? [];

                    return [
                        'id' => $item->id,
                        'product_id' => $item->product_id,
                        'product_name' => $item->product?->name,
                        'product_sku' => $item->product?->sku,
                        'qty' => (float)$item->quantity_ordered,
                        'qty_saran' => (float)($item->quantity_suggested ?? 0),
                        'price' => (float)$item->unit_cost,
                        'subtotal' => (float)$item->subtotal,
                        'avg_sales_per_month' => (float)($meta['avg_sales_per_month'] ?? 0),
                        'current_stock' => (float)($meta['current_stock'] ?? 0),
                        'sales_90d' => (float)($meta['sales_90d'] ?? 0),
                        'sales_180d' => $meta['sales_180d'] ?? null,
                        'last_sale_date' => $meta['last_sale_date'] ?? null,
                        'days_since_last_sale' => $meta['days_since_last_sale'] ?? null,
                        'last_return' => $meta['last_return'] ?? null,
                        'is_empty_due_to_return' => (bool)($meta['is_empty_due_to_return'] ?? false),
                        'is_oos_with_history' => (bool)($meta['is_oos_with_history'] ?? false),
                        'is_slow_moving_alert' => (bool)($meta['is_slow_moving_alert'] ?? false),
                        'carton_text' => $meta['carton_text'] ?? null,
                        'on_order_qty' => (float)($meta['on_order_qty'] ?? 0),
                        'over_order_reason' => $item->over_order_reason,
                        'is_flagged_rejected' => (bool)$item->is_flagged_rejected,
                        'approver_reject_note' => $item->approver_reject_note,
                        'revision_status' => $item->revision_status,
                        'previous_qty' => $item->previous_qty !== null ? (float)$item->previous_qty : null,
                        'previous_reject_note' => $item->previous_reject_note,
                    ];
                })
            ]);
        } elseif ($modelClass === \App\Models\StockAdjustment::class) {
            $model->load(['items.product:id,name,sku', 'adjustmentReason:id,name', 'branch:id,name']);
            return response()->json([
                'type' => 'Otorisasi Koreksi Stok',
                'number' => $model->adjustment_number,
                'branch_id' => $model->branch_id,
                'branch_name' => $model->branch?->name,
                'reason' => $model->adjustmentReason?->name,
                'date' => $model->adjustment_date ? \Carbon\Carbon::parse($model->adjustment_date)->format('d-m-Y') : null,
                'total' => $model->total_value,
                'notes' => $model->notes,
                'items' => $model->items->map(function ($item) {
                    return [
                        'product_id' => $item->product_id,
                        'product_name' => $item->product?->name,
                        'product_sku' => $item->product?->sku,
                        'old_qty' => $item->previous_quantity,
                        'new_qty' => $item->new_quantity,
                        'diff' => floatval($item->new_quantity) - floatval($item->previous_quantity),
                    ];
                })
            ]);
        } elseif ($modelClass === \App\Models\WarehouseCheck::class) {
            $model->load(['items.product:id,name,sku', 'purchaseOrder.supplier:id,name', 'purchaseOrder.branch:id,name', 'branch:id,name']);
            $resolvedBranchId = $model->branch_id ?: $model->purchaseOrder?->branch_id;
            $resolvedBranchName = $model->branch?->name ?: $model->purchaseOrder?->branch?->name;
            return response()->json([
                'type' => 'Otorisasi Penerimaan Qty Gudang',
                'number' => 'Cek PO: ' . ($model->purchaseOrder?->po_number ?? '-'),
                'supplier' => $model->purchaseOrder?->supplier?->name,
                'branch_id' => $resolvedBranchId,
                'branch_name' => $resolvedBranchName,
                'date' => $model->created_at?->format('d-m-Y'),
                'total' => $model->items->sum('qty_scanned'),
                'notes' => $model->notes,
                'items' => $model->items->map(function ($item) {
                    return [
                        'product_id' => $item->product_id,
                        'product_name' => $item->product?->name,
                        'product_sku' => $item->product?->sku,
                        'old_qty' => $item->qty_po,
                        'new_qty' => $item->qty_scanned,
                        'diff' => floatval($item->qty_scanned) - floatval($item->qty_po),
                    ];
                })
            ]);
        }
        
        return response()->json(['message' => 'Type not supported'], 400);
    }

    public function stockCard(Request $request, string $productId)
    {
        $user = $request->user();
        $canView = $user && (
            $user->hasCustomAuthorization('APPROVE_PO') ||
            $user->hasCustomAuthorization('APPROVE_STOCK_ADJUSTMENT') ||
            $user->hasCustomAuthorization('APPROVE_GR_OVERQUANTITY') ||
            $user->can('ViewAny:InventoryLog')
        );

        if (!$canView) {
            return response()->json(['message' => 'Unauthorized'], 403);
        }

        $branchId = $request->query('branch_id') ?: $user->branch_id;
        if (!$branchId) {
            return response()->json(['message' => 'Cabang tidak ditemukan untuk kartu stok ini.'], 422);
        }

        $product = \App\Models\Product::select('id', 'name', 'sku', 'barcode')->findOrFail($productId);
        $branch = \App\Models\Branch::select('id', 'name', 'code')->findOrFail($branchId);
        $stock = \App\Models\Stock::where('product_id', $productId)
            ->where('branch_id', $branchId)
            ->first();

        $perPage = min(50, max(5, (int) $request->query('per_page', 15)));
        $paginator = \App\Models\InventoryLog::where('product_id', $productId)
            ->where('branch_id', $branchId)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate($perPage);

        $logs = collect($paginator->items())->map(function ($log) {
            return [
                'id' => $log->id,
                'date' => $log->created_at?->format('d/m/Y H:i'),
                'doc_number' => $log->display_doc_number,
                'log_type' => $log->log_type,
                'reason_code' => $log->reason_code,
                'notes' => $log->notes,
                'quantity_before' => (float) $log->quantity_before,
                'quantity_change' => (float) $log->quantity_change,
                'quantity_after' => (float) $log->quantity_after,
            ];
        })->values();

        return response()->json([
            'product' => $product,
            'branch' => $branch,
            'stock' => $stock ? [
                'salable_quantity' => (float) $stock->salable_quantity,
                'quantity_damaged' => (float) $stock->quantity_damaged,
                'quantity_on_hand' => (float) $stock->quantity_on_hand,
            ] : null,
            'logs' => $logs,
            'pagination' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
        ]);
    }
}
