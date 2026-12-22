<?php

namespace App\Http\Controllers;

use App\Models\PurchaseOrder;
use App\Models\WarehouseCheck;
use App\Services\WarehouseCheckService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class WarehouseCheckController extends Controller
{
    public function __construct(protected WarehouseCheckService $service)
    {
    }

    public function index(Request $request)
    {
        $user = Auth::user();
        $data = $this->service->getSyncData($user, $request->query('branch_id'));

        $suppliers = $data['suppliers'];
        $purchaseOrders = $data['purchase_orders'];
        $branches = $user && $user->branch_id ? [] : $data['branches'];
        $recentChecks = $data['recent_checks'];

        return view('warehouse.receive.index', compact('suppliers', 'purchaseOrders', 'branches', 'recentChecks'));
    }

    public function search(Request $request)
    {
        $request->validate([
            'po_number' => 'required|string'
        ]);

        $user = Auth::user();
        $query = PurchaseOrder::where('po_number', $request->po_number)
            ->whereIn('status', ['approved', 'APPROVED', 'partially_received', 'PARTIALLY_RECEIVED'])
            ->activeForReceiving(30);

        if ($user && $user->branch_id) {
            $query->where('branch_id', $user->branch_id);
        }

        $po = $query->first();

        if (!$po) {
            return back()->with('error', 'Purchase Order tidak ditemukan, belum di-approve, atau bukan milik cabang Anda.');
        }

        $editableCheck = WarehouseCheck::where('purchase_order_id', $po->id)
            ->whereIn('status', ['pending', 'pending_approval', 'approved', 'rejected'])
            ->latest()
            ->first();

        if ($po->remainingQuantity() <= 0 && !$editableCheck) {
            return back()->with('error', 'Semua barang di PO ini sudah diproses pengecekan gudang.');
        }

        $params = ['po_id' => $po->id];
        if ($editableCheck && $po->remainingQuantity() <= 0) {
            $params['check_id'] = $editableCheck->id;
        }

        return redirect()->route('warehouse.receive.scan', $params);
    }

    public function scan(Request $request, $po_id)
    {
        $po = PurchaseOrder::with(['items.product'])->findOrFail($po_id);
        
        $checkId = $request->query('check_id');
        $targetCheck = null;
        if ($checkId) {
            $targetCheck = WarehouseCheck::with('items')->where('id', $checkId)->where('purchase_order_id', $po->id)->first();
        }
        if (!$targetCheck) {
            $targetCheck = WarehouseCheck::with('items')->where('purchase_order_id', $po->id)
                ->whereIn('status', ['rejected', 'pending_approval', 'pending', 'approved'])
                ->latest()
                ->first();
        }

        $previousScans = [];
        if ($targetCheck) {
            foreach ($targetCheck->items as $item) {
                $previousScans[$item->product_id] = floatval($item->qty_scanned);
            }
        }

        $previousChecksQuery = WarehouseCheck::with('items')->where('purchase_order_id', $po->id)
            ->whereIn('status', ['pending', 'pending_approval', 'approved', 'processed']);
            
        if ($targetCheck) {
            $previousChecksQuery->where('id', '!=', $targetCheck->id);
        }

        $previousChecks = $previousChecksQuery->get();
            
        $alreadyScanned = [];
        foreach ($previousChecks as $c) {
            foreach ($c->items as $item) {
                $alreadyScanned[$item->product_id] = ($alreadyScanned[$item->product_id] ?? 0) + $item->qty_scanned;
            }
        }

        $items = $po->items->map(function($item) use ($previousScans, $alreadyScanned) {
            $remainingQty = max(0, floatval($item->quantity_ordered) - ($alreadyScanned[$item->product_id] ?? 0));
            
            $meta = $item->product->metadata;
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
                'barcode' => $item->product->barcode,
                'sku' => $item->product->sku,
                'additional_barcodes' => array_values(array_filter($addBarcodes)),
                'name' => $item->product->name,
                'qty_po' => $remainingQty,
                'qty_scanned' => isset($previousScans[$item->product_id]) ? $previousScans[$item->product_id] : 0,
            ];
        });

        return view('warehouse.receive.scan', compact('po', 'items', 'targetCheck'));
    }

    public function submit(Request $request, $po_id)
    {
        $po = PurchaseOrder::findOrFail($po_id);
        $scannedItems = json_decode($request->scanned_items, true);

        if (!is_array($scannedItems) || empty($scannedItems)) {
            return back()->with('error', 'Tidak ada barang yang di-scan.');
        }

        $result = $this->service->submitCheck(
            Auth::user(),
            $po,
            $scannedItems,
            $request->check_id,
            $request->notes
        );

        if (!$result['ok']) {
            if ($result['status_type'] === 'warning') {
                return redirect()->route('warehouse.receive.index')
                    ->with('warning', $result['message']);
            }
            return back()->with('error', $result['message']);
        }

        return redirect()->route('warehouse.receive.index')
            ->with('clear_wh_draft_keys', $result['draft_keys'] ?? [])
            ->with($result['status_type'], $result['message']);
    }
}
