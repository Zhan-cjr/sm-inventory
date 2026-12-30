<?php

namespace App\Livewire;

use Livewire\Component;
use App\Models\Product;
use App\Models\Supplier;
use App\Models\Branch;
use App\Models\Stock;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\PurchaseReturnItem;
use App\Models\StockAdjustmentItem;
use App\Models\AdjustmentReason;
use App\Models\GoodsReceiptItem;
use App\Models\TransactionItem;
use App\Models\ProductMonthlySalesHistory;
use Filament\Notifications\Notification;
use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Carbon\Carbon;
use Livewire\WithFileUploads;
use App\Services\PromoParserService;

class PurchaseOrderPos extends Component implements HasActions, HasForms
{
    use InteractsWithActions;
    use InteractsWithForms;
    use Traits\HasPosDraft;
    use WithFileUploads;

    public $po_number;
    public $po_date;
    public $expired_date;
    public $faktur;
    public $branch_id;
    public $notes;
    public $supplier_id;
    public $supplier_division_id;
    public $include_tax = false;
    public $tax_amount = 0;
    public $cetak_nota = false;

    public $visibleColumns = ['barcode', 'name', 'avg_bln', 'avg_minggu', 'stock', 'last_return', 'qty_saran', 'qty', 'unit_cost', 'discount_1', 'subtotal'];

    public $searchQuery = '';
    public $cart = [];

    // Summary
    public $totalQty = 0;
    public $totalLines = 0;
    public $subtotal = 0;
    public $discount_subtotal = 0;
    public $discount_subtotal_type = 'nominal'; // 'percent' or 'nominal'
    public $grandTotal = 0;
    public $lastSaranMethod = null; // 'minmax' atau 'sales'

    public $showZeroQtyModal = false;
    public $zeroQtyProductNames = '';

    public $showOverOrderModal = false;
    public $overOrderReason = '';
    public $overOrderProducts = [];
    public $bulkReasonCode = '';
    public $bulkReasonNote = '';

    public bool $showDuplicatePoModal = false;
    public string $duplicatePoNumber = '';
    public bool $forceDuplicateSave = false;

    public bool $showApprovalDecisionModal = false;
    public string $approvalDecisionAction = 'approve';
    public string $approvalDecisionNotes = '';

    public bool $showStockCardModal = false;
    public ?string $stockCardProductId = null;
    public string $stockCardProductName = '';

    public const OVER_ORDER_REASON_PRESETS = [
        'CARTON_PACK' => '📦 Pembulatan Kemasan Dus / Karton dari Pabrik',
        'PROMO_SUPPLIER' => '🏷️ Promo Supplier (Diskon Ekstra / Bonus Barang)',
        'CUSTOMER_REQUEST' => '🤝 Pesanan Khusus Pelanggan / Borongan / Acara',
        'SALES_SPIKE' => '🎉 Antisipasi Lonjakan Pembeli (Gajian / Hari Libur / Akhir Pekan)',
        'VENDOR_MOQ' => '🚚 Syarat Minimal Order dari Supplier (Bebas Ongkir)',
        'SUPPLY_SHORTAGE' => '⚠️ Pasokan Barang Sedang Langka / Sering Kosong dari Pabrik',
        'SHELF_DISPLAY' => '🛍️ Kebutuhan Pajangan Rak Toko agar Terlihat Penuh',
        'OTHER' => '📝 Alasan Lainnya (Tuliskan pada catatan)',
    ];

    public function getOverOrderReasonPresetsProperty(): array
    {
        return self::OVER_ORDER_REASON_PRESETS;
    }

    public $searchResults = [];

    public $purchaseOrder;
    public bool $readOnly = false;

    // --- PROMO SUPPLIER IMPORT & PASTE ---
    public $showPromoModal = false;
    public $promoSource = 'excel'; // 'excel' or 'text'
    public $promoFile;
    public $promoText = '';
    public $excelSheets = [];
    public $selectedSheet = '';
    public $excelColumns = [];
    public $selectedBarcodeCol = 'A';
    public $selectedPromoCol = 'D';
    public $selectedNameCol = 'C';
    public $startRow = 4;
    public $parsedPromoItems = [];
    public $promoFilterTab = 'all'; // 'all', 'need_order', 'cart_only'
    public $updateExistingCartOnly = false;
    public $promoErrorMessage = '';

    protected $branchEarliestLiveDates = [];

    protected function getBranchEarliestLiveDate(?string $branchId): ?Carbon
    {
        if (!$branchId) return null;
        if (!array_key_exists($branchId, $this->branchEarliestLiveDates)) {
            $earliestTx = \Illuminate\Support\Facades\DB::table('transactions')
                ->where('branch_id', $branchId)
                ->where(function ($q) {
                    $q->where('is_voided', 0)->orWhereNull('is_voided');
                })
                ->min('created_at');
            $this->branchEarliestLiveDates[$branchId] = $earliestTx ? Carbon::parse($earliestTx) : null;
        }
        return $this->branchEarliestLiveDates[$branchId];
    }

    public function mount($purchaseOrder = null, bool $readOnly = false)
    {
        $this->readOnly = $readOnly;
        if ($purchaseOrder) {
            $this->purchaseOrder = $purchaseOrder;
            
            $this->po_number = $purchaseOrder->po_number;
            $this->po_date = $purchaseOrder->po_date;
            $this->expired_date = $purchaseOrder->expired_date;
            $this->faktur = $purchaseOrder->faktur;
            $this->branch_id = $purchaseOrder->branch_id;
            $this->notes = $purchaseOrder->notes;
            $this->supplier_id = $purchaseOrder->supplier_id;
            $this->supplier_division_id = $purchaseOrder->supplier_division_id;
            $this->include_tax = $purchaseOrder->include_tax;
            $this->tax_amount = $purchaseOrder->tax_amount;
            $this->overOrderReason = $purchaseOrder->over_order_reason ?? '';

            $items = \App\Models\PurchaseOrderItem::where('purchase_order_id', $purchaseOrder->id)->with('product')->get();
            $this->prefetchCartMetrics($items->pluck('product_id')->all(), $this->branch_id);
            foreach ($items as $item) {
                if (!$item->product) continue;

                $cartItem = $this->resolveCartItemData(
                    $item->product,
                    $this->branch_id,
                    (float)$item->quantity_ordered,
                    (float)($item->quantity_suggested ?? 0),
                    (float)$item->unit_cost,
                    [
                        'discount_1' => (float)$item->discount_1,
                        'discount_2' => (float)$item->discount_2,
                        'discount_3' => (float)$item->discount_3,
                    ],
                    (float)$item->subtotal,
                    $item->promo_note,
                    $item->sales_30d !== null ? (float)$item->sales_30d : null
                );
                $cartItem['id'] = $item->id;
                $cartItem['over_order_reason'] = $item->over_order_reason;
                $cartItem['is_flagged_rejected'] = (bool) $item->is_flagged_rejected;
                $cartItem['approver_reject_note'] = $item->approver_reject_note;
                $cartItem['revision_status'] = $item->revision_status;
                $cartItem['previous_qty'] = $item->previous_qty !== null ? (float) $item->previous_qty : null;
                $cartItem['previous_reject_note'] = $item->previous_reject_note;
                $this->cart[] = $cartItem;
            }
        } else {
            $this->po_number = 'AUTO-GENERATED';
            $this->po_date = date('Y-m-d');
            $this->branch_id = auth()->user()->branch_id ?? \App\Models\Branch::first()?->id;

            // Load draft if not editing existing PO
            $this->loadDraft();
            // Ensure stale cached draft never restores an old po_number or stale date
            $this->po_number = 'AUTO-GENERATED';
            $this->po_date = date('Y-m-d');
        }

        $this->calculateTotals();
    }

    public function dehydrate()
    {
        $this->saveDraft();
    }

    public function updatedSearchQuery($value)
    {
        $value = trim((string) $value);
        if (empty($this->branch_id) || strlen($value) < 2) {
            $this->searchResults = [];
            return;
        }

        // 1. Prioritaskan exact match barcode/SKU di database yang terdaftar di cabang ini
        $exactMatches = Product::query()
            ->where('is_active', true)
            ->whereHas('stocks', fn($sq) => $sq->where('branch_id', $this->branch_id))
            ->where(function ($q) use ($value) {
                $q->where('barcode', $value)
                  ->orWhere('sku', $value)
                  ->orWhereJsonContains('metadata->additional_barcodes', $value);
            })
            ->take(10)
            ->get();

        if ($exactMatches->isNotEmpty()) {
            $this->searchResults = $exactMatches;
            return;
        }

        // 2. Jika bukan exact match, cari berdasarkan potongan barcode (awal/tengah/akhir), SKU, nama, atau metadata
        $escaped = str_replace(['%', '_'], ['\\%', '\\_'], $value);
        $this->searchResults = Product::query()
            ->where('is_active', true)
            ->whereHas('stocks', fn($sq) => $sq->where('branch_id', $this->branch_id))
            ->where(function ($q) use ($escaped) {
                $q->where('barcode', 'like', "%{$escaped}%")
                  ->orWhere('sku', 'like', "%{$escaped}%")
                  ->orWhere('name', 'like', "%{$escaped}%")
                  ->orWhere('metadata', 'like', "%{$escaped}%");
            })
            ->orderByRaw("
                CASE 
                    WHEN barcode LIKE ? OR sku LIKE ? THEN 1
                    WHEN barcode LIKE ? OR sku LIKE ? THEN 2
                    WHEN name LIKE ? THEN 3
                    ELSE 4
                END
            ", ["{$escaped}%", "{$escaped}%", "%{$escaped}%", "%{$escaped}%", "{$escaped}%"])
            ->take(20)
            ->get();
    }

    public function updatedSupplierId($value)
    {
        if ($this->purchaseOrder) {
            $this->supplier_id = $this->purchaseOrder->supplier_id;
            Notification::make()->title('Supplier tidak dapat diubah saat mengedit PO.')->warning()->send();
            return;
        }

        $this->supplier_division_id = null;
        $this->lastSaranMethod = null;
        $this->cart = [];
        $this->calculateTotals();
        
        $supplier = Supplier::find($value);
        if ($supplier && $this->po_date && $supplier->default_po_expired_days > 0) {
            $this->expired_date = \App\Services\BusinessDayService::addBusinessDays($this->po_date, (int) $supplier->default_po_expired_days)->format('Y-m-d');
        } else {
            $this->expired_date = null;
        }
    }

    public function updatedSupplierDivisionId($value)
    {
        $this->lastSaranMethod = null;
    }

    public function updatedPoDate($value)
    {
        if ($this->supplier_id && $value) {
            $supplier = Supplier::find($this->supplier_id);
            if ($supplier && $supplier->default_po_expired_days > 0) {
                $this->expired_date = \App\Services\BusinessDayService::addBusinessDays($value, (int) $supplier->default_po_expired_days)->format('Y-m-d');
            }
        }
    }

    public function selectProduct($productId)
    {
        if (empty($this->branch_id)) {
            Notification::make()->title('Pilih Lokasi Cabang terlebih dahulu!')->warning()->send();
            return;
        }

        $product = Product::query()
            ->where('is_active', true)
            ->where('id', $productId)
            ->whereHas('stocks', fn($sq) => $sq->where('branch_id', $this->branch_id))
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
        if (empty($this->branch_id)) {
            Notification::make()->title('Pilih Lokasi Cabang terlebih dahulu!')->warning()->send();
            return;
        }

        $queryStr = trim((string) $this->searchQuery);
        if (strlen($queryStr) > 0) {
            // 1. Prioritaskan Exact Match langsung dari database yang terdaftar di cabang ini
            $product = Product::query()
                ->where('is_active', true)
                ->whereHas('stocks', fn($sq) => $sq->where('branch_id', $this->branch_id))
                ->where(function ($q) use ($queryStr) {
                    $q->where('barcode', $queryStr)
                      ->orWhere('sku', $queryStr)
                      ->orWhereJsonContains('metadata->additional_barcodes', $queryStr);
                })
                ->first();

            // 2. Jika bukan exact match, gunakan pencarian parsial (awalan / potongan barcode, SKU, nama)
            if (!$product) {
                $escaped = str_replace(['%', '_'], ['\\%', '\\_'], $queryStr);
                $product = Product::query()
                    ->where('is_active', true)
                    ->whereHas('stocks', fn($sq) => $sq->where('branch_id', $this->branch_id))
                    ->where(function ($q) use ($escaped) {
                        $q->where('barcode', 'like', "%{$escaped}%")
                          ->orWhere('sku', 'like', "%{$escaped}%")
                          ->orWhere('name', 'like', "%{$escaped}%")
                          ->orWhere('metadata', 'like', "%{$escaped}%");
                    })
                    ->orderByRaw("
                        CASE 
                            WHEN barcode LIKE ? OR sku LIKE ? THEN 1
                            WHEN barcode LIKE ? OR sku LIKE ? THEN 2
                            WHEN name LIKE ? THEN 3
                            ELSE 4
                        END
                    ", ["{$escaped}%", "{$escaped}%", "%{$escaped}%", "%{$escaped}%", "{$escaped}%"])
                    ->first();
            }

            if ($product) {
                $this->addItemToCart($product);
                $this->searchQuery = '';
                $this->searchResults = [];
                
                // Dispatch event to focus the new row's Qty input
                $this->dispatch('item-added', index: count($this->cart) - 1);
            } else {
                Notification::make()->title('Produk aktif tidak ditemukan untuk cabang ini!')->warning()->send();
            }
        }
    }

    public function addItemToCart($product)
    {
        $existingIndex = collect($this->cart)->search(fn($item) => $item['product_id'] == $product->id);

        if ($existingIndex !== false) {
            $this->cart[$existingIndex]['qty']++;
            $this->recalculateRow($existingIndex);
            
            // Dispatch event to focus the row's Qty input
            $this->dispatch('item-added', index: $existingIndex);
        } else {
            $this->cart[] = $this->resolveCartItemData($product, $this->branch_id, 1, 0);
        }

        $this->calculateTotals();
    }

    public function updateRow($index, $field, $value)
    {
        $this->cart[$index][$field] = $value;
        if ($field === 'qty') {
            $cartonSize = (int)($this->cart[$index]['carton_size'] ?? 0);
            if ($cartonSize > 1 && ((float)$value > 0) && (((int)$value % $cartonSize) !== 0)) {
                $this->cart[$index]['is_carton_rounded'] = false;
            }
        }
        $this->recalculateRow($index);
        $this->calculateTotals();
    }

    public function removeItem($index)
    {
        unset($this->cart[$index]);
        $this->cart = array_values($this->cart); // Re-index
        $this->calculateTotals();
    }

    public function recalculateRow($index)
    {
        $item = $this->cart[$index];
        $qty = (float) $item['qty'];
        $cost = (float) $item['unit_cost'];
        
        $baseTotal = $qty * $cost;
        
        // Apply tiered discounts
        $d1 = $baseTotal * ($item['discount_1'] / 100);
        $t1 = $baseTotal - $d1;
        
        $d2 = $t1 * ($item['discount_2'] / 100);
        $t2 = $t1 - $d2;
        
        $d3 = $t2 * ($item['discount_3'] / 100);
        $subtotal = $t2 - $d3;

        $this->cart[$index]['subtotal'] = round($subtotal, 2);
        $this->calculateTotals();
    }

    public function updatedIncludeTax()
    {
        $this->calculateTotals();
    }

    public function updatedTaxAmount()
    {
        $this->grandTotal = $this->subtotal + (float) $this->tax_amount;
    }

    public function applySaranOrder($method)
    {
        if (!$this->supplier_id) {
            Notification::make()->title('Pilih Supplier terlebih dahulu!')->warning()->send();
            return;
        }

        // Kosongkan keranjang terlebih dahulu agar saran sebelumnya tidak bertumpuk
        $this->cart = [];
        $addedCount = 0;

        if ($method === 'sales') {
            $this->lastSaranMethod = 'sales';
            $service = app(\App\Services\SuggestedOrderService::class);
            $suggestions = $service->calculateForBranch($this->branch_id, [
                'supplier_id' => $this->supplier_id,
                'supplier_division_id' => $this->supplier_division_id,
            ]);
            
            $suggestedIds = collect($suggestions)
                ->filter(fn ($s) => ($s['suggested_qty'] ?? 0) > 0)
                ->pluck('product_id')
                ->unique()
                ->values()
                ->all();
            $productsById = Product::whereIn('id', $suggestedIds)->get()->keyBy('id');
            $this->prefetchCartMetrics($suggestedIds, $this->branch_id);

            foreach ($suggestions as $suggestion) {
                if ($suggestion['suggested_qty'] > 0) {
                    $product = $productsById[$suggestion['product_id']] ?? null;
                    if ($product) {
                        $this->addItemWithQty($product, $suggestion['suggested_qty'], null, $suggestion['suggested_qty']);
                        $addedCount++;
                    }
                }
            }
        } else {
            $this->lastSaranMethod = 'minmax';

            // Min-Max Method: Query items registered in stocks for THIS branch with effective supplier
            $branchStocks = \App\Models\Stock::where('branch_id', $this->branch_id)
                ->where('is_active', true)
                ->where(function ($q) {
                    $q->where(function ($sq) {
                        $sq->where('stocks.supplier_id', $this->supplier_id);
                        if ($this->supplier_division_id) {
                            $sq->where('stocks.supplier_division_id', $this->supplier_division_id);
                        }
                    })->orWhere(function ($sq) {
                        $sq->whereNull('stocks.supplier_id')
                           ->whereHas('product', function ($pq) {
                               $pq->where('supplier_id', $this->supplier_id)->where('is_active', true);
                               if ($this->supplier_division_id) {
                                   $pq->where('supplier_division_id', $this->supplier_division_id);
                               }
                           });
                    });
                })
                ->with('product')
                ->get();

            $this->prefetchCartMetrics($branchStocks->pluck('product_id')->all(), $this->branch_id);

            // Ambil data penjualan 30 hari & PO sedang jalan untuk kalkulasi Ambang Toleransi Siklus (Opsi A)
            $suggestedService = app(\App\Services\SuggestedOrderService::class);
            $sales30Days = $suggestedService->getBranchSales30Days($this->branch_id);
            $onOrderMap = $suggestedService->getBranchOnOrderQuantities($this->branch_id);

            // Dapatkan default siklus jika di record stok cabang belum terspesifikasi
            $activeCycle = \App\Services\SuggestedOrderService::resolveInventoryCycle($this->supplier_id, $this->supplier_division_id, $this->branch_id);
            $defaultCycleDays = (int)($activeCycle['target_days'] ?? 14);

            foreach ($branchStocks as $stockRec) {
                $product = $stockRec->product;
                if (!$product) continue;

                // Stok Layak Jual (Total Fisik dikurangi Barang Rusak BS)
                $currentStock = max(0, (float)($stockRec->quantity_on_hand ?? 0) - (float)($stockRec->quantity_damaged ?? 0));
                $onOrderQty = (float)($onOrderMap[$product->id] ?? 0);
                $effectiveStock = $currentStock + $onOrderQty;

                $minQty = (float)($stockRec->min_qty ?? 0);
                $maxQty = (float)($stockRec->max_qty ?? 0);

                $suggestedQty = 0;

                if ($minQty > 0 && $maxQty > 0) {
                    // Opsi A (Ambang Toleransi Siklus Kunjungan):
                    // Siklus order cabang/supplier (misal 7, 14, 21, 30 hari)
                    $cycleDays = (int)($stockRec->desired_inventory_days ?: $defaultCycleDays);
                    if ($cycleDays <= 0) $cycleDays = 14;

                    // Laju penjualan harian (ADU)
                    $prodSales30 = (float)($sales30Days[$product->id] ?? 0);
                    $dailySales = $prodSales30 > 0 ? ($prodSales30 / 30) : 0;
                    $cycleSales = ceil($dailySales * $cycleDays);

                    // Ambang Batas Order = Min + Estimasi Penjualan Selama 1 Siklus Kunjungan
                    // Dibatasi maksimal setinggi Max Stok agar tidak melebihi kapasitas
                    $orderThreshold = max($minQty, min($maxQty, $minQty + $cycleSales));

                    // Jika stok efektif (stok fisik + PO jalan) di bawah ambang batas siklus,
                    // maka barang diprediksi akan habis sebelum jadwal kunjungan sales berikutnya.
                    if ($effectiveStock < $orderThreshold) {
                        $suggestedQty = max(1, (int)ceil($maxQty - $effectiveStock));
                    }
                }

                if ($suggestedQty > 0) {
                    $this->addItemWithQty($product, $suggestedQty, $stockRec, $suggestedQty);
                    $addedCount++;
                }
            }
        }

        if ($addedCount > 0) {
            $methodName = $method === 'sales' ? 'Trend Penjualan Cerdas (WMA 3 Bulan & On-Order)' : 'Batas Stok Min-Max (Ambang Toleransi Siklus)';
            Notification::make()->title("{$addedCount} barang berhasil ditambahkan berdasarkan {$methodName}.")->success()->send();
        } else {
            Notification::make()->title("Tidak ada barang yang perlu diorder untuk supplier ini.")->info()->send();
        }
    }

    public function applyCartonRounding($index)
    {
        if (!isset($this->cart[$index])) return;

        $item = $this->cart[$index];
        $qtySaran = (float)($item['qty_saran'] ?? 0);
        $cartonSize = (int)($item['carton_size'] ?? 0);

        if ($qtySaran > 0 && $cartonSize > 1) {
            $targetQty = (int)ceil($qtySaran / $cartonSize) * $cartonSize;
            $this->cart[$index]['qty'] = $targetQty;
            $this->cart[$index]['is_carton_rounded'] = true;
            $this->recalculateRow($index);

            Notification::make()
                ->title("Qty diubah menjadi {$targetQty} pcs (Pembulatan kelipatan dus)")
                ->info()
                ->send();
        }
    }

    public function addItemWithQty($product, $qty, $stockRec = null, $qtySaran = 0, $customDiscounts = null, $promoNote = null)
    {
        $existingIndex = collect($this->cart)->search(fn($item) => $item['product_id'] == $product->id);

        if ($existingIndex !== false) {
            $this->cart[$existingIndex]['qty_saran'] = $qtySaran;
            $this->cart[$existingIndex]['qty'] = $qty;
            if ($customDiscounts) {
                if (isset($customDiscounts['discount_1'])) $this->cart[$existingIndex]['discount_1'] = (float)$customDiscounts['discount_1'];
                if (isset($customDiscounts['discount_2'])) $this->cart[$existingIndex]['discount_2'] = (float)$customDiscounts['discount_2'];
                if (isset($customDiscounts['discount_3'])) $this->cart[$existingIndex]['discount_3'] = (float)$customDiscounts['discount_3'];
            }
            if ($promoNote !== null) {
                $this->cart[$existingIndex]['promo_note'] = $promoNote;
            }
            $this->recalculateRow($existingIndex);
        } else {
            $this->cart[] = $this->resolveCartItemData($product, $this->branch_id, $qty, $qtySaran, null, $customDiscounts, null, $promoNote);
            $this->recalculateRow(count($this->cart) - 1);
        }

        $this->calculateTotals();
    }

    #[Livewire\Attributes\On('removeZeroQtyItems')]
    public function removeZeroQtyItems()
    {
        $this->cart = array_values(array_filter($this->cart, function ($item) {
            return !empty($item['qty']) && (float) $item['qty'] > 0;
        }));
        
        $this->calculateTotals();
        $this->showZeroQtyModal = false;
        Notification::make()->title('Produk dengan qty 0 berhasil dihapus dari keranjang.')->success()->send();
    }

    public function applyBulkOverOrderReason()
    {
        if (empty($this->bulkReasonCode)) {
            Notification::make()
                ->title('Pilih Alasan Terlebih Dahulu')
                ->body('Silakan pilih salah satu kategori alasan pada dropdown Samakan Semua.')
                ->warning()
                ->send();
            return;
        }

        foreach ($this->overOrderProducts as $idx => $data) {
            $this->overOrderProducts[$idx]['reason_code'] = $this->bulkReasonCode;
            if (!empty($this->bulkReasonNote)) {
                $this->overOrderProducts[$idx]['reason_note'] = $this->bulkReasonNote;
            }
        }

        Notification::make()
            ->title('Alasan Diseragamkan')
            ->body('Kategori alasan berhasil diterapkan ke seluruh item over-order.')
            ->success()
            ->send();
    }

    public function confirmOverOrderSave()
    {
        $presets = self::OVER_ORDER_REASON_PRESETS;
        $summaryReasons = [];

        // Validasi: seluruh produk wajib memiliki alasan yang diketik manual (minimal 5 karakter)
        foreach ($this->overOrderProducts as $idx => $data) {
            $note = trim((string) ($data['reason_note'] ?? ''));
            if (mb_strlen($note) < 5) {
                $productName = $data['name'] ?? 'Barang';
                Notification::make()
                    ->title('Alasan Wajib Diisi Manual')
                    ->body("Mohon ketik alasan yang jelas (minimal 5 karakter) untuk produk: {$productName}")
                    ->danger()
                    ->send();
                return;
            }
        }

        foreach ($this->overOrderProducts as $idx => $data) {
            $code = $data['reason_code'] ?? '';
            $note = trim((string) ($data['reason_note'] ?? ''));

            $formattedReason = $note;
            if (!empty($code) && isset($presets[$code]) && in_array($data['auto_detected'] ?? '', ['promo', 'carton'], true)) {
                $formattedReason = "{$presets[$code]} ({$note})";
            }

            if (isset($this->cart[$idx])) {
                $this->cart[$idx]['over_order_reason'] = $formattedReason;
                $this->cart[$idx]['reason_code'] = $code ?: 'MANUAL';
                $this->cart[$idx]['reason_note'] = $note;
                $summaryReasons[] = "{$this->cart[$idx]['name']}: {$formattedReason}";
            }
        }

        $this->overOrderReason = implode("; ", $summaryReasons);
        $this->showOverOrderModal = false;
        $this->save();
    }

    public function closeOverOrderModal()
    {
        $this->showOverOrderModal = false;
    }

    public function calculateTotals()
    {
        $this->totalLines = count($this->cart);
        $this->totalQty = collect($this->cart)->sum('qty');
        $this->subtotal = collect($this->cart)->sum('subtotal');

        // Calculate Subtotal Discount
        $discountAmount = 0;
        if ($this->discount_subtotal_type === 'percent') {
            $discountAmount = $this->subtotal * ($this->discount_subtotal / 100);
        } else {
            $discountAmount = (float) $this->discount_subtotal;
        }

        $netTotal = $this->subtotal - $discountAmount;

        $this->tax_amount = 0;
        $this->grandTotal = $netTotal;
    }

    public function detectSmartOverOrderReason(array $it): array
    {
        $qty = (float)($it['qty'] ?? 0);
        $qtySaran = (float)($it['qty_saran'] ?? 0);
        $cartonSize = (int)($it['carton_size'] ?? 0);
        $promoNote = trim($it['promo_note'] ?? '');
        $disc1 = (float)($it['discount_1'] ?? 0);
        $disc2 = (float)($it['discount_2'] ?? 0);
        $hasPromoDiscount = ($disc1 > 0 || $disc2 > 0);
        $hasPromo = !empty($promoNote) || $hasPromoDiscount || !empty($it['is_promo']);

        // 1. KASUS 1: ADA PROMO -> Otomatis ke Promo Supplier
        if ($hasPromo) {
            $note = $promoNote;
            if (empty($note) && $hasPromoDiscount) {
                $note = "Diskon Promo {$disc1}%";
            }
            return [
                'code' => 'PROMO_SUPPLIER',
                'note' => $note,
                'auto_detected' => 'promo',
            ];
        }

        // 2. KASUS 2: TIDAK ADA PROMO, TAPI QTY DIGENAPKAN PER DUS
        // Dideteksi jika user mengklik tombol saran dus ATAU kuantitas pesanan adalah kelipatan dus resmi
        $isCartonRounded = false;
        $cartonNote = '';
        if ($cartonSize > 1) {
            $targetDusQty = (int)ceil($qtySaran / $cartonSize) * $cartonSize;
            $dusCount = (int)ceil($qty / $cartonSize);

            if (!empty($it['is_carton_rounded']) && (int)$qty === $targetDusQty) {
                $isCartonRounded = true;
                $cartonNote = "{$dusCount} Dus ({$qty} pcs)";
            } elseif ($qty >= $cartonSize && ((int)$qty % $cartonSize === 0)) {
                $isCartonRounded = true;
                $cartonNote = "{$dusCount} Dus ({$qty} pcs)";
            }
        }

        if ($isCartonRounded) {
            return [
                'code' => 'CARTON_PACK',
                'note' => !empty($cartonNote) ? $cartonNote : ($it['carton_text'] ?? "1 Dus ({$cartonSize} pcs)"),
                'auto_detected' => 'carton',
            ];
        }

        // 3. KASUS 3: TIDAK ADA PROMO & TIDAK DIGENAPKAN PER DUS
        // User WAJIB memilih opsi alasan secara manual (tidak boleh otomatis ke dus)
        return [
            'code' => '',
            'note' => '',
            'auto_detected' => null,
        ];
    }

    public function confirmForceDuplicateSave()
    {
        $this->showDuplicatePoModal = false;
        $this->forceDuplicateSave = true;
        return $this->save();
    }

    public function cancelDuplicateSaveRedirect()
    {
        $this->showDuplicatePoModal = false;
        $this->forceDuplicateSave = false;
        $this->clearDraft();
        return redirect()->to(route('filament.admin.resources.purchase-orders.index'));
    }

    public function getCanApprovePoProperty(): bool
    {
        return $this->readOnly
            && $this->purchaseOrder
            && strtolower((string) $this->purchaseOrder->status) === 'pending_approval'
            && (bool) auth()->user()?->hasCustomAuthorization('APPROVE_PO');
    }

    public function openApprovalDecisionModal(string $action = 'approve')
    {
        if (!$this->canApprovePo) {
            Notification::make()
                ->title('Akses Ditolak')
                ->body('Anda tidak memiliki izin APPROVE_PO atau PO ini tidak dalam status menunggu persetujuan.')
                ->danger()
                ->send();
            return;
        }

        $this->approvalDecisionAction = $action === 'reject' ? 'reject' : 'approve';
        $this->approvalDecisionNotes = '';
        $this->showApprovalDecisionModal = true;
    }

    public function closeApprovalDecisionModal()
    {
        $this->showApprovalDecisionModal = false;
        $this->approvalDecisionNotes = '';
    }

    public function submitApprovalDecision()
    {
        if (!auth()->user()?->hasCustomAuthorization('APPROVE_PO')) {
            Notification::make()->title('Anda tidak memiliki akses Approve PO.')->danger()->send();
            return;
        }

        if (!$this->purchaseOrder) {
            return;
        }

        $notes = trim($this->approvalDecisionNotes);
        if ($this->approvalDecisionAction === 'reject' && $notes === '') {
            Notification::make()->title('Alasan penolakan wajib diisi.')->danger()->send();
            return;
        }

        $lock = \Illuminate\Support\Facades\Cache::lock("po_decision_{$this->purchaseOrder->id}", 15);
        if (!$lock->get()) {
            Notification::make()->title('Proses persetujuan PO sedang berjalan, mohon tunggu...')->warning()->send();
            return;
        }

        try {
            $po = PurchaseOrder::find($this->purchaseOrder->id);
            if (!$po || strtolower((string) $po->status) !== 'pending_approval') {
                $this->showApprovalDecisionModal = false;
                Notification::make()
                    ->title('Status PO Sudah Berubah')
                    ->body('PO ini sudah diproses sebelumnya.')
                    ->info()
                    ->send();
                return redirect()->to(route('filament.admin.resources.purchase-orders.index'));
            }

            if ($this->approvalDecisionAction === 'reject') {
                $po->reject(auth()->id(), $notes);
                Notification::make()
                    ->title("PO {$po->po_number} Ditolak")
                    ->warning()
                    ->send();
            } else {
                $po->approve(auth()->id(), $notes !== '' ? $notes : null);
                Notification::make()
                    ->title("PO {$po->po_number} Berhasil Disetujui")
                    ->success()
                    ->send();
            }

            $this->purchaseOrder = $po->fresh();
            $this->showApprovalDecisionModal = false;
            $this->approvalDecisionNotes = '';

            return redirect()->to(route('filament.admin.resources.purchase-orders.index'));
        } finally {
            try {
                $lock->release();
            } catch (\Throwable $e) {
            }
        }
    }

    public function save()
    {
        if ($this->readOnly) {
            return;
        }

        $rules = [
            'supplier_id' => 'required',
            'branch_id' => 'nullable',
            'po_date' => 'required|date',
        ];
        if ($this->purchaseOrder) {
            $rules['po_number'] = 'required|unique:purchase_orders,po_number,' . $this->purchaseOrder->id;
        }
        $this->validate($rules);

        if (empty($this->cart)) {
            Notification::make()->title('Keranjang kosong!')->danger()->send();
            return;
        }

        $zeroQtyItems = collect($this->cart)->filter(fn($item) => empty($item['qty']) || (float) $item['qty'] <= 0);
        
        if ($zeroQtyItems->isNotEmpty()) {
            $this->zeroQtyProductNames = $zeroQtyItems->pluck('name')->implode(', ');
            $this->showZeroQtyModal = true;
            return;
        }

        $organization = \App\Models\Organization::find(auth()->user()->organization_id ?? \App\Models\Organization::first()->id);

        // Deteksi apakah ada item yang kuantitasnya melebihi saran order AI
        $hasUnfilledOverOrderItem = false;
        foreach ($this->cart as $idx => $it) {
            $qtySaran = (float)($it['qty_saran'] ?? 0);
            if ((float)$it['qty'] > $qtySaran && empty($it['over_order_reason'])) {
                $hasUnfilledOverOrderItem = true;
                break;
            }
        }

        if ($organization && $organization->po_approval_max_qty_enabled && $hasUnfilledOverOrderItem) {
            $this->overOrderProducts = [];
            foreach ($this->cart as $idx => $it) {
                $qtySaran = (float)($it['qty_saran'] ?? 0);
                if ((float)$it['qty'] > $qtySaran) {
                    $smartReason = $this->detectSmartOverOrderReason($it);

                    $this->overOrderProducts[$idx] = [
                        'name' => $it['name'],
                        'qty' => (float)$it['qty'],
                        'qty_saran' => $qtySaran,
                        'carton_text' => $it['carton_text'] ?? null,
                        'reason_code' => $it['reason_code'] ?? $smartReason['code'],
                        'reason_note' => isset($it['reason_note']) && $it['reason_note'] !== '' ? $it['reason_note'] : $smartReason['note'],
                        'auto_detected' => $smartReason['auto_detected'],
                    ];
                }
            }

            // Tentukan default bulkReasonCode pada toolbar Samakan Semua
            $promoCount = 0;
            $cartonCount = 0;
            $emptyCount = 0;
            foreach ($this->overOrderProducts as $oop) {
                if ($oop['reason_code'] === 'PROMO_SUPPLIER') $promoCount++;
                elseif ($oop['reason_code'] === 'CARTON_PACK') $cartonCount++;
                elseif (empty($oop['reason_code'])) $emptyCount++;
            }
            if ($promoCount > 0 && $cartonCount === 0 && $emptyCount === 0) {
                $this->bulkReasonCode = 'PROMO_SUPPLIER';
            } elseif ($cartonCount > 0 && $promoCount === 0 && $emptyCount === 0) {
                $this->bulkReasonCode = 'CARTON_PACK';
            } else {
                $this->bulkReasonCode = '';
            }

            $this->showOverOrderModal = true;
            return;
        }

        $lock = $this->acquirePosSaveLock('po');
        if (!$lock) {
            return;
        }

        try {
            $poFingerprint = $this->computeCartFingerprint('po', [
                'branch_id' => $this->branch_id,
                'supplier_id' => $this->supplier_id,
                'supplier_division_id' => $this->supplier_division_id,
            ], $this->cart);

            if (!$this->purchaseOrder && !$this->forceDuplicateSave) {
                $recentPo = $this->getRecentSavedFingerprint($poFingerprint);
                if ($recentPo) {
                    $this->duplicatePoNumber = $recentPo;
                    $this->showDuplicatePoModal = true;
                    return;
                }
            }

            $needsApproval = false;
            $approvalReason = [];

            if ($organization) {
                if ($organization->po_approval_limit !== null && $this->grandTotal > $organization->po_approval_limit) {
                    $needsApproval = true;
                    $approvalReason[] = 'Nominal PO melebihi batas persetujuan: Rp ' . number_format($organization->po_approval_limit, 0, ',', '.');
                }

                if ($organization->po_approval_max_qty_enabled) {
                    $overCount = 0;
                    foreach ($this->cart as $item) {
                        $qtySaran = $item['qty_saran'] ?? 0;

                        if ($item['qty'] > $qtySaran) {
                            $needsApproval = true;
                            $overCount++;
                            $promoText = !empty($item['promo_note']) ? " [Promo: {$item['promo_note']}]" : ((float)$item['discount_1'] > 0 ? " [Disc: {$item['discount_1']}%]" : "");
                            $stockVal = $item['stock'] ?? 0;
                            $avgSales = $item['avg_bln'] ?? 0;
                            $oosText = !empty($item['is_oos_with_history']) ? " (Pasokan Macet, 90hr: " . (int)$item['sales_90d'] . " pcs)" : "";

                            // Keterangan transparan jika order ini merupakan pembulatan kemasan dus resmi
                            $cartonNote = "";
                            $cartonSize = (int)($item['carton_size'] ?? 0);
                            if ($cartonSize > 1 && $qtySaran > 0) {
                                $targetDus = ceil($qtySaran / $cartonSize) * $cartonSize;
                                if ((float)$item['qty'] == (float)$targetDus) {
                                    $dusCount = (int)($targetDus / $cartonSize);
                                    $cartonNote = " [Pembulatan {$dusCount} Dus @{$cartonSize}]";
                                } elseif ((float)$item['qty'] > $qtySaran) {
                                    $cartonNote = " [Kemasan Dus: {$cartonSize} pcs]";
                                }
                            }

                            $reasonSuffix = !empty($item['over_order_reason']) ? " [Alasan: {$item['over_order_reason']}]" : "";
                            if ($overCount <= 5) {
                                $approvalReason[] = "{$item['name']} (Order: {$item['qty']} | Saran: {$qtySaran}{$cartonNote} | Stok: {$stockVal} | Jual: {$avgSales}/bln{$oosText}){$promoText}{$reasonSuffix}";
                            }
                        }
                    }
                    if ($overCount > 5) {
                        $approvalReason[] = "...dan " . ($overCount - 5) . " item lainnya melebihi saran order.";
                    }
                }
            }

            $status = $needsApproval ? 'pending_approval' : 'approved';

            $data = [
                'organization_id' => $organization->id,
                'branch_id' => empty($this->branch_id) ? null : $this->branch_id,
                'supplier_id' => $this->supplier_id,
                'supplier_division_id' => empty($this->supplier_division_id) ? null : $this->supplier_division_id,
                'po_number' => $this->po_number,
                'po_date' => $this->po_date,
                'expired_date' => empty($this->expired_date) ? null : $this->expired_date,
                'faktur' => $this->faktur,
                'status' => $status,
                'total_amount' => $this->grandTotal,
                'include_tax' => false,
                'tax_amount' => 0,
                'notes' => $this->notes,
                'over_order_reason' => empty(trim($this->overOrderReason)) ? null : trim($this->overOrderReason),
                'created_by' => auth()->id(),
            ];

            if ($this->purchaseOrder) {
                unset($data['created_by']);
                // Lock supplier, branch, po_date, and po_number on edit
                $data['supplier_id'] = $this->purchaseOrder->supplier_id;
                $data['branch_id'] = $this->purchaseOrder->branch_id;
                $data['po_number'] = $this->purchaseOrder->po_number;
                $data['po_date'] = $this->purchaseOrder->po_date;

                $headerChanged = $this->hasHeaderChanges($this->purchaseOrder, $data);
                $oldItems = $this->purchaseOrder->items()->with('product:id,name')->get()->keyBy('id');
                $wasRejectedOrFlagged = strtolower((string) $this->purchaseOrder->status) === 'rejected'
                    || $oldItems->contains(fn ($i) => (bool) $i->is_flagged_rejected);

                $incomingIds = collect($this->cart)->pluck('id')->filter()->all();
                $deletedItems = $oldItems->filter(fn ($old) => !in_array($old->id, $incomingIds));

                $toCreate = [];
                $toUpdate = [];
                $untouchedIds = [];
                $deletedSummary = [];
                $anyItemMutated = $deletedItems->isNotEmpty();

                foreach ($this->cart as $item) {
                    $payload = $this->buildPoItemPayload($item);
                    $itemId = $item['id'] ?? null;
                    $oldItem = $itemId ? $oldItems->get($itemId) : null;

                    if (!$oldItem) {
                        if ($wasRejectedOrFlagged) {
                            $payload['revision_status'] = 'added';
                            $payload['previous_qty'] = 0;
                            $payload['previous_reject_note'] = null;
                        }
                        $toCreate[] = $payload;
                        $anyItemMutated = true;
                    } elseif ((string) $oldItem->product_id !== (string) $payload['product_id']) {
                        $deletedItems->put($oldItem->id, $oldItem);
                        if ($wasRejectedOrFlagged) {
                            $payload['revision_status'] = 'added';
                            $payload['previous_qty'] = 0;
                            $payload['previous_reject_note'] = null;
                        }
                        $toCreate[] = $payload;
                        $anyItemMutated = true;
                    } elseif ($this->hasItemChanged($oldItem, $payload)) {
                        if ($wasRejectedOrFlagged) {
                            $payload['revision_status'] = $oldItem->is_flagged_rejected ? 'revised_rejected' : 'modified';
                            $payload['previous_qty'] = (float) $oldItem->quantity_ordered;
                            $payload['previous_reject_note'] = $oldItem->is_flagged_rejected ? $oldItem->approver_reject_note : null;
                        }
                        $toUpdate[] = ['model' => $oldItem, 'payload' => $payload];
                        $anyItemMutated = true;
                    } else {
                        $untouchedIds[] = $oldItem->id;
                    }
                }

                if (!$headerChanged && !$anyItemMutated) {
                    Notification::make()->title('Tidak ada perubahan data.')->info()->send();
                    return redirect()->to(route('filament.admin.resources.purchase-orders.index'));
                }

                foreach ($deletedItems as $oldItem) {
                    if ($wasRejectedOrFlagged) {
                        $deletedSummary[] = [
                            'product_name' => $oldItem->product?->name ?? 'Produk',
                            'qty' => (float) $oldItem->quantity_ordered,
                            'was_flagged' => (bool) $oldItem->is_flagged_rejected,
                            'reject_note' => $oldItem->approver_reject_note,
                        ];
                    }
                    $oldItem->delete();
                }

                if ($wasRejectedOrFlagged) {
                    $data['revision_summary'] = [
                        'is_revision' => true,
                        'deleted_items' => $deletedSummary,
                        'revised_at' => now()->toIso8601String(),
                    ];
                } else {
                    $data['revision_summary'] = null;
                }

                if ($headerChanged || $wasRejectedOrFlagged || !empty($this->purchaseOrder->revision_summary)) {
                    $this->purchaseOrder->update($data);
                }
                $po = $this->purchaseOrder;

                if (!empty($untouchedIds)) {
                    PurchaseOrderItem::whereIn('id', $untouchedIds)->update([
                        'revision_status' => null,
                        'previous_qty' => null,
                        'previous_reject_note' => null,
                    ]);
                }

                foreach ($toUpdate as $pair) {
                    $pair['model']->update($pair['payload']);
                }

                foreach ($toCreate as $payload) {
                    PurchaseOrderItem::create(array_merge(['purchase_order_id' => $po->id], $payload));
                }

                // ALWAYS cancel old pending approvals because the document has been modified
                $po->cancelPendingApprovals();
            } else {
                // New PO always enforces current server date to prevent stale client/draft dates
                $data['po_date'] = now()->toDateString();
                $this->po_date = $data['po_date'];

                $po = \Illuminate\Support\Facades\DB::transaction(function () use ($data) {
                    $data['po_number'] = PurchaseOrder::generatePoNumber($data['branch_id'], $data['po_date']);
                    $this->po_number = $data['po_number'];

                    $createdPo = PurchaseOrder::create($data);

                    foreach ($this->cart as $item) {
                        PurchaseOrderItem::create(array_merge(
                            ['purchase_order_id' => $createdPo->id],
                            $this->buildPoItemPayload($item)
                        ));
                    }

                    return $createdPo;
                });

                $this->recordSavedFingerprint($poFingerprint, $po->po_number);
            }

            $this->forceDuplicateSave = false;
            $this->clearDraft();

            if ($needsApproval) {
                $notes = "";
                if (!empty(trim($this->overOrderReason))) {
                    $notes .= "Alasan Over-Order: " . trim($this->overOrderReason) . "\n";
                }
                $notes .= "Otomatis: " . implode(', ', $approvalReason);
                $po->requestApproval($notes);
                Notification::make()->title('PO memerlukan persetujuan Manajer.')->warning()->send();
            } else {
                Notification::make()->title('Pesanan Pembelian berhasil disimpan.')->success()->send();
            }

            if ($this->cetak_nota && !$needsApproval) {
                $printUrl = route('print.document', ['type' => 'po', 'ids' => [$po->id]]);
                $indexUrl = route('filament.admin.resources.purchase-orders.index');
                $this->js("window.open('{$printUrl}', '_blank'); window.location.href = '{$indexUrl}';");
                return;
            }

            return redirect()->to(route('filament.admin.resources.purchase-orders.index'));
        } finally {
            $this->releasePosSaveLock($lock);
        }
    }

    public function updatedBranchId($value)
    {
        if ($this->purchaseOrder) {
            $this->branch_id = $this->purchaseOrder->branch_id;
            Notification::make()->title('Lokasi cabang tidak dapat diubah saat mengedit PO.')->warning()->send();
            return;
        }

        if (!empty($this->cart)) {
            $cartProductIds = array_column($this->cart, 'product_id');
            $productsById = Product::whereIn('id', $cartProductIds)->get()->keyBy('id');
            $this->prefetchCartMetrics($cartProductIds, $value);
            foreach ($this->cart as $index => $item) {
                $product = $productsById[$item['product_id']] ?? null;
                if ($product) {
                    $refreshed = $this->resolveCartItemData(
                        $product, 
                        $value, 
                        $item['qty'], 
                        $item['qty_saran'] ?? 0, 
                        $item['unit_cost'], 
                        [
                            'discount_1' => $item['discount_1'] ?? 0,
                            'discount_2' => $item['discount_2'] ?? 0,
                            'discount_3' => $item['discount_3'] ?? 0,
                        ],
                        $item['subtotal']
                    );
                    $this->cart[$index] = $refreshed;
                }
            }
        }
    }

    public function getProductReturnInfo($productId, $branchId)
    {
        $ninetyDaysAgo = Carbon::now()->subDays(90)->toDateString();

        // 1. Ambil transaksi retur pembelian terakhir (PurchaseReturn)
        $prItem = PurchaseReturnItem::where('product_id', $productId)
            ->whereHas('purchaseReturn', function ($q) use ($branchId, $ninetyDaysAgo) {
                if ($branchId) {
                    $q->where('branch_id', $branchId);
                }
                $q->where('return_date', '>=', $ninetyDaysAgo)
                  ->whereIn('status', ['COMPLETED', 'completed', 'APPROVED', 'approved']);
            })
            ->with('purchaseReturn')
            ->latest('created_at')
            ->first();

        // 2. Ambil transaksi koreksi stok retur terakhir (StockAdjustment alasan retur)
        $returReasonIds = AdjustmentReason::where('name', 'like', '%retur%')->pluck('id');
        $adjItem = null;
        if ($returReasonIds->isNotEmpty()) {
            $adjItem = StockAdjustmentItem::where('product_id', $productId)
                ->whereHas('stockAdjustment', function ($q) use ($branchId, $ninetyDaysAgo, $returReasonIds) {
                    if ($branchId) {
                        $q->where('branch_id', $branchId);
                    }
                    $q->whereIn('status', ['COMPLETED', 'completed', 'APPROVED', 'approved'])
                      ->whereIn('adjustment_reason_id', $returReasonIds)
                      ->where('adjustment_date', '>=', $ninetyDaysAgo);
                })
                ->with(['stockAdjustment.adjustmentReason'])
                ->latest('created_at')
                ->first();
        }

        // Tentukan mana yang paling baru antara Nota Retur Beli vs Koreksi Stok Retur
        $lastReturn = null;
        if ($prItem && $adjItem) {
            $prDate = $prItem->purchaseReturn->return_date ?? $prItem->created_at;
            $adjDate = $adjItem->stockAdjustment->adjustment_date ?? $adjItem->created_at;
            if (Carbon::parse($prDate)->gte(Carbon::parse($adjDate))) {
                $lastReturn = [
                    'type' => 'retur_beli',
                    'type_label' => 'Nota Retur Supplier',
                    'qty' => (float)$prItem->quantity,
                    'date' => Carbon::parse($prDate)->format('Y-m-d'),
                    'doc_number' => $prItem->purchaseReturn->return_number ?? '-',
                    'reason' => $prItem->reason ?? ($prItem->purchaseReturn->notes ?? '-'),
                ];
            } else {
                $lastReturn = [
                    'type' => 'koreksi_retur',
                    'type_label' => 'Koreksi Stok Retur',
                    'qty' => (float)abs($adjItem->adjustment_quantity),
                    'date' => Carbon::parse($adjDate)->format('Y-m-d'),
                    'doc_number' => $adjItem->stockAdjustment->adjustment_number ?? '-',
                    'reason' => $adjItem->stockAdjustment->adjustmentReason->name ?? ($adjItem->reason_code ?? '-'),
                ];
            }
        } elseif ($prItem) {
            $prDate = $prItem->purchaseReturn->return_date ?? $prItem->created_at;
            $lastReturn = [
                'type' => 'retur_beli',
                'type_label' => 'Nota Retur Supplier',
                'qty' => (float)$prItem->quantity,
                'date' => Carbon::parse($prDate)->format('Y-m-d'),
                'doc_number' => $prItem->purchaseReturn->return_number ?? '-',
                'reason' => $prItem->reason ?? ($prItem->purchaseReturn->notes ?? '-'),
            ];
        } elseif ($adjItem) {
            $adjDate = $adjItem->stockAdjustment->adjustment_date ?? $adjItem->created_at;
            $lastReturn = [
                'type' => 'koreksi_retur',
                'type_label' => 'Koreksi Stok Retur',
                'qty' => (float)abs($adjItem->adjustment_quantity),
                'date' => Carbon::parse($adjDate)->format('Y-m-d'),
                'doc_number' => $adjItem->stockAdjustment->adjustment_number ?? '-',
                'reason' => $adjItem->stockAdjustment->adjustmentReason->name ?? ($adjItem->reason_code ?? '-'),
            ];
        }

        if ($lastReturn) {
            $diffDays = Carbon::parse($lastReturn['date'])->diffInDays(now());
            $lastReturn['days_ago'] = (int)$diffDays;
            $lastReturn['date_formatted'] = Carbon::parse($lastReturn['date'])->format('d/m/Y');
            $lastReturn['formatted'] = number_format($lastReturn['qty'], 0) . ' pcs (' . ($diffDays == 0 ? 'hari ini' : $diffDays . ' hr lalu') . ')';
        }

        return $lastReturn;
    }

    protected array $batchPrefetch = [];

    /**
     * Batch-prefetch stocks, live sales (7d/30d/90d), and monthly Excel history
     * for a set of product IDs to eliminate N+1 queries during Saran Order / PO edit.
     */
    protected function prefetchCartMetrics(array $productIds, ?string $branchId): void
    {
        $productIds = array_values(array_unique(array_filter($productIds)));
        if (empty($productIds) || !$branchId) {
            $this->batchPrefetch = [];
            return;
        }

        $refDate = $this->po_date ? Carbon::parse($this->po_date) : now();
        $thirtyDaysAgo = $refDate->copy()->subDays(30);
        $ninetyDaysAgo = $refDate->copy()->subDays(90);
        $sevenDaysAgo = $refDate->copy()->subDays(7);
        $earliestLive = $this->getBranchEarliestLiveDate($branchId);

        $stocks = Stock::where('branch_id', $branchId)
            ->whereIn('product_id', $productIds)
            ->get()
            ->keyBy('product_id');

        $liveSales = [];
        if ($earliestLive) {
            $minStart = $earliestLive->lt($ninetyDaysAgo) ? $ninetyDaysAgo : $earliestLive;
            foreach (array_chunk($productIds, 500) as $chunk) {
                $rows = \Illuminate\Support\Facades\DB::table('transaction_items as ti')
                    ->join('transactions as t', 't.id', '=', 'ti.transaction_id')
                    ->where('t.branch_id', $branchId)
                    ->whereIn('ti.product_id', $chunk)
                    ->whereBetween('t.created_at', [$minStart, $refDate])
                    ->groupBy('ti.product_id')
                    ->selectRaw(
                        'ti.product_id,
                        SUM(CASE WHEN t.created_at BETWEEN ? AND ? THEN ti.quantity ELSE 0 END) as sales_7d,
                        SUM(CASE WHEN t.created_at BETWEEN ? AND ? THEN ti.quantity ELSE 0 END) as sales_30d,
                        SUM(CASE WHEN t.created_at BETWEEN ? AND ? THEN ti.quantity ELSE 0 END) as sales_90d,
                        SUM(CASE WHEN t.created_at BETWEEN ? AND ? THEN ti.quantity ELSE 0 END) as sales_since_live',
                        [
                            $sevenDaysAgo, $refDate,
                            $thirtyDaysAgo, $refDate,
                            $ninetyDaysAgo, $refDate,
                            $earliestLive, $refDate,
                        ]
                    )
                    ->get();

                foreach ($rows as $row) {
                    $liveSales[$row->product_id] = [
                        '7d' => (float) $row->sales_7d,
                        '30d' => (float) $row->sales_30d,
                        '90d' => (float) $row->sales_90d,
                        'since_live' => (float) $row->sales_since_live,
                    ];
                }
            }
        }

        $monthlyHistory = [];
        if (!$earliestLive || $earliestLive->gt($ninetyDaysAgo)) {
            foreach (array_chunk($productIds, 500) as $chunk) {
                $histRows = ProductMonthlySalesHistory::where('branch_id', $branchId)
                    ->whereIn('product_id', $chunk)
                    ->orderByDesc('year')
                    ->orderByDesc('month')
                    ->get();

                foreach ($histRows as $hr) {
                    $monthlyHistory[$hr->product_id][] = $hr;
                }
            }
        }

        $this->batchPrefetch = [
            'branch_id' => $branchId,
            'product_ids' => array_flip($productIds),
            'stocks' => $stocks,
            'live_sales' => $liveSales,
            'monthly_history' => $monthlyHistory,
        ];
    }

    public function resolveCartItemData($product, $branchId, $qty = 1, $qtySaran = 0, $customCost = null, $customDiscounts = null, $customSubtotal = null, $promoNote = null, $savedSales30d = null)
    {
        $hasPrefetch = !empty($this->batchPrefetch)
            && ($this->batchPrefetch['branch_id'] ?? null) === $branchId
            && isset($this->batchPrefetch['product_ids'][$product->id]);

        $stock = null;
        $stockModel = null;
        $physicalStock = 0.0;
        $damagedStock = 0.0;
        if ($branchId) {
            $stockModel = $hasPrefetch
                ? ($this->batchPrefetch['stocks'][$product->id] ?? null)
                : Stock::where('product_id', $product->id)
                    ->where('branch_id', $branchId)
                    ->first();
            $physicalStock = $stockModel ? (float)$stockModel->quantity_on_hand : 0;
            $damagedStock = $stockModel ? (float)($stockModel->quantity_damaged ?? 0) : 0;
            $stock = max(0, $physicalStock - $damagedStock);
        }

        if ($customCost !== null) {
            $finalCost = (float)$customCost;
        } else {
            $finalCost = (float)($product->cost_price_tax > 0 ? $product->cost_price_tax : ($product->cost_price ?? 0));
            if ($stockModel) {
                if ($stockModel->cost_price_tax > 0) {
                    $finalCost = (float)$stockModel->cost_price_tax;
                } elseif ($stockModel->cost_price > 0) {
                    $finalCost = (float)$stockModel->cost_price;
                }
            }
        }

        $refDate = $this->po_date ? Carbon::parse($this->po_date) : now();
        $thirtyDaysAgo = $refDate->copy()->subDays(30);
        $ninetyDaysAgo = $refDate->copy()->subDays(90);
        $sevenDaysAgo = $refDate->copy()->subDays(7);

        $earliestLive = $this->getBranchEarliestLiveDate($branchId);

        // 1. Hitung Penjualan 30 Hari dan 7 Hari (Continuous Time-Series Stitching)
        $avgBln = 0.0;
        $avgMinggu = 0.0;
        $isSalesFromHistory = false;

        if ($earliestLive && $earliestLive->lte($thirtyDaysAgo)) {
            // Kasus A: Cabang sudah aktif di SM Inventory >= 30 hari. 100% data live kasir!
            if ($hasPrefetch) {
                $avgBln = (float) ($this->batchPrefetch['live_sales'][$product->id]['30d'] ?? 0);
                $avgMinggu = (float) ($this->batchPrefetch['live_sales'][$product->id]['7d'] ?? 0);
            } else {
                $avgBln = (float)TransactionItem::where('product_id', $product->id)
                    ->whereHas('transaction', fn($q) => $q->where('branch_id', $branchId)->whereBetween('created_at', [$thirtyDaysAgo, $refDate]))
                    ->sum('quantity');

                $avgMinggu = (float)TransactionItem::where('product_id', $product->id)
                    ->whereHas('transaction', fn($q) => $q->where('branch_id', $branchId)->whereBetween('created_at', [$sevenDaysAgo, $refDate]))
                    ->sum('quantity');
            }
        } elseif ($earliestLive) {
            // Kasus B: Cabang aktif di SM Inventory < 30 hari. Sambungkan live + sisa proporsi histori Excel!
            $liveSales = $hasPrefetch
                ? (float) ($this->batchPrefetch['live_sales'][$product->id]['since_live'] ?? 0)
                : (float)TransactionItem::where('product_id', $product->id)
                    ->whereHas('transaction', fn($q) => $q->where('branch_id', $branchId)->whereBetween('created_at', [$earliestLive, $refDate]))
                    ->sum('quantity');

            $preLiveCutoff = $earliestLive->copy()->startOfMonth();
            $histMonth = $refDate->copy()->subMonth();
            $histSales = 0.0;
            if ($hasPrefetch) {
                $histList = $this->batchPrefetch['monthly_history'][$product->id] ?? [];
                if ($histMonth->lt($preLiveCutoff)) {
                    foreach ($histList as $hr) {
                        if ((int) $hr->year === $histMonth->year && (int) $hr->month === $histMonth->month) {
                            $histSales += (float) $hr->quantity_sold;
                        }
                    }
                }
                if ($histSales <= 0) {
                    foreach ($histList as $hr) {
                        if ((int) $hr->year < $preLiveCutoff->year || ((int) $hr->year === $preLiveCutoff->year && (int) $hr->month < $preLiveCutoff->month)) {
                            $histSales = (float) $hr->quantity_sold;
                            break;
                        }
                    }
                }
            } else {
                if ($histMonth->lt($preLiveCutoff)) {
                    $histSales = (float)ProductMonthlySalesHistory::where('branch_id', $branchId)
                        ->where('product_id', $product->id)
                        ->where('year', $histMonth->year)
                        ->where('month', $histMonth->month)
                        ->sum('quantity_sold');
                }

                // Jika belum ada di bulan subMonth(), cari bulan histori terbaru sebelum live date
                if ($histSales <= 0) {
                    $latestHist = ProductMonthlySalesHistory::where('branch_id', $branchId)
                        ->where('product_id', $product->id)
                        ->where(function ($q) use ($preLiveCutoff) {
                            $q->where('year', '<', $preLiveCutoff->year)
                              ->orWhere(function ($sq) use ($preLiveCutoff) {
                                  $sq->where('year', '=', $preLiveCutoff->year)
                                    ->where('month', '<', $preLiveCutoff->month);
                              });
                        })
                        ->orderByDesc('year')
                        ->orderByDesc('month')
                        ->first();
                    if ($latestHist) {
                        $histSales = (float)$latestHist->quantity_sold;
                    }
                }
            }

            $liveDays = min(30, max(1, (int)$earliestLive->diffInDays($refDate)));
            $remainingRatio = max(0, (30 - $liveDays) / 30);

            // Pro-Rata Continuous Time-Series:
            // Penjualan Kasir Baru (liveDays) + Sisa Hari dari Histori Excel (30 - liveDays)
            $avgBln = round($liveSales + ($remainingRatio * $histSales), 1);

            // Klasifikasi badge tampilan
            if ($liveSales > 0 && $histSales > 0) {
                $salesSourceType = 'blended';
                $isSalesFromHistory = true;
            } elseif ($histSales > 0) {
                $salesSourceType = 'history';
                $isSalesFromHistory = true;
            } else {
                $salesSourceType = 'live';
                $isSalesFromHistory = false;
            }

            // Sales 7 Hari:
            // Jika cabang sudah live >= 7 hari, gunakan data kasir riil 7 hari terakhir.
            // Jika cabang live < 7 hari, pro-rata dari Sales 30 Hari dibagi 4.
            if ($earliestLive->lte($sevenDaysAgo)) {
                $avgMinggu = $hasPrefetch
                    ? (float) ($this->batchPrefetch['live_sales'][$product->id]['7d'] ?? 0)
                    : (float)TransactionItem::where('product_id', $product->id)
                        ->whereHas('transaction', fn($q) => $q->where('branch_id', $branchId)->whereBetween('created_at', [$sevenDaysAgo, $refDate]))
                        ->sum('quantity');
            } else {
                $avgMinggu = round($avgBln / 4, 1);
            }
        } else {
            // Kasus C: Cabang belum ada transaksi kasir sama sekali di SM Inventory. 100% dari histori Excel!
            $latestHist = $hasPrefetch
                ? ($this->batchPrefetch['monthly_history'][$product->id][0] ?? null)
                : ProductMonthlySalesHistory::where('branch_id', $branchId)
                    ->where('product_id', $product->id)
                    ->orderByDesc('year')
                    ->orderByDesc('month')
                    ->first();
            if ($latestHist && (float)$latestHist->quantity_sold > 0) {
                $avgBln = round((float)$latestHist->quantity_sold, 1);
                $avgMinggu = round($avgBln / 4, 1);
                $isSalesFromHistory = true;
            }
        }

        // Jika dokumen PO ini sudah memiliki snapshot sales_30d tersimpan, gunakan snapshot tersebut!
        if ($savedSales30d !== null) {
            $avgBln = (float)$savedSales30d;
        }

        $minQty = (float)($stockModel->min_qty ?? 0);
        $maxQty = (float)($stockModel->max_qty ?? 0);

        // Ambil riwayat retur terakhir dalam 90 hari
        $lastReturn = $this->getProductReturnInfo($product->id, $branchId);

        // 2. Hitung Penjualan 90 Hari (Continuous Time-Series Stitching)
        $sales90d = 0.0;
        if ($earliestLive && $earliestLive->lte($ninetyDaysAgo)) {
            // Cabang sudah aktif >= 90 hari di SM Inventory. 100% data live kasir!
            $sales90d = $hasPrefetch
                ? (float) ($this->batchPrefetch['live_sales'][$product->id]['90d'] ?? 0)
                : (float)TransactionItem::where('product_id', $product->id)
                    ->whereHas('transaction', fn($q) => $q->where('branch_id', $branchId)->whereBetween('created_at', [$ninetyDaysAgo, $refDate]))
                    ->sum('quantity');
        } elseif ($earliestLive) {
            // Cabang aktif < 90 hari. Sambungkan transaksi live + bulan sebelum migrasi yang masuk rentang 90 hari!
            $live90d = $hasPrefetch
                ? (float) ($this->batchPrefetch['live_sales'][$product->id]['since_live'] ?? 0)
                : (float)TransactionItem::where('product_id', $product->id)
                    ->whereHas('transaction', fn($q) => $q->where('branch_id', $branchId)->whereBetween('created_at', [$earliestLive, $refDate]))
                    ->sum('quantity');

            $preLiveCutoff = $earliestLive->copy()->startOfMonth();
            $hist90d = 0.0;
            if ($hasPrefetch) {
                $histList = $this->batchPrefetch['monthly_history'][$product->id] ?? [];
                for ($i = 1; $i <= 3; $i++) {
                    $dt = $refDate->copy()->subMonths($i);
                    if ($dt->lt($preLiveCutoff)) {
                        foreach ($histList as $hr) {
                            if ((int) $hr->year === $dt->year && (int) $hr->month === $dt->month) {
                                $hist90d += (float) $hr->quantity_sold;
                            }
                        }
                    }
                }
            } else {
                for ($i = 1; $i <= 3; $i++) {
                    $dt = $refDate->copy()->subMonths($i);
                    if ($dt->lt($preLiveCutoff)) {
                        $hist90d += (float)ProductMonthlySalesHistory::where('branch_id', $branchId)
                            ->where('product_id', $product->id)
                            ->where('year', $dt->year)
                            ->where('month', $dt->month)
                            ->sum('quantity_sold');
                    }
                }
            }
            $sales90d = round($live90d + $hist90d, 1);
        } else {
            // Cabang belum ada transaksi kasir. Ambil 3 bulan terakhir dari histori Excel!
            if ($hasPrefetch) {
                $histList = array_slice($this->batchPrefetch['monthly_history'][$product->id] ?? [], 0, 3);
                $sales90d = array_sum(array_map(fn ($hr) => (float) $hr->quantity_sold, $histList));
            } else {
                $sales90d = (float)ProductMonthlySalesHistory::where('branch_id', $branchId)
                    ->where('product_id', $product->id)
                    ->orderByDesc('year')
                    ->orderByDesc('month')
                    ->take(3)
                    ->sum('quantity_sold');
            }
        }

        // Deteksi apakah stok habis karena retur:
        // Syarat Discontinue:
        // 1. Stok <= 0
        // 2. Ada retur dalam 90 hari terakhir
        // 3. Belum ada penerimaan barang baru sejak retur
        // 4. Penjualan 30 hari = 0 DAN penjualan 90 hari < 10 pcs (barang lesu yang sisa stoknya diretur, bukan barang aktif yang kebetulan retur barang rusak)
        $isEmptyDueToReturn = false;
        if (($stock <= 0) && $lastReturn !== null && $avgBln <= 0 && $sales90d < 10) {
            $hasNewReceipt = GoodsReceiptItem::where('product_id', $product->id)
                ->whereHas('goodsReceipt', function ($q) use ($branchId, $lastReturn) {
                    if ($branchId) {
                        $q->where('branch_id', $branchId);
                    }
                    $q->where('receipt_date', '>', $lastReturn['date'])
                      ->whereIn('status', ['COMPLETED', 'completed', 'APPROVED', 'approved', 'received']);
                })
                ->exists();
            $isEmptyDueToReturn = !$hasNewReceipt;
        }

        // Deteksi Pasokan Macet (OOS): Sales 30 HR = 0 (atau sangat tertekan akibat stok kosong),
        // tetapi ada penjualan aktif signifikan di 90 hari terakhir (>= 10 pcs)
        // Terpicu jika stok sudah habis (<= 0) atau stok kritis menipis (<= min_qty atau <= safety_stock)
        $isOosWithHistory = false;
        $avgSalesActive = 0;
        $safetyStockVal = (float)($stockModel->safety_stock ?? 0);
        $isStockCriticalOrDepleted = ($stock <= 0) || ($minQty > 0 && $stock <= $minQty) || ($safetyStockVal > 0 && $stock <= $safetyStockVal);
        $avg90Monthly = round($sales90d / 3, 1);
        $isSuppressedByStockout = ($avgBln <= 0) || ($stock <= 0 && $avg90Monthly >= ($avgBln * 2));
        if (!$isEmptyDueToReturn && $isSuppressedByStockout && $isStockCriticalOrDepleted) {
            if ($sales90d >= 10) {
                $isOosWithHistory = true;
                $avgSalesActive = $avg90Monthly;
            }
        }

        // Deteksi Slow Moving Alert:
        // Produk HANYA dikategorikan Slow Moving jika penjualan 90 harinya terbukti sangat rendah (< 10 pcs / < 1 pcs per minggu)
        // dan penjualan bulanannya sangat kecil (<= 2 pcs):
        $isSlowMovingAlert = false;
        if (!$isEmptyDueToReturn && !$isOosWithHistory && ($qtySaran > 0 || ($minQty > 0 && $stock < $minQty))) {
            if ($sales90d < 10 && $avgBln <= 2) {
                $isSlowMovingAlert = true;
            }
        }

        // Konteks tambahan untuk item Slow Moving / OOS: tanggal terakhir terjual, lama kosong, dan penjualan 6 bulan terakhir
        $lastSaleDate = null;
        $daysSinceLastSale = null;
        $sales180d = null;
        if (($isSlowMovingAlert || $isOosWithHistory) && $branchId) {
            $salesMeta = \Illuminate\Support\Facades\DB::table('all_sales_items')
                ->where('branch_id', $branchId)
                ->where('product_id', $product->id)
                ->where('quantity', '>', 0)
                ->selectRaw('MAX(transaction_date) as last_sale_at, SUM(CASE WHEN transaction_date >= ? THEN quantity ELSE 0 END) as qty_180d', [
                    now()->subDays(180)->toDateTimeString(),
                ])
                ->first();

            $live180d = (float) ($salesMeta->qty_180d ?? 0);
            if (!empty($salesMeta->last_sale_at)) {
                $lastSaleCarbon = \Carbon\Carbon::parse($salesMeta->last_sale_at);
                $lastSaleDate = $lastSaleCarbon->format('d/m/Y');
                $daysSinceLastSale = (int) $lastSaleCarbon->diffInDays(now());
            }

            // Gabungkan histori migrasi jika cabang live < 180 hari
            $hist180d = 0.0;
            if (!$earliestLive || $earliestLive->gt(now()->subDays(180))) {
                $sixMonthsAgo = now()->subMonths(6)->startOfMonth();
                $hist180d = (float) \Illuminate\Support\Facades\DB::table('product_monthly_sales_histories')
                    ->where('branch_id', $branchId)
                    ->where('product_id', $product->id)
                    ->whereRaw('(year * 100 + month) >= ?', [(int) $sixMonthsAgo->format('Ym')])
                    ->when($earliestLive, fn ($q) => $q->whereRaw('(year * 100 + month) < ?', [(int) $earliestLive->format('Ym')]))
                    ->sum('quantity_sold');
            }
            $sales180d = (int) round($live180d + $hist180d);
        }

        $d1 = $customDiscounts['discount_1'] ?? 0;
        $d2 = $customDiscounts['discount_2'] ?? 0;
        $d3 = $customDiscounts['discount_3'] ?? 0;

        $subtotal = $customSubtotal;
        if ($subtotal === null) {
            $baseTotal = $qty * $finalCost;
            $t1 = $baseTotal - ($baseTotal * ($d1 / 100));
            $t2 = $t1 - ($t1 * ($d2 / 100));
            $t3 = $t2 - ($t2 * ($d3 / 100));
            $subtotal = round($t3, 2);
        }

        $onOrderMap = $branchId ? app(\App\Services\SuggestedOrderService::class)->getBranchOnOrderQuantities($branchId) : [];
        $onOrderQty = (float)($onOrderMap[$product->id] ?? 0);
        $cartonSize = \App\Services\SuggestedOrderService::extractCartonQuantity($product);
        $cartonText = null;
        if ((float)$qtySaran > 0 && $cartonSize && $cartonSize > 1) {
            $dusCount = (int)ceil((float)$qtySaran / $cartonSize);
            $cartonText = "{$dusCount} Dus (" . ($dusCount * $cartonSize) . " pcs)";
        }

        $targetDays = (int)($stockModel->desired_inventory_days ?? 14);
        if ((float)$qtySaran <= 0) {
            $saranReason = 'Stok cukup / sales 0';
        } elseif ($isOosWithHistory) {
            $saranReason = "Pasokan macet (90hr: " . (int)$sales90d . " pcs, ~{$avgSalesActive}/bln)";
        } elseif ($avgBln > 0) {
            $saranReason = "Cover {$targetDays} hr ({$avgBln}/bln) - stok " . (float)$stock;
            if ($onOrderQty > 0) {
                $saranReason .= " - PO {$onOrderQty}";
            }
        } else {
            $saranReason = "Setting Max/Min lama (Max: {$maxQty}, Stok: " . (float)$stock . ")";
        }

        return [
            'product_id' => $product->id,
            'sku' => $product->sku,
            'barcode' => $product->barcode,
            'name' => $product->name,
            'max_order' => 0,
            'avg_bln' => $avgBln,
            'avg_minggu' => $avgMinggu,
            'sales_90d' => $sales90d,
            'is_oos_with_history' => $isOosWithHistory,
            'avg_sales_active' => $avgSalesActive,
            'is_sales_from_history' => $isSalesFromHistory,
            'sales_source_type' => $salesSourceType ?? ($isSalesFromHistory ? 'history' : 'live'),
            'live_sales_qty' => $liveSales ?? 0,
            'hist_sales_qty' => $histSales ?? 0,
            'live_days' => $liveDays ?? 30,
            'stock' => $stock ?? 0,
            'physical_stock' => $physicalStock,
            'damaged_stock' => $damagedStock,
            'min_qty' => $minQty,
            'max_qty' => $maxQty,
            'qty_saran' => (float)$qtySaran,
            'saran_reason' => $saranReason,
            'on_order_qty' => $onOrderQty,
            'carton_size' => $cartonSize,
            'carton_text' => $cartonText,
            'qty' => (float)$qty,
            'unit_cost' => $finalCost,
            'discount_1' => (float)$d1,
            'discount_2' => (float)$d2,
            'discount_3' => (float)$d3,
            'subtotal' => (float)$subtotal,
            'last_return' => $lastReturn,
            'is_empty_due_to_return' => $isEmptyDueToReturn,
            'is_slow_moving_alert' => $isSlowMovingAlert,
            'last_sale_date' => $lastSaleDate,
            'days_since_last_sale' => $daysSinceLastSale,
            'sales_180d' => $sales180d,
            'promo_note' => $promoNote,
            'over_order_reason' => null,
        ];
    }

    public function getPoRiskSummaryProperty(): array
    {
        $totalCount = 0;
        $totalAmount = 0.0;
        $overCount = 0;
        $overAmount = 0.0;
        $overExcessQty = 0.0;
        $overExcessAmount = 0.0;
        $slowCount = 0;
        $slowAmount = 0.0;
        $deadCount = 0;
        $deadAmount = 0.0;

        foreach ($this->cart as $item) {
            $qty = (float) ($item['qty'] ?? 0);
            if ($qty <= 0) {
                continue;
            }
            $totalCount++;
            $subtotal = (float) ($item['subtotal'] ?? 0);
            $totalAmount += $subtotal;

            $qtySaran = (float) ($item['qty_saran'] ?? 0);
            if ($qty > $qtySaran) {
                $overCount++;
                $overAmount += $subtotal;
                $excessQty = $qty - $qtySaran;
                $overExcessQty += $excessQty;
                $unitNet = $qty > 0 ? ($subtotal / $qty) : (float) ($item['unit_cost'] ?? 0);
                $overExcessAmount += ($excessQty * $unitNet);
            }

            $isDead = (float) ($item['sales_90d'] ?? 0) <= 0 && (float) ($item['avg_bln'] ?? 0) <= 0;
            $isSlowOrDead = !empty($item['is_empty_due_to_return'])
                || !empty($item['is_slow_moving_alert'])
                || $isDead;

            if ($isSlowOrDead) {
                $slowCount++;
                $slowAmount += $subtotal;
            }
            if ($isDead) {
                $deadCount++;
                $deadAmount += $subtotal;
            }
        }

        $slowPercent = $totalAmount > 0 ? round(($slowAmount / $totalAmount) * 100, 1) : 0.0;
        $healthyCount = max(0, $totalCount - $slowCount);
        $healthyAmount = max(0.0, $totalAmount - $slowAmount);
        $healthyPercent = $totalAmount > 0 ? round(($healthyAmount / $totalAmount) * 100, 1) : 0.0;

        return [
            'total_count' => $totalCount,
            'total_amount' => $totalAmount,
            'over_count' => $overCount,
            'over_amount' => $overAmount,
            'over_excess_qty' => $overExcessQty,
            'over_excess_amount' => $overExcessAmount,
            'slow_count' => $slowCount,
            'slow_amount' => $slowAmount,
            'slow_percent' => $slowPercent,
            'dead_count' => $deadCount,
            'dead_amount' => $deadAmount,
            'healthy_count' => $healthyCount,
            'healthy_amount' => $healthyAmount,
            'healthy_percent' => $healthyPercent,
        ];
    }

    public function openStockCardModal(string $productId, string $productName = ''): void
    {
        $this->stockCardProductId = $productId;
        $this->stockCardProductName = $productName;
        $this->showStockCardModal = true;
    }

    public function closeStockCardModal(): void
    {
        $this->showStockCardModal = false;
        $this->stockCardProductId = null;
        $this->stockCardProductName = '';
    }

    public function discontinueBranchProduct($productId)
    {
        if (empty($this->branch_id)) {
            Notification::make()->title('Pilih lokasi cabang terlebih dahulu!')->warning()->send();
            return;
        }

        $stock = Stock::where('product_id', $productId)
            ->where('branch_id', $this->branch_id)
            ->first();

        if ($stock) {
            $stock->is_active = false;
            $stock->save();

            // Hapus produk dari keranjang PO saat ini
            $existingIndex = collect($this->cart)->search(fn($item) => $item['product_id'] == $productId);
            if ($existingIndex !== false) {
                unset($this->cart[$existingIndex]);
                $this->cart = array_values($this->cart);
                $this->calculateTotals();
            }

            Notification::make()
                ->title('Produk berhasil di-discontinue untuk cabang ini.')
                ->success()
                ->send();
        } else {
            Notification::make()->title('Data stok cabang tidak ditemukan!')->warning()->send();
        }
    }

    public function openPromoModal()
    {
        if (empty($this->supplier_id)) {
            Notification::make()->title('Pilih Supplier terlebih dahulu sebelum memuat promo!')->warning()->send();
            return;
        }

        $this->showPromoModal = true;
        $this->promoErrorMessage = '';
    }

    public function closePromoModal()
    {
        $this->showPromoModal = false;
        $this->promoErrorMessage = '';
    }

    public function updatedPromoFile()
    {
        $this->promoErrorMessage = '';
        if (!$this->promoFile) return;

        try {
            $service = app(PromoParserService::class);
            $path = $this->promoFile->getRealPath();
            $this->excelSheets = $service->getSheetNames($path);
            $this->selectedSheet = $this->excelSheets[0] ?? '';
            $this->detectHeadersForSelectedSheet();
        } catch (\Throwable $e) {
            $this->promoErrorMessage = 'Gagal membaca file Excel: ' . $e->getMessage();
        }
    }

    public function updatedSelectedSheet()
    {
        $this->detectHeadersForSelectedSheet();
    }

    public function detectHeadersForSelectedSheet()
    {
        if (!$this->promoFile) return;

        try {
            $service = app(PromoParserService::class);
            $path = $this->promoFile->getRealPath();
            $detected = $service->detectHeaders($path, $this->selectedSheet);

            $this->excelColumns = $detected['columns'] ?? [];
            $this->selectedBarcodeCol = $detected['barcode_col'] ?? 'A';
            $this->selectedPromoCol = $detected['promo_col'] ?? 'D';
            $this->selectedNameCol = $detected['name_col'] ?? 'C';
            $this->startRow = ($detected['header_row'] ?? 1) + 1;
        } catch (\Throwable $e) {
            $this->promoErrorMessage = 'Gagal mendeteksi header sheet: ' . $e->getMessage();
        }
    }

    public function processPromoData()
    {
        $this->promoErrorMessage = '';
        $service = app(PromoParserService::class);

        try {
            $parsedRaw = [];
            if ($this->promoSource === 'excel') {
                if (!$this->promoFile) {
                    $this->promoErrorMessage = 'Silakan pilih/upload file Excel terlebih dahulu.';
                    return;
                }
                $path = $this->promoFile->getRealPath();
                $parsedRaw = $service->parseExcel(
                    $path,
                    $this->selectedSheet,
                    $this->selectedBarcodeCol,
                    $this->selectedPromoCol,
                    $this->selectedNameCol,
                    (int)$this->startRow
                );
            } else {
                if (empty(trim($this->promoText))) {
                    $this->promoErrorMessage = 'Silakan tempel (paste) teks WhatsApp terlebih dahulu.';
                    return;
                }
                $parsedRaw = $service->parseWhatsAppText($this->promoText);
            }

            if (empty($parsedRaw)) {
                $this->promoErrorMessage = 'Tidak ada data barcode dan promo yang berhasil dibaca. Pastikan format kolom/teks sesuai.';
                return;
            }

            // Hubungkan dengan data inventaris toko
            $this->parsedPromoItems = $service->matchWithInventory($parsedRaw, $this->branch_id, $this->cart);

            $matchedCount = collect($this->parsedPromoItems)->where('is_matched', true)->count();
            Notification::make()
                ->title("Berhasil membaca " . count($this->parsedPromoItems) . " promo ({$matchedCount} cocok dengan master barang).")
                ->success()
                ->send();

        } catch (\Throwable $e) {
            $this->promoErrorMessage = 'Terjadi kesalahan saat memproses promo: ' . $e->getMessage();
        }
    }

    public function togglePromoItemSelection($index)
    {
        if (isset($this->parsedPromoItems[$index])) {
            $this->parsedPromoItems[$index]['selected'] = !$this->parsedPromoItems[$index]['selected'];
        }
    }

    public function setAllPromoSelection($state)
    {
        foreach ($this->parsedPromoItems as &$item) {
            if ($item['is_matched']) {
                $item['selected'] = $state;
            }
        }
    }

    public function selectOnlyNeedOrderPromo()
    {
        foreach ($this->parsedPromoItems as &$item) {
            if ($item['is_matched']) {
                $item['selected'] = ($item['recommendation'] === 'need_order' || $item['in_cart']);
            }
        }
    }

    public function applyPromoToCart()
    {
        if (empty($this->parsedPromoItems)) return;

        $updatedCartCount = 0;
        $addedCartCount = 0;

        foreach ($this->parsedPromoItems as $promoItem) {
            if (!$promoItem['is_matched'] || empty($promoItem['selected'])) {
                continue;
            }

            // Cari jika sudah ada di keranjang
            $cartIndex = collect($this->cart)->search(fn($ci) => $ci['product_id'] == $promoItem['product_id']);

            if ($cartIndex !== false) {
                // Perbarui diskon & promo note
                if ((float)$promoItem['disc_percent'] > 0) {
                    $this->cart[$cartIndex]['discount_1'] = (float)$promoItem['disc_percent'];
                }
                if (!empty($promoItem['promo_note'])) {
                    $this->cart[$cartIndex]['promo_note'] = $promoItem['promo_note'];
                }
                $this->recalculateRow($cartIndex);
                $updatedCartCount++;
            } elseif (!$this->updateExistingCartOnly) {
                // Tambahkan barang baru ke keranjang
                $product = Product::find($promoItem['product_id']);
                if ($product) {
                    $qtyToOrder = $promoItem['qty_saran'] > 0 ? (float)$promoItem['qty_saran'] : 0;
                    $discounts = [];
                    if ((float)$promoItem['disc_percent'] > 0) {
                        $discounts['discount_1'] = (float)$promoItem['disc_percent'];
                    }

                    $this->cart[] = $this->resolveCartItemData(
                        $product,
                        $this->branch_id,
                        $qtyToOrder,
                        (float)$promoItem['qty_saran'],
                        null,
                        $discounts,
                        null,
                        $promoItem['promo_note']
                    );
                    $this->recalculateRow(count($this->cart) - 1);
                    $addedCartCount++;
                }
            }
        }

        $this->calculateTotals();
        $this->showPromoModal = false;

        $msg = [];
        if ($updatedCartCount > 0) $msg[] = "{$updatedCartCount} diskon keranjang diperbarui";
        if ($addedCartCount > 0) $msg[] = "{$addedCartCount} barang promo ditambahkan";

        if (empty($msg)) {
            Notification::make()->title('Tidak ada item yang diterapkan ke keranjang.')->info()->send();
        } else {
            Notification::make()->title(implode(', ', $msg) . '.')->success()->send();
        }
    }

    private function buildPoItemPayload(array $item): array
    {
        return [
            'product_id' => $item['product_id'],
            'quantity_suggested' => $item['qty_saran'] ?? 0,
            'sales_30d' => $item['avg_bln'] ?? 0,
            'quantity_ordered' => $item['qty'],
            'unit_cost' => $item['unit_cost'],
            'discount_1' => $item['discount_1'],
            'discount_2' => $item['discount_2'],
            'discount_3' => $item['discount_3'],
            'subtotal' => $item['subtotal'],
            'promo_note' => $item['promo_note'] ?? null,
            'over_order_reason' => $item['over_order_reason'] ?? null,
        ];
    }

    private function hasHeaderChanges(PurchaseOrder $po, array $data): bool
    {
        foreach (['supplier_id', 'supplier_division_id', 'branch_id', 'po_number', 'faktur', 'status', 'notes', 'over_order_reason'] as $field) {
            if ((string) ($po->{$field} ?? '') !== (string) ($data[$field] ?? '')) {
                return true;
            }
        }

        foreach (['po_date', 'expired_date'] as $dateField) {
            $oldDate = $po->{$dateField} instanceof \Carbon\CarbonInterface
                ? $po->{$dateField}->format('Y-m-d')
                : (string) ($po->{$dateField} ?? '');
            if ($oldDate !== (string) ($data[$dateField] ?? '')) {
                return true;
            }
        }

        if (abs((float) ($po->total_amount ?? 0) - (float) ($data['total_amount'] ?? 0)) > 0.01) {
            return true;
        }

        return false;
    }

    private function hasItemChanged(PurchaseOrderItem $oldItem, array $payload): bool
    {
        foreach (['quantity_ordered', 'unit_cost', 'discount_1', 'discount_2', 'discount_3', 'subtotal'] as $field) {
            if (abs((float) ($oldItem->{$field} ?? 0) - (float) ($payload[$field] ?? 0)) > 0.01) {
                return true;
            }
        }

        foreach (['promo_note', 'over_order_reason'] as $strField) {
            if ((string) ($oldItem->{$strField} ?? '') !== (string) ($payload[$strField] ?? '')) {
                return true;
            }
        }

        return false;
    }

    public function render()
    {
        $suppliersList = Supplier::where('is_active', true)
            ->when($this->supplier_id, fn($q) => $q->orWhere('id', $this->supplier_id))
            ->orderBy('name', 'asc')
            ->get();
        $selectedSupplier = $this->supplier_id ? $suppliersList->firstWhere('id', $this->supplier_id) : null;

        return view('livewire.purchase-order-pos', [
            'branches' => Branch::all(),
            'suppliers' => $suppliersList,
            'topHistory' => PurchaseOrder::where('status', 'DRAFT')->latest()->limit(10)->get(),
            'riskSummary' => $this->getPoRiskSummaryProperty(),
            'visitCycleDays' => $selectedSupplier ? (int) ($selectedSupplier->default_inventory_days ?? 14) : null,
            'leadTimeDays' => $selectedSupplier ? (int) ($selectedSupplier->default_lead_time_days ?? 0) : 0,
        ]);
    }
}


