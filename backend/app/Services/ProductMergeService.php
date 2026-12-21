<?php

namespace App\Services;

use App\Models\Product;
use App\Models\ProductBarcode;
use App\Models\Stock;
use Illuminate\Support\Facades\DB;

class ProductMergeService
{
    /**
     * Merge a duplicate source product into a target global product.
     *
     * @param  array<string>  $branchIds  Optional subset of branch IDs to transfer; empty transfers all source branch stocks.
     * @return array{
     *     branches_moved: int,
     *     total_qty_moved: float,
     *     barcodes_added: array<string>,
     *     source_new_barcode: ?string,
     *     source_discontinued: bool
     * }
     */
    public function merge(
        Product $source,
        Product $target,
        array $branchIds = [],
        bool $transferBarcodeAsAlias = true,
        bool $discontinueSource = true
    ): array {
        if ($source->id === $target->id) {
            throw new \InvalidArgumentException('Produk sumber dan produk tujuan tidak boleh sama.');
        }

        return DB::transaction(function () use ($source, $target, $branchIds, $transferBarcodeAsAlias, $discontinueSource) {
            $source = Product::lockForUpdate()->findOrFail($source->id);
            $target = Product::lockForUpdate()->findOrFail($target->id);

            $stockQuery = Stock::where('product_id', $source->id);
            if (!empty($branchIds)) {
                $stockQuery->whereIn('branch_id', $branchIds);
            }
            $sourceStocks = $stockQuery->lockForUpdate()->get();

            $branchesMoved = 0;
            $totalQtyMoved = 0.0;

            foreach ($sourceStocks as $srcStock) {
                $qty = (float) $srcStock->quantity_on_hand;

                $dstStock = Stock::where('branch_id', $srcStock->branch_id)
                    ->where('product_id', $target->id)
                    ->lockForUpdate()
                    ->first();

                if ($dstStock) {
                    $dstStock->quantity_on_hand = (float) $dstStock->quantity_on_hand + $qty;
                    $dstStock->is_active = true;
                    $dstStock->notes = "Penggabungan stok dari {$source->sku}";
                    $dstStock->save();
                } else {
                    Stock::create([
                        'branch_id' => $srcStock->branch_id,
                        'product_id' => $target->id,
                        'quantity_on_hand' => $qty,
                        'min_qty' => $srcStock->min_qty ?? 1,
                        'max_qty' => $srcStock->max_qty ?? 3,
                        'lead_time' => $srcStock->lead_time ?? 3,
                        'safety_stock' => $srcStock->safety_stock ?? 1,
                        'desired_inventory_days' => $srcStock->desired_inventory_days ?? 14,
                        'is_active' => true,
                    ]);
                }

                $srcStock->quantity_on_hand = 0;
                $srcStock->is_active = false;
                $srcStock->notes = "Stok dipindahkan ke {$target->sku} (Penggabungan Produk)";
                $srcStock->save();

                $branchesMoved++;
                $totalQtyMoved += $qty;
            }

            $barcodesToMove = [];
            $sourceNewBarcode = $source->barcode;

            if ($transferBarcodeAsAlias) {
                $oldPrimary = trim((string) $source->barcode);
                if ($oldPrimary !== '') {
                    $barcodesToMove[] = $oldPrimary;
                }
                foreach ($source->barcodes()->pluck('barcode') as $extraBc) {
                    $extraBc = trim((string) $extraBc);
                    if ($extraBc !== '') {
                        $barcodesToMove[] = $extraBc;
                    }
                }
                $barcodesToMove = array_values(array_unique($barcodesToMove));

                // Replace source barcode with SKU code without "SKU-" prefix so the old barcode is freed
                $sourceNewBarcode = $this->resolveFreedBarcode($source);

                $meta = is_array($source->metadata) ? $source->metadata : [];
                $meta['merged_into_product_id'] = $target->id;
                $meta['merged_into_sku'] = $target->sku;
                $meta['merged_old_barcode'] = $oldPrimary !== '' ? $oldPrimary : null;
                $meta['merged_at'] = now()->toIso8601String();
                $meta['additional_barcodes'] = [];
                $source->metadata = $meta;
                $source->barcode = $sourceNewBarcode;

                ProductBarcode::where('product_id', $source->id)->delete();
            }

            if ($discontinueSource) {
                $source->is_active = false;
            }
            $source->save();

            $barcodesAdded = [];
            if ($transferBarcodeAsAlias && !empty($barcodesToMove)) {
                $targetMeta = is_array($target->metadata) ? $target->metadata : [];
                $existingAdditional = is_array($targetMeta['additional_barcodes'] ?? null)
                    ? $targetMeta['additional_barcodes']
                    : [];
                $existingLower = array_map('strtolower', array_filter(array_merge(
                    [(string) $target->barcode],
                    $existingAdditional
                )));

                foreach ($barcodesToMove as $bc) {
                    if (!in_array(strtolower($bc), $existingLower, true)) {
                        $existingAdditional[] = $bc;
                        $existingLower[] = strtolower($bc);
                        $barcodesAdded[] = $bc;
                    }
                }

                if (!empty($barcodesAdded)) {
                    $targetMeta['additional_barcodes'] = $existingAdditional;
                    $target->metadata = $targetMeta;
                    $target->save();
                    $target->syncNormalizedBarcodes();
                }
            }

            return [
                'branches_moved' => $branchesMoved,
                'total_qty_moved' => $totalQtyMoved,
                'barcodes_added' => $barcodesAdded,
                'source_new_barcode' => $sourceNewBarcode,
                'source_discontinued' => $discontinueSource,
            ];
        });
    }

    /**
     * Strip "SKU-" prefix from the source SKU to serve as a non-conflicting placeholder barcode.
     */
    protected function resolveFreedBarcode(Product $source): ?string
    {
        $sku = trim((string) $source->sku);
        if ($sku === '') {
            return null;
        }

        $candidate = trim((string) preg_replace('/^SKU-/i', '', $sku));
        if ($candidate === '' || strtolower($candidate) === strtolower($sku)) {
            return null;
        }

        $taken = Product::where('id', '!=', $source->id)
            ->where(function ($q) use ($candidate) {
                $q->where('barcode', $candidate)
                    ->orWhere('sku', $candidate);
            })
            ->exists()
            || ProductBarcode::where('product_id', '!=', $source->id)
                ->where('barcode', $candidate)
                ->exists();

        return $taken ? null : $candidate;
    }
}
