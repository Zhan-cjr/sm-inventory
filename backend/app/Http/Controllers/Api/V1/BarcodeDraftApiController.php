<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\BarcodePrintDraft;
use App\Models\Product;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class BarcodeDraftApiController extends Controller
{
    /**
     * Daftar draft cetak barcode dari scan HP (PWA).
     */
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $branchId = $request->query('branch_id') ?: $user->branch_id;

        $drafts = BarcodePrintDraft::query()
            ->with([
                'branch:id,name',
                'user:id,name',
                'printedBy:id,name',
                'items.product:id,name,sku,barcode',
            ])
            ->withCount('items')
            ->withSum('items', 'copies')
            ->when($branchId, fn($q) => $q->where('branch_id', $branchId))
            ->orderByDesc('created_at')
            ->limit(25)
            ->get();

        return response()->json([
            'data' => $drafts,
        ]);
    }

    /**
     * Simpan draft antrean cetak barcode baru dari PWA.
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'branch_id' => 'nullable|uuid|exists:branches,id',
            'title' => 'nullable|string|max:150',
            'notes' => 'nullable|string|max:500',
            'items' => 'required|array|min:1',
            'items.*.product_id' => 'required|uuid|exists:products,id',
            'items.*.copies' => 'nullable|integer|min:1|max:1000',
            'items.*.scanned_barcode' => 'nullable|string|max:100',
        ]);

        $user = $request->user();
        $branchId = $validated['branch_id'] ?? $user->branch_id;

        // Gabungkan item duplikat jika ada dan pastikan hanya produk fisik aktif
        $mergedItems = [];
        foreach ($validated['items'] as $row) {
            $pid = $row['product_id'];
            $copies = max(1, (int) ($row['copies'] ?? 1));
            if (isset($mergedItems[$pid])) {
                $mergedItems[$pid]['copies'] += $copies;
            } else {
                $mergedItems[$pid] = [
                    'product_id' => $pid,
                    'copies' => $copies,
                    'scanned_barcode' => $row['scanned_barcode'] ?? null,
                ];
            }
        }

        $validProducts = Product::query()
            ->whereIn('id', array_keys($mergedItems))
            ->where('is_active', true)
            ->where(fn($q) => $q->where('product_type', '!=', 'digital')->orWhereNull('product_type'))
            ->pluck('id')
            ->all();

        if (empty($validProducts)) {
            return response()->json([
                'message' => 'Tidak ada produk fisik aktif yang dapat dimasukkan ke draft cetak.',
            ], 422);
        }

        $draft = DB::transaction(function () use ($user, $branchId, $validated, $mergedItems, $validProducts) {
            $title = trim((string) ($validated['title'] ?? ''));
            if ($title === '') {
                $title = 'Scan HP - ' . ($user->name ?? 'Staf') . ' (' . now()->format('H:i') . ')';
            }

            $draft = BarcodePrintDraft::create([
                'draft_number' => BarcodePrintDraft::generateDraftNumber(),
                'title' => $title,
                'branch_id' => $branchId,
                'user_id' => $user->id,
                'status' => 'DRAFT',
                'notes' => $validated['notes'] ?? null,
            ]);

            foreach ($validProducts as $productId) {
                $item = $mergedItems[$productId];
                $draft->items()->create([
                    'product_id' => $productId,
                    'copies' => $item['copies'],
                    'scanned_barcode' => $item['scanned_barcode'],
                ]);
            }

            return $draft->load(['branch:id,name', 'user:id,name', 'items.product:id,name,sku,barcode'])
                ->loadCount('items')
                ->loadSum('items', 'copies');
        });

        return response()->json([
            'message' => 'Draft cetak barcode berhasil disimpan.',
            'data' => $draft,
        ], 201);
    }

    /**
     * Hapus draft yang belum dicetak.
     */
    public function destroy(Request $request, string $id): JsonResponse
    {
        $draft = BarcodePrintDraft::findOrFail($id);

        if ($draft->status !== 'DRAFT') {
            return response()->json([
                'message' => 'Draft yang sudah dicetak tidak dapat dihapus.',
            ], 422);
        }

        $user = $request->user();
        $role = strtoupper((string) ($user->role ?? ''));
        $isAdmin = in_array($role, ['ADMIN', 'SUPER_ADMIN', 'SUPERADMIN', 'MANAGER', 'SPV', 'SUPERVISOR'], true);

        if ($draft->user_id !== $user->id && !$isAdmin) {
            return response()->json([
                'message' => 'Anda tidak memiliki izin menghapus draft ini.',
            ], 403);
        }

        $draft->delete();

        return response()->json([
            'message' => 'Draft berhasil dihapus.',
        ]);
    }
}
