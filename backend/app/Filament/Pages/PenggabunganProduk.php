<?php

namespace App\Filament\Pages;

use App\Models\Product;
use App\Models\Stock;
use App\Services\ProductMergeService;
use BezhanSalleh\FilamentShield\Traits\HasPageShield;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Support\Collection;

class PenggabunganProduk extends Page
{
    use HasPageShield;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-arrows-right-left';
    protected static ?string $navigationLabel = 'Penggabungan Produk';
    protected static ?string $title = 'Penggabungan Produk Duplikat';
    protected static \UnitEnum|string|null $navigationGroup = 'PERSEDIAAN';
    protected static ?int $navigationSort = 16;
    protected static ?string $slug = 'penggabungan-produk';

    protected string $view = 'filament.pages.penggabungan-produk';

    public string $sourceSearch = '';
    public string $targetSearch = '';

    public ?string $sourceProductId = null;
    public ?string $targetProductId = null;

    /** @var array<string> */
    public array $selectedBranchIds = [];

    public bool $transferBarcodeAsAlias = true;
    public bool $discontinueSource = true;

    public ?array $lastMergeResult = null;

    public function getSourceSearchResultsProperty(): Collection
    {
        return $this->searchProducts($this->sourceSearch, $this->targetProductId);
    }

    public function getTargetSearchResultsProperty(): Collection
    {
        return $this->searchProducts($this->targetSearch, $this->sourceProductId, onlyActive: true);
    }

    protected function searchProducts(string $term, ?string $excludeId = null, bool $onlyActive = false): Collection
    {
        $term = trim($term);
        if (mb_strlen($term) < 2) {
            return collect();
        }

        return Product::query()
            ->when($onlyActive, fn ($q) => $q->where('is_active', true))
            ->when($excludeId, fn ($q) => $q->where('id', '!=', $excludeId))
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

    public function selectSourceProduct(string $productId): void
    {
        $product = Product::with(['stocks.branch', 'supplier', 'barcodes'])->find($productId);
        if (!$product) {
            return;
        }

        $this->sourceProductId = $product->id;
        $this->sourceSearch = '';
        $this->lastMergeResult = null;
        $this->selectedBranchIds = $product->stocks->pluck('branch_id')->map(fn ($id) => (string) $id)->all();

        if ($this->targetProductId === $product->id) {
            $this->targetProductId = null;
        }
    }

    public function selectTargetProduct(string $productId): void
    {
        $product = Product::with(['stocks.branch', 'supplier', 'barcodes'])->find($productId);
        if (!$product) {
            return;
        }

        if ($this->sourceProductId === $product->id) {
            Notification::make()
                ->title('Produk tujuan tidak boleh sama dengan produk duplikat')
                ->warning()
                ->send();
            return;
        }

        $this->targetProductId = $product->id;
        $this->targetSearch = '';
        $this->lastMergeResult = null;
    }

    public function clearSource(): void
    {
        $this->sourceProductId = null;
        $this->selectedBranchIds = [];
    }

    public function clearTarget(): void
    {
        $this->targetProductId = null;
    }

    public function getSourceProductProperty(): ?Product
    {
        if (!$this->sourceProductId) {
            return null;
        }

        return Product::with(['stocks.branch:id,name', 'supplier:id,name', 'barcodes'])->find($this->sourceProductId);
    }

    public function getTargetProductProperty(): ?Product
    {
        if (!$this->targetProductId) {
            return null;
        }

        return Product::with(['stocks.branch:id,name', 'supplier:id,name', 'barcodes'])->find($this->targetProductId);
    }

    public function getSourcePlaceholderBarcodePreviewProperty(): ?string
    {
        $source = $this->sourceProduct;
        if (!$source) {
            return null;
        }
        $candidate = trim((string) preg_replace('/^SKU-/i', '', trim((string) $source->sku)));
        if ($candidate === '' || strtolower($candidate) === strtolower(trim((string) $source->sku))) {
            return null;
        }
        return $candidate;
    }

    public function executeMerge(ProductMergeService $mergeService): void
    {
        $source = $this->sourceProduct;
        $target = $this->targetProduct;

        if (!$source || !$target) {
            Notification::make()
                ->title('Pilih Produk Duplikat dan Produk Global Tujuan terlebih dahulu')
                ->danger()
                ->send();
            return;
        }

        try {
            $result = $mergeService->merge(
                $source,
                $target,
                $this->selectedBranchIds,
                $this->transferBarcodeAsAlias,
                $this->discontinueSource
            );

            $this->lastMergeResult = array_merge($result, [
                'source_sku' => $source->sku,
                'source_name' => $source->name,
                'target_sku' => $target->sku,
                'target_name' => $target->name,
            ]);

            $this->sourceProductId = null;
            $this->targetProductId = null;
            $this->selectedBranchIds = [];

            Notification::make()
                ->title('Penggabungan Produk Berhasil')
                ->body("{$result['branches_moved']} cabang dipindahkan (total qty: " . number_format($result['total_qty_moved'], 0) . ").")
                ->success()
                ->send();
        } catch (\Throwable $e) {
            Notification::make()
                ->title('Gagal Menggabungkan Produk')
                ->body($e->getMessage())
                ->danger()
                ->send();
        }
    }
}
