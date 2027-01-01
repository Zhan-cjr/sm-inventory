<?php

namespace App\Livewire;

use Livewire\Component;
use App\Models\Product;
use App\Models\Branch;
use App\Models\StockTransfer;
use App\Models\StockTransferItem;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\DB;

class StockTransferPos extends Component
{
    public $reference_number;
    public $transfer_date;
    public $from_branch_id;
    public $to_branch_id;
    public $notes;
    public $status;
    public $cetak_nota = false;

    public $pricingMode = 'cost'; // 'cost' | 'selling_discount'
    public $sellingDiscountPercent = 15;

    public $visibleColumns = ['barcode', 'name', 'stock_available', 'qty_transfer', 'unit_price', 'subtotal', 'notes'];

    public $searchQuery = '';
    public $cart = [];

    // Summary
    public $totalQty = 0;
    public $totalLines = 0;
    public $grandTotal = 0;

    public $searchResults = [];

    public $stockTransfer;
    public bool $readOnly = false;

    public function mount($stockTransfer = null, bool $readOnly = false)
    {
        $this->readOnly = $readOnly;
        if ($stockTransfer) {
            $this->stockTransfer = $stockTransfer;
            $this->reference_number = $stockTransfer->reference_number;
            $this->transfer_date = $stockTransfer->transfer_date;
            $this->from_branch_id = $stockTransfer->from_branch_id;
            $this->to_branch_id = $stockTransfer->to_branch_id;
            $this->notes = $stockTransfer->notes;
            $this->status = $stockTransfer->status;

            foreach ($stockTransfer->items as $item) {
                // Get available stock
                $availableStock = 0;
                $stock = \App\Models\Stock::where('branch_id', $this->from_branch_id)
                    ->where('product_id', $item->product_id)
                    ->first();
                if ($stock) {
                    $availableStock = $stock->salable_quantity;
                }

                $this->cart[] = [
                    'id' => $item->id,
                    'product_id' => $item->product_id,
                    'sku' => $item->product->sku,
                    'barcode' => $item->product->barcode,
                    'name' => $item->product->name,
                    'stock_available' => $availableStock,
                    'qty_transfer' => $item->quantity,
                    'unit_price' => $item->unit_price,
                    'subtotal' => $item->subtotal,
                    'notes' => $item->notes
                ];
            }
        } else {
            $this->reference_number = 'AUTO-GENERATED';
            $this->transfer_date = date('Y-m-d');
            
            // Dukungan parameter dari Retail Intelligence & Saran Mutasi Antar Cabang
            $reqFrom = request()->query('from_branch_id') ?: request()->query('source_branch_id');
            $reqTo = request()->query('to_branch_id') ?: request()->query('destination_branch_id');
            $userBranchId = auth()->user()?->branch_id;

            $this->from_branch_id = $reqFrom ?: (!empty($userBranchId) ? $userBranchId : \App\Models\Branch::first()?->id);
            $this->to_branch_id = $reqTo ?: null;
            $this->status = 'pending';

            $productId = request()->query('product_id');
            $qty = (int) request()->query('quantity', 1);

            if ($productId && $this->from_branch_id) {
                $product = Product::find($productId);
                if ($product) {
                    $stockRec = \App\Models\Stock::where('branch_id', $this->from_branch_id)
                        ->where('product_id', $product->id)
                        ->first();
                    $availableStock = $stockRec ? $stockRec->salable_quantity : 0;
                    $price = (float) ($product->cost_price_tax ?: $product->cost_price ?: $product->selling_price ?: 0);
                    $qtyToTransfer = $qty > 0 ? $qty : 1;

                    $this->cart[] = [
                        'product_id' => $product->id,
                        'sku' => $product->sku,
                        'barcode' => $product->barcode,
                        'name' => $product->name,
                        'stock_available' => $availableStock,
                        'qty_transfer' => $qtyToTransfer,
                        'unit_price' => $price,
                        'subtotal' => $qtyToTransfer * $price,
                        'notes' => 'Rekomendasi Mutasi Retail Intelligence',
                    ];

                    if (request()->query('print') == '1') {
                        $this->cetak_nota = true;
                    }
                }
            }
        }

        $this->calculateTotals();
    }

    public function updatedFromBranchId($value)
    {
        $this->cart = [];
        $this->calculateTotals();
    }

    public function updatedSearchQuery($value)
    {
        if (empty($this->from_branch_id)) {
            $this->searchResults = [];
            return;
        }

        if (strlen($value) >= 2) {
            // 1. Prioritaskan exact match barcode/SKU
            $exactMatches = Product::query()
                ->select('products.*', 'stocks.quantity_on_hand as branch_stock')
                ->join('stocks', 'stocks.product_id', '=', 'products.id')
                ->where('stocks.branch_id', $this->from_branch_id)
                ->where('stocks.quantity_on_hand', '>', 0)
                ->where('products.is_active', true)
                ->where(function ($q) use ($value) {
                    $q->where('products.barcode', $value)
                      ->orWhere('products.sku', $value)
                      ->orWhereJsonContains('products.metadata->additional_barcodes', $value);
                })
                ->take(10)
                ->get();

            if ($exactMatches->isNotEmpty()) {
                $this->searchResults = $exactMatches;
                return;
            }

            // 2. Jika bukan exact match, cari berdasarkan potongan barcode, SKU, nama, metadata
            $escaped = str_replace(['%', '_'], ['\\%', '\\_'], $value);
            $this->searchResults = Product::query()
                ->select('products.*', 'stocks.quantity_on_hand as branch_stock')
                ->join('stocks', 'stocks.product_id', '=', 'products.id')
                ->where('stocks.branch_id', $this->from_branch_id)
                ->where('stocks.quantity_on_hand', '>', 0)
                ->where('products.is_active', true)
                ->where(function ($q) use ($escaped) {
                    $q->where('products.barcode', 'like', "%{$escaped}%")
                      ->orWhere('products.sku', 'like', "%{$escaped}%")
                      ->orWhere('products.name', 'like', "%{$escaped}%")
                      ->orWhere('products.metadata', 'like', "%{$escaped}%");
                })
                ->orderByRaw("
                    CASE 
                        WHEN products.barcode LIKE ? OR products.sku LIKE ? THEN 1
                        WHEN products.barcode LIKE ? OR products.sku LIKE ? THEN 2
                        WHEN products.name LIKE ? THEN 3
                        ELSE 4
                    END
                ", ["{$escaped}%", "{$escaped}%", "%{$escaped}%", "%{$escaped}%", "{$escaped}%"])
                ->take(20)
                ->get();
        } else {
            $this->searchResults = [];
        }
    }

    public function selectProduct($productId)
    {
        if (empty($this->from_branch_id)) {
            Notification::make()->title('Pilih Cabang Pengirim terlebih dahulu!')->warning()->send();
            return;
        }

        $product = Product::query()
            ->select('products.*')
            ->join('stocks', 'stocks.product_id', '=', 'products.id')
            ->where('stocks.branch_id', $this->from_branch_id)
            ->where('products.is_active', true)
            ->where('products.id', $productId)
            ->first();

        if ($product) {
            $this->addItemToCart($product);
            $this->searchQuery = '';
            $this->searchResults = [];
            $this->dispatch('item-added', index: count($this->cart) - 1);
        }
    }

    public function searchProduct()
    {
        if (!$this->from_branch_id) {
            Notification::make()->title('Pilih Cabang Pengirim terlebih dahulu!')->warning()->send();
            return;
        }

        if (strlen($this->searchQuery) > 0) {
            $queryStr = trim((string) $this->searchQuery);
            $product = Product::query()
                ->select('products.*')
                ->join('stocks', 'stocks.product_id', '=', 'products.id')
                ->where('stocks.branch_id', $this->from_branch_id)
                ->where('stocks.quantity_on_hand', '>', 0)
                ->where('products.is_active', true)
                ->where(function ($q) use ($queryStr) {
                    $q->where('products.barcode', $queryStr)
                      ->orWhere('products.sku', $queryStr)
                      ->orWhereJsonContains('products.metadata->additional_barcodes', $queryStr);
                })
                ->first();

            if (!$product) {
                $escaped = str_replace(['%', '_'], ['\\%', '\\_'], $queryStr);
                $product = Product::query()
                    ->select('products.*')
                    ->join('stocks', 'stocks.product_id', '=', 'products.id')
                    ->where('stocks.branch_id', $this->from_branch_id)
                    ->where('stocks.quantity_on_hand', '>', 0)
                    ->where('products.is_active', true)
                    ->where(function ($q) use ($escaped) {
                        $q->where('products.barcode', 'like', "%{$escaped}%")
                          ->orWhere('products.sku', 'like', "%{$escaped}%")
                          ->orWhere('products.name', 'like', "%{$escaped}%")
                          ->orWhere('products.metadata', 'like', "%{$escaped}%");
                    })
                    ->orderByRaw("
                        CASE 
                            WHEN products.barcode LIKE ? OR products.sku LIKE ? THEN 1
                            WHEN products.barcode LIKE ? OR products.sku LIKE ? THEN 2
                            WHEN products.name LIKE ? THEN 3
                            ELSE 4
                        END
                    ", ["{$escaped}%", "{$escaped}%", "%{$escaped}%", "%{$escaped}%", "{$escaped}%"])
                    ->first();
            }

            if ($product) {
                $this->addItemToCart($product);
                $this->searchQuery = '';
                $this->searchResults = [];
                $this->dispatch('item-added', index: count($this->cart) - 1);
            } else {
                Notification::make()->title('Produk aktif tidak ditemukan atau stok kosong di cabang pengirim!')->warning()->send();
            }
        }
    }

    public function addItemToCart($product)
    {
        $existingIndex = collect($this->cart)->search(fn($item) => $item['product_id'] == $product->id);

        $stock = \App\Models\Stock::where('branch_id', $this->from_branch_id)
            ->where('product_id', $product->id)
            ->first();
        
        $availableStock = $stock ? $stock->salable_quantity : 0;

        if ($existingIndex !== false) {
            if ($this->cart[$existingIndex]['qty_transfer'] + 1 > $availableStock) {
                Notification::make()->title('Kuantitas melebihi stok yang tersedia!')->danger()->send();
                return;
            }
            $this->cart[$existingIndex]['qty_transfer']++;
            $this->recalculateRow($existingIndex);
            $this->dispatch('item-added', index: $existingIndex);
        } else {
            if (1 > $availableStock) {
                Notification::make()->title('Stok barang kosong di cabang pengirim!')->danger()->send();
                return;
            }
            $unitPrice = $this->resolveTransferUnitPrice($product, $stock);
            $this->cart[] = [
                'product_id' => $product->id,
                'sku' => $product->sku,
                'barcode' => $product->barcode,
                'name' => $product->name,
                'stock_available' => $availableStock,
                'qty_transfer' => 1,
                'unit_price' => $unitPrice,
                'subtotal' => $unitPrice,
                'notes' => ''
            ];
        }

        $this->calculateTotals();
    }

    protected function resolveTransferUnitPrice($product, $stock = null): float
    {
        if ($this->pricingMode === 'selling_discount') {
            $sellingPrice = (float) (($stock?->selling_price ?? 0) > 0 ? $stock->selling_price : ($product?->selling_price ?? 0));
            $discount = max(0.0, min(100.0, (float) $this->sellingDiscountPercent));
            return round($sellingPrice * (1 - ($discount / 100)), 0);
        }

        return (float) (($stock?->cost_price ?? 0) > 0 ? $stock->cost_price : ($product?->cost_price ?? 0));
    }

    public function applyPricingScheme(): void
    {
        if (empty($this->cart)) {
            return;
        }

        $productIds = collect($this->cart)->pluck('product_id')->unique()->filter()->all();
        $products = Product::whereIn('id', $productIds)->get()->keyBy('id');
        $stocks = \App\Models\Stock::where('branch_id', $this->from_branch_id)
            ->whereIn('product_id', $productIds)
            ->get()
            ->keyBy('product_id');

        foreach ($this->cart as $index => $row) {
            $product = $products->get($row['product_id']);
            if (!$product) {
                continue;
            }
            $stock = $stocks->get($row['product_id']);
            $this->cart[$index]['unit_price'] = $this->resolveTransferUnitPrice($product, $stock);
            $this->recalculateRow($index);
        }

        $this->calculateTotals();

        $label = $this->pricingMode === 'selling_discount'
            ? "Harga Jual - {$this->sellingDiscountPercent}%"
            : 'Harga Beli / HPP';
        Notification::make()->title("Skema harga diterapkan: {$label}")->success()->send();
    }

    public function checkQty($index)
    {
        $qty = (float) $this->cart[$index]['qty_transfer'];
        $available = (float) $this->cart[$index]['stock_available'];
        
        if ($qty > $available) {
            Notification::make()->title("Kuantitas melebihi stok tersedia ({$available})")->danger()->send();
            $this->cart[$index]['qty_transfer'] = $available;
        } elseif ($qty <= 0) {
            $this->cart[$index]['qty_transfer'] = 1;
        }
        
        $this->recalculateRow($index);
        $this->calculateTotals();
    }

    public function recalculateRow($index)
    {
        $item = $this->cart[$index];
        $qty = (float) $item['qty_transfer'];
        $price = (float) $item['unit_price'];
        
        $subtotal = $qty * $price;
        $this->cart[$index]['subtotal'] = round($subtotal, 2);
    }

    public function updateRow($index, $field, $value)
    {
        $this->cart[$index][$field] = $value;
        if ($field === 'qty_transfer') {
            $this->checkQty($index);
        } else if ($field === 'unit_price') {
            $this->recalculateRow($index);
            $this->calculateTotals();
        }
    }

    public function removeItem($index)
    {
        unset($this->cart[$index]);
        $this->cart = array_values($this->cart); // Re-index
        $this->calculateTotals();
    }

    public function calculateTotals()
    {
        $this->totalLines = count($this->cart);
        $this->totalQty = collect($this->cart)->sum('qty_transfer');
        $this->grandTotal = collect($this->cart)->sum('subtotal');
    }

    public function save()
    {
        if ($this->readOnly) {
            return;
        }

        if ($this->stockTransfer && !in_array($this->stockTransfer->status, ['pending', 'rejected'])) {
            Notification::make()->title('Mutasi yang sudah dikirim atau diterima tidak dapat diubah isinya.')->danger()->send();
            return;
        }

        $rules = [
            'from_branch_id' => 'required',
            'to_branch_id' => 'required|different:from_branch_id',
            'transfer_date' => 'required|date',
        ];
        if ($this->stockTransfer) {
            $rules['reference_number'] = 'required|unique:stock_transfers,reference_number,' . $this->stockTransfer->id;
        }
        $this->validate($rules, [
            'to_branch_id.different' => 'Cabang asal dan tujuan tidak boleh sama.',
        ]);

        if (empty($this->cart)) {
            Notification::make()->title('Keranjang kosong!')->danger()->send();
            return;
        }

        $lock = \Illuminate\Support\Facades\Cache::lock('trf_save_' . (auth()->id() ?: request()->ip()), 15);
        if (!$lock->get()) {
            Notification::make()->title('Proses simpan mutasi sedang berjalan, mohon tunggu...')->warning()->send();
            return;
        }

        try {
            $st = null;
            $noChanges = false;
            DB::transaction(function () use (&$st, &$noChanges) {
                $refNo = $this->stockTransfer
                    ? $this->stockTransfer->reference_number
                    : \App\Services\DocumentNumberService::generate('TRF', 'stock_transfers', 'reference_number', $this->from_branch_id, $this->transfer_date);
                $this->reference_number = $refNo;

                $data = [
                    'reference_number' => $refNo,
                'from_branch_id' => $this->from_branch_id,
                'to_branch_id' => $this->to_branch_id,
                'transfer_date' => $this->transfer_date,
                'status' => $this->status ?? 'pending',
                'notes' => $this->notes,
                'total_amount' => $this->grandTotal,
                'created_by' => auth()->id(),
            ];

            if ($this->stockTransfer) {
                unset($data['created_by']);
                $headerChanged = $this->hasHeaderChanges($this->stockTransfer, $data);
                $oldItems = $this->stockTransfer->items()->get()->keyBy('id');

                $incomingIds = collect($this->cart)->pluck('id')->filter()->all();
                $deletedItems = $oldItems->filter(fn ($old) => !in_array($old->id, $incomingIds));

                $toCreate = [];
                $toUpdate = [];
                $anyItemMutated = $deletedItems->isNotEmpty();

                foreach ($this->cart as $item) {
                    $payload = [
                        'product_id' => $item['product_id'],
                        'quantity' => $item['qty_transfer'],
                        'unit_price' => $item['unit_price'],
                        'subtotal' => $item['subtotal'],
                        'notes' => $item['notes'] ?? null,
                    ];

                    $itemId = $item['id'] ?? null;
                    $oldItem = $itemId ? $oldItems->get($itemId) : null;

                    if (!$oldItem) {
                        $toCreate[] = $payload;
                        $anyItemMutated = true;
                    } elseif ((string) $oldItem->product_id !== (string) $payload['product_id']) {
                        $deletedItems->put($oldItem->id, $oldItem);
                        $toCreate[] = $payload;
                        $anyItemMutated = true;
                    } elseif ($this->hasItemChanged($oldItem, $payload)) {
                        $toUpdate[] = ['model' => $oldItem, 'payload' => $payload];
                        $anyItemMutated = true;
                    }
                }

                if (!$headerChanged && !$anyItemMutated) {
                    $noChanges = true;
                    return;
                }

                if ($headerChanged) {
                    $this->stockTransfer->update($data);
                }
                $st = $this->stockTransfer;

                foreach ($deletedItems as $oldItem) {
                    $oldItem->delete();
                }

                foreach ($toUpdate as $pair) {
                    $pair['model']->update($pair['payload']);
                }

                foreach ($toCreate as $payload) {
                    StockTransferItem::create(array_merge(['stock_transfer_id' => $st->id], $payload));
                }
            } else {
                $st = StockTransfer::create($data);

                foreach ($this->cart as $item) {
                    StockTransferItem::create([
                        'stock_transfer_id' => $st->id,
                        'product_id' => $item['product_id'],
                        'quantity' => $item['qty_transfer'],
                        'unit_price' => $item['unit_price'],
                        'subtotal' => $item['subtotal'],
                        'notes' => $item['notes']
                    ]);
                }
            }
        });

            if ($noChanges) {
                Notification::make()->title('Tidak ada perubahan data.')->info()->send();
                return redirect()->to(route('filament.admin.resources.stock-transfers.index'));
            }

            Notification::make()->title('Mutasi Stok berhasil disimpan.')->success()->send();
            
            if ($this->cetak_nota && $st) {
                $printUrl = route('print.document', ['type' => 'transfer', 'ids' => [$st->id]]);
                $indexUrl = route('filament.admin.resources.stock-transfers.index');
                $this->js("window.open('{$printUrl}', '_blank'); window.location.href = '{$indexUrl}';");
                return;
            }
            
            return redirect()->to(route('filament.admin.resources.stock-transfers.index'));
        } finally {
            try {
                $lock->release();
            } catch (\Throwable $e) {
            }
        }
    }

    private function hasHeaderChanges(StockTransfer $st, array $data): bool
    {
        foreach (['reference_number', 'from_branch_id', 'to_branch_id', 'status', 'notes'] as $field) {
            if ((string) ($st->{$field} ?? '') !== (string) ($data[$field] ?? '')) {
                return true;
            }
        }

        $oldDate = $st->transfer_date instanceof \Carbon\CarbonInterface
            ? $st->transfer_date->format('Y-m-d')
            : (string) ($st->transfer_date ?? '');
        if ($oldDate !== (string) ($data['transfer_date'] ?? '')) {
            return true;
        }

        if (abs((float) ($st->total_amount ?? 0) - (float) ($data['total_amount'] ?? 0)) > 0.01) {
            return true;
        }

        return false;
    }

    private function hasItemChanged(StockTransferItem $oldItem, array $payload): bool
    {
        if ((int) $oldItem->quantity !== (int) $payload['quantity']) {
            return true;
        }
        if (abs((float) $oldItem->unit_price - (float) $payload['unit_price']) > 0.01
            || abs((float) $oldItem->subtotal - (float) $payload['subtotal']) > 0.01) {
            return true;
        }
        if ((string) ($oldItem->notes ?? '') !== (string) ($payload['notes'] ?? '')) {
            return true;
        }

        return false;
    }

    public function render()
    {
        return view('livewire.stock-transfer-pos', [
            'branches' => Branch::orderBy('name')->get(),
            'destinationBranches' => Branch::withLegacy()->orderBy('is_legacy_system')->orderBy('name')->get(),
        ]);
    }
}


