<?php

namespace App\Livewire;

use App\Filament\Resources\ProductMerges\ProductMergeResource;
use App\Models\Branch;
use App\Models\Product;
use App\Models\ProductMerge;
use App\Models\ProductMergeItem;
use App\Services\ProductMergeService;
use Filament\Notifications\Notification;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Livewire\Component;

class ProductMergeEditor extends Component
{
    public ?ProductMerge $productMerge = null;
    public bool $readOnly = false;

    public string $merge_number = '';
    public string $merge_date = '';
    public string $notes = '';
    public string $status = 'DRAFT';

    // Picker state for adding a row to the table
    public string $sourceSearch = '';
    public string $targetSearch = '';
    public ?string $pickerSourceId = null;
    public ?string $pickerTargetId = null;
    /** @var array<string> */
    public array $pickerBranchIds = [];
    public bool $pickerTransferBarcode = true;
    public bool $pickerDiscontinue = true;

    /** @var array<int, array<string, mixed>> */
    public array $rows = [];

    public function mount(?ProductMerge $productMerge = null, bool $readOnly = false): void
    {
        $this->productMerge = $productMerge;
        $this->readOnly = $readOnly;

        if ($productMerge && $productMerge->exists) {
            $productMerge->load(['items.sourceProduct.stocks.branch', 'items.targetProduct']);
            $this->merge_number = $productMerge->merge_number;
            $this->merge_date = $productMerge->merge_date?->format('Y-m-d') ?? now()->format('Y-m-d');
            $this->notes = (string) ($productMerge->notes ?? '');
            $this->status = $productMerge->status;
            if ($this->status === 'COMPLETED') {
                $this->readOnly = true;
            }

            $branches = Branch::pluck('name', 'id');
            foreach ($productMerge->items as $item) {
                $src = $item->sourceProduct;
                $dst = $item->targetProduct;
                $branchIds = is_array($item->branch_ids) ? $item->branch_ids : [];
                $branchSummary = $src
                    ? $src->stocks
                        ->when(!empty($branchIds), fn ($c) => $c->whereIn('branch_id', $branchIds))
                        ->map(fn ($s) => ($s->branch?->name ?? $branches->get($s->branch_id, '-')) . ': ' . number_format((float) $s->quantity_on_hand, 0))
                        ->implode(', ')
                    : '-';
                $totalQty = $item->status === 'COMPLETED'
                    ? (float) $item->total_qty_moved
                    : ($src
                        ? (float) $src->stocks
                            ->when(!empty($branchIds), fn ($c) => $c->whereIn('branch_id', $branchIds))
                            ->sum('quantity_on_hand')
                        : 0.0);

                $this->rows[] = [
                    'id' => $item->id,
                    'source_product_id' => $item->source_product_id,
                    'source_sku' => $src?->sku ?? '-',
                    'source_barcode' => $src?->barcode ?? '-',
                    'source_name' => $src?->name ?? '-',
                    'target_product_id' => $item->target_product_id,
                    'target_sku' => $dst?->sku ?? '-',
                    'target_barcode' => $dst?->barcode ?? '-',
                    'target_name' => $dst?->name ?? '-',
                    'target_selling_price' => (float) ($dst?->selling_price ?? 0),
                    'branch_ids' => $branchIds,
                    'branch_summary' => $branchSummary ?: 'Belum ada stok cabang',
                    'total_qty' => $totalQty,
                    'transfer_barcode_as_alias' => (bool) $item->transfer_barcode_as_alias,
                    'discontinue_source' => (bool) $item->discontinue_source,
                    'status' => $item->status,
                    'barcodes_added' => $item->barcodes_added ?? [],
                    'source_new_barcode' => $item->source_new_barcode,
                ];
            }
        } else {
            $this->merge_number = ProductMerge::generateMergeNumber();
            $this->merge_date = now()->format('Y-m-d');
            $this->status = 'DRAFT';
        }
    }

    public function getSourceSearchResultsProperty(): Collection
    {
        $exclude = array_filter(array_merge(
            [$this->pickerTargetId],
            array_column($this->rows, 'source_product_id')
        ));
        return $this->searchProducts($this->sourceSearch, $exclude);
    }

    public function getTargetSearchResultsProperty(): Collection
    {
        $exclude = $this->pickerSourceId ? [$this->pickerSourceId] : [];
        return $this->searchProducts($this->targetSearch, $exclude, onlyActive: true);
    }

    protected function searchProducts(string $term, array $excludeIds = [], bool $onlyActive = false): Collection
    {
        $term = trim($term);
        if (mb_strlen($term) < 2) {
            return collect();
        }

        return Product::query()
            ->when($onlyActive, fn ($q) => $q->where('is_active', true))
            ->when(!empty($excludeIds), fn ($q) => $q->whereNotIn('id', $excludeIds))
            ->where(function ($q) use ($term) {
                $q->where('name', 'like', "%{$term}%")
                    ->orWhere('sku', 'like', "%{$term}%")
                    ->orWhere('barcode', 'like', "%{$term}%")
                    ->orWhereHas('barcodes', fn ($bq) => $bq->where('barcode', 'like', "%{$term}%"));
            })
            ->with(['supplier:id,name', 'stocks.branch:id,name'])
            ->orderByDesc('is_active')
            ->orderBy('name')
            ->limit(12)
            ->get();
    }

    public function selectPickerSource(string $productId): void
    {
        $product = Product::with(['stocks.branch'])->find($productId);
        if (!$product) {
            return;
        }

        $this->pickerSourceId = $product->id;
        $this->sourceSearch = '';
        $this->pickerBranchIds = $product->stocks->pluck('branch_id')->map(fn ($id) => (string) $id)->all();

        if ($this->pickerTargetId === $product->id) {
            $this->pickerTargetId = null;
        }
    }

    public function selectPickerTarget(string $productId): void
    {
        if ($this->pickerSourceId === $productId) {
            Notification::make()->title('Produk tujuan tidak boleh sama dengan produk duplikat')->warning()->send();
            return;
        }
        $this->pickerTargetId = $productId;
        $this->targetSearch = '';
    }

    public function clearPickerSource(): void
    {
        $this->pickerSourceId = null;
        $this->pickerBranchIds = [];
        unset($this->pickerSourceProduct);
    }

    public function clearPickerTarget(): void
    {
        $this->pickerTargetId = null;
        unset($this->pickerTargetProduct);
    }

    public function getPickerSourceProductProperty(): ?Product
    {
        return $this->pickerSourceId ? Product::with(['stocks.branch:id,name'])->find($this->pickerSourceId) : null;
    }

    public function getPickerTargetProductProperty(): ?Product
    {
        return $this->pickerTargetId ? Product::with(['stocks.branch:id,name', 'supplier:id,name'])->find($this->pickerTargetId) : null;
    }

    public function addRowToTable(): void
    {
        if ($this->readOnly) {
            return;
        }

        $src = $this->pickerSourceId ? Product::with(['stocks.branch:id,name'])->find($this->pickerSourceId) : null;
        $dst = $this->pickerTargetId ? Product::with(['stocks.branch:id,name', 'supplier:id,name'])->find($this->pickerTargetId) : null;
        if (!$src || !$dst) {
            Notification::make()->title('Pilih Produk Duplikat dan Produk Global Tujuan dulu')->warning()->send();
            return;
        }

        foreach ($this->rows as $existing) {
            if ($existing['source_product_id'] === $src->id) {
                Notification::make()->title("Produk '{$src->sku}' sudah ada di daftar tabel")->warning()->send();
                return;
            }
        }

        $selectedStocks = $src->stocks->when(!empty($this->pickerBranchIds), fn ($c) => $c->whereIn('branch_id', $this->pickerBranchIds));
        $branchSummary = $selectedStocks->map(fn ($s) => ($s->branch?->name ?? '-') . ': ' . number_format((float) $s->quantity_on_hand, 0))->implode(', ');
        $totalQty = (float) $selectedStocks->sum('quantity_on_hand');

        $this->rows[] = [
            'id' => null,
            'source_product_id' => $src->id,
            'source_sku' => $src->sku,
            'source_barcode' => $src->barcode ?: '-',
            'source_name' => $src->name,
            'target_product_id' => $dst->id,
            'target_sku' => $dst->sku,
            'target_barcode' => $dst->barcode ?: '-',
            'target_name' => $dst->name,
            'target_selling_price' => (float) $dst->selling_price,
            'branch_ids' => $this->pickerBranchIds,
            'branch_summary' => $branchSummary ?: 'Tanpa stok cabang',
            'total_qty' => $totalQty,
            'transfer_barcode_as_alias' => $this->pickerTransferBarcode,
            'discontinue_source' => $this->pickerDiscontinue,
            'status' => 'PENDING',
            'barcodes_added' => [],
            'source_new_barcode' => null,
        ];

        $this->pickerSourceId = null;
        $this->pickerTargetId = null;
        $this->pickerBranchIds = [];
        $this->sourceSearch = '';
        $this->targetSearch = '';
        unset($this->pickerSourceProduct, $this->pickerTargetProduct);

        Notification::make()->title('Ditambahkan ke daftar penggabungan')->success()->send();
    }

    public function removeRow(int $index): void
    {
        if ($this->readOnly || !isset($this->rows[$index])) {
            return;
        }
        array_splice($this->rows, $index, 1);
    }

    public function saveDraft(): void
    {
        if ($this->readOnly) {
            return;
        }

        if (empty($this->rows)) {
            Notification::make()->title('Tambahkan minimal 1 pasangan produk ke tabel')->warning()->send();
            return;
        }

        $merge = $this->persistDraft();

        Notification::make()
            ->title('Draft Penggabungan Disimpan')
            ->body("Dokumen {$merge->merge_number} berhasil disimpan.")
            ->success()
            ->send();

        $this->redirect(ProductMergeResource::getUrl('edit', ['record' => $merge->id]));
    }

    public function processMerge(ProductMergeService $mergeService): void
    {
        if ($this->readOnly) {
            return;
        }

        if (empty($this->rows)) {
            Notification::make()->title('Tambahkan minimal 1 pasangan produk ke tabel')->warning()->send();
            return;
        }

        try {
            $merge = DB::transaction(function () use ($mergeService) {
                $merge = $this->persistDraft();
                $merge->load('items');

                foreach ($merge->items as $item) {
                    if ($item->status === 'COMPLETED') {
                        continue;
                    }
                    $src = Product::findOrFail($item->source_product_id);
                    $dst = Product::findOrFail($item->target_product_id);

                    $res = $mergeService->merge(
                        $src,
                        $dst,
                        is_array($item->branch_ids) ? $item->branch_ids : [],
                        (bool) $item->transfer_barcode_as_alias,
                        (bool) $item->discontinue_source
                    );

                    $item->update([
                        'branches_moved' => $res['branches_moved'],
                        'total_qty_moved' => $res['total_qty_moved'],
                        'barcodes_added' => $res['barcodes_added'],
                        'source_new_barcode' => $res['source_new_barcode'],
                        'status' => 'COMPLETED',
                    ]);
                }

                $merge->update([
                    'status' => 'COMPLETED',
                    'completed_at' => now(),
                ]);

                return $merge;
            });

            Notification::make()
                ->title('Penggabungan Produk Selesai')
                ->body("Dokumen {$merge->merge_number} selesai diproses.")
                ->success()
                ->send();

            $this->redirect(ProductMergeResource::getUrl('view', ['record' => $merge->id]));
        } catch (\Throwable $e) {
            Notification::make()
                ->title('Gagal Memproses Penggabungan')
                ->body($e->getMessage())
                ->danger()
                ->send();
        }
    }

    protected function persistDraft(): ProductMerge
    {
        return DB::transaction(function () {
            if ($this->productMerge && $this->productMerge->exists) {
                $merge = $this->productMerge;
                $merge->update([
                    'merge_date' => $this->merge_date ?: now()->format('Y-m-d'),
                    'notes' => $this->notes ?: null,
                ]);
                $merge->items()->where('status', '!=', 'COMPLETED')->delete();
            } else {
                $merge = ProductMerge::create([
                    'merge_number' => $this->merge_number ?: ProductMerge::generateMergeNumber(),
                    'merge_date' => $this->merge_date ?: now()->format('Y-m-d'),
                    'status' => 'DRAFT',
                    'notes' => $this->notes ?: null,
                    'created_by' => auth()->id(),
                ]);
            }

            foreach ($this->rows as $row) {
                if (($row['status'] ?? 'PENDING') === 'COMPLETED') {
                    continue;
                }
                ProductMergeItem::create([
                    'product_merge_id' => $merge->id,
                    'source_product_id' => $row['source_product_id'],
                    'target_product_id' => $row['target_product_id'],
                    'branch_ids' => $row['branch_ids'] ?? [],
                    'transfer_barcode_as_alias' => (bool) ($row['transfer_barcode_as_alias'] ?? true),
                    'discontinue_source' => (bool) ($row['discontinue_source'] ?? true),
                    'status' => 'PENDING',
                ]);
            }

            $this->productMerge = $merge;
            return $merge;
        });
    }

    public function render()
    {
        return view('livewire.product-merge-editor');
    }
}
