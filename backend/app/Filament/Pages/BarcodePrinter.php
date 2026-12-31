<?php

namespace App\Filament\Pages;

use Filament\Pages\Page;
use Filament\Forms\Contracts\HasForms;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\TextInput;
use Filament\Actions\Action;
use App\Models\Product;
use App\Models\GoodsReceipt;
use App\Models\Branch;
use App\Models\Stock;
use App\Models\BarcodePrintDraft;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Cache;
use BezhanSalleh\FilamentShield\Traits\HasPageShield;

class BarcodePrinter extends Page implements HasForms
{
    use InteractsWithForms;
    use HasPageShield;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-qr-code';
    protected static \UnitEnum|string|null $navigationGroup = 'UTILITY';
    protected static ?string $title = 'Cetak Barcode & Pricecard';
    protected static ?string $navigationLabel = 'Cetak Barcode';
    protected static ?int $navigationSort = 10;

    protected string $view = 'filament.pages.barcode-printer';

    public ?array $data = [];

    public array $loaded_draft_ids = [];

    public function mount(): void
    {
        $this->form->fill([
            'branch_id' => auth()->user()->branch_id,
            'date_type' => 'cetak',
            'custom_date' => null,
            'add_product_id' => null,
            'print_items' => []
        ]);

        $rawGrIds = request()->query('goods_receipt_ids') ?? request()->query('goods_receipt_id');
        if (!empty($rawGrIds)) {
            if (is_string($rawGrIds)) {
                $rawGrIds = urldecode($rawGrIds);
                $idList = array_filter(array_map('trim', explode(',', $rawGrIds)));
            } elseif (is_array($rawGrIds)) {
                $idList = array_filter(array_map('trim', $rawGrIds));
            } else {
                $idList = [];
            }

            if (!empty($idList)) {
                $this->loadReceiptItemsByIds($idList);
            }
        }
    }

    public function loadReceiptItemsByIds(array $goodsReceiptIds, string $copiesMode = 'received', int $customCopies = 1): int
    {
        $goodsReceiptIds = array_filter($goodsReceiptIds);
        if (empty($goodsReceiptIds)) return 0;

        $receipts = GoodsReceipt::with(['items.product', 'supplier', 'branch'])->whereIn('id', $goodsReceiptIds)->get();
        if ($receipts->isEmpty()) return 0;

        // Auto-set branch if user has no branch set and receipts belong to the same branch
        $branchIds = $receipts->pluck('branch_id')->filter()->unique();
        if ($branchIds->count() === 1 && empty($this->data['branch_id']) && !auth()->user()->branch_id) {
            $this->data['branch_id'] = $branchIds->first();
            $this->form->fill(array_merge($this->data, ['branch_id' => $branchIds->first()]));
        }

        $branchId = $this->data['branch_id'] ?? auth()->user()->branch_id;
        $currentItems = $this->data['print_items'] ?? [];
        $existingMap = [];
        foreach ($currentItems as $idx => $it) {
            $existingMap[$it['product_id']] = $idx;
        }

        $countAdded = 0;
        $receiptNumbers = $receipts->pluck('receipt_number')->take(3)->implode(', ');
        if ($receipts->count() > 3) {
            $receiptNumbers .= ' (+' . ($receipts->count() - 3) . ' lainnya)';
        }

        foreach ($receipts as $receipt) {
            foreach ($receipt->items as $item) {
                $product = $item->product;
                if (!$product || !$product->is_active || $product->product_type === 'digital') {
                    continue;
                }

                if ($copiesMode === 'single') {
                    $copies = 1;
                } elseif ($copiesMode === 'custom') {
                    $copies = max(1, $customCopies);
                } else {
                    $copies = (int)($item->quantity_received > 0 ? $item->quantity_received : 1);
                }

                if (isset($existingMap[$product->id])) {
                    $idx = $existingMap[$product->id];
                    $currentItems[$idx]['copies'] += $copies;
                } else {
                    $stock = $branchId ? Stock::where('product_id', $product->id)->where('branch_id', $branchId)->first() : null;
                    $price = ($stock && $stock->selling_price > 0) ? $stock->selling_price : $product->selling_price;
                    $velocity = static::getProductVelocityCategory($product->id, $branchId);

                    $currentItems[] = [
                        'product_id' => $product->id,
                        'name' => $product->name,
                        'sku' => $product->sku ?? '-',
                        'barcode' => $product->barcode ?? '-',
                        'price' => (float) $price,
                        'copies' => (int) $copies,
                        'velocity' => $velocity,
                    ];
                    $existingMap[$product->id] = count($currentItems) - 1;
                }
                $countAdded++;
            }
        }

        $this->data['print_items'] = $currentItems;

        if ($countAdded > 0) {
            \Filament\Notifications\Notification::make()
                ->title("Berhasil memuat {$countAdded} produk dari Penerimaan ({$receiptNumbers})")
                ->success()
                ->send();
        } else {
            \Filament\Notifications\Notification::make()
                ->title("Tidak ada produk fisik yang dapat dimuat dari Penerimaan ({$receiptNumbers})")
                ->warning()
                ->send();
        }

        return $countAdded;
    }

    public function form(\Filament\Schemas\Schema $schema): \Filament\Schemas\Schema
    {
        $userBranchId = auth()->user()->branch_id;

        return $schema
            ->schema([
                Select::make('branch_id')
                    ->label('Cabang Gudang/Toko')
                    ->options(Branch::pluck('name', 'id'))
                    ->default($userBranchId)
                    ->hidden(fn () => $userBranchId !== null)
                    ->live()
                    ->afterStateUpdated(fn ($state) => $this->refreshQueueBranchData($state))
                    ->required()
                    ->columnSpan(1),

                Select::make('date_type')
                    ->label('Tipe Tanggal (Label Tempel)')
                    ->options([
                        'cetak' => 'Tanggal Cetak Hari Ini',
                        'expired' => 'Tanggal Expired Produk',
                    ])
                    ->default('cetak')
                    ->live()
                    ->columnSpan(1),

                DatePicker::make('custom_date')
                    ->label('Pilih Tanggal Expired')
                    ->hidden(fn ($get) => $get('date_type') !== 'expired')
                    ->required(fn ($get) => $get('date_type') === 'expired')
                    ->columnSpan(1),

                Select::make('add_product_id')
                    ->label('🔎 Cari & Tambah Produk Ke Antrean (Ketik Nama / SKU / Barcode)')
                    ->searchable()
                    ->placeholder('Ketik nama barang fisik aktif, SKU, atau scan barcode...')
                    ->getSearchResultsUsing(function (string $search, $get) use ($userBranchId) {
                        $branchId = $userBranchId ?? $get('branch_id');
                        return Product::query()
                            ->where('products.is_active', true)
                            ->where(fn($q) => $q->where('products.product_type', '!=', 'digital')->orWhereNull('products.product_type'))
                            ->where(function($q) use ($search) {
                                $q->where('products.name', 'like', "%{$search}%")
                                  ->orWhere('products.sku', 'like', "%{$search}%")
                                  ->orWhere('products.barcode', 'like', "%{$search}%");
                            })
                            ->when($branchId, function($q) use ($branchId) {
                                $q->whereHas('stocks', fn($sq) => $sq->where('branch_id', $branchId)->where('is_active', true));
                            })
                            ->with(['stocks' => fn($sq) => $sq->when($branchId, fn($b) => $b->where('branch_id', $branchId))])
                            ->limit(30)
                            ->get()
                            ->mapWithKeys(function ($p) use ($branchId) {
                                $stock = $branchId ? $p->stocks->where('branch_id', $branchId)->first() : $p->stocks->first();
                                $price = ($stock && $stock->selling_price > 0) ? $stock->selling_price : $p->selling_price;
                                $stockQty = $stock ? (float)$stock->quantity_on_hand : 0;
                                return [$p->id => "{$p->name} [Rp " . number_format($price, 0, ',', '.') . " | Stok: {$stockQty}] (Barcode: " . ($p->barcode ?? '-') . " / SKU: {$p->sku})"];
                            })
                            ->toArray();
                    })
                    ->getOptionLabelUsing(fn ($value): ?string => Product::find($value)?->name)
                    ->live()
                    ->afterStateUpdated(function ($state, callable $set) {
                        if ($state) {
                            $this->addProductToQueue($state);
                            $set('add_product_id', null);
                        }
                    })
                    ->columnSpan('full'),
            ])
            ->columns(3)
            ->statePath('data');
    }

    public static function getProductVelocityCategory(string $productId, ?string $branchId): array
    {
        $ninetyDaysAgo = \Carbon\Carbon::now()->subDays(90);

        $qtySold = (float) \Illuminate\Support\Facades\DB::table('transaction_items as ti')
            ->join('transactions as t', 't.id', '=', 'ti.transaction_id')
            ->where('ti.product_id', $productId)
            ->when($branchId, fn($q) => $q->where('t.branch_id', $branchId))
            ->where('t.transaction_date', '>=', $ninetyDaysAgo)
            ->where(fn($q) => $q->where('t.is_voided', false)->orWhereNull('t.is_voided'))
            ->sum('ti.quantity');

        // Cek umur produk di cabang untuk normalisasi cerdas produk baru (< 90 hari)
        $stockCreated = $branchId ? \App\Models\Stock::where('product_id', $productId)->where('branch_id', $branchId)->value('created_at') : null;
        $daysActive = $stockCreated ? max(1, min(90, (int) \Carbon\Carbon::parse($stockCreated)->diffInDays(now()) + 1)) : 90;
        $normalized90d = $daysActive < 90 ? ($qtySold / $daysActive) * 90 : $qtySold;
        $avgMonthly = round($normalized90d / 3, 1);

        if ($normalized90d >= 90) {
            return [
                'type' => 'FAST',
                'label' => 'Fast Moving',
                'color' => '#10b981', // Emerald green
                'badge_color' => 'success',
                'qty_90d' => (int) $qtySold,
                'avg_monthly' => $avgMonthly,
                'desc' => "Sangat Laku di cabang ini (~{$avgMonthly} pcs/bln)",
            ];
        } elseif ($normalized90d >= 15) {
            return [
                'type' => 'MEDIUM',
                'label' => 'Medium / Reguler',
                'color' => '#0284c7', // Sky blue
                'badge_color' => 'info',
                'qty_90d' => (int) $qtySold,
                'avg_monthly' => $avgMonthly,
                'desc' => "Penjualan stabil di cabang ini (~{$avgMonthly} pcs/bln)",
            ];
        } elseif ($normalized90d > 0) {
            return [
                'type' => 'SLOW',
                'label' => 'Slow Moving',
                'color' => '#f59e0b', // Amber / Orange
                'badge_color' => 'warning',
                'qty_90d' => (int) $qtySold,
                'avg_monthly' => $avgMonthly,
                'desc' => "Kurang laku di cabang ini (~{$avgMonthly} pcs/bln)",
            ];
        } else {
            return [
                'type' => 'DEAD',
                'label' => 'Dead Stock / Pasif',
                'color' => '#64748b', // Slate gray
                'badge_color' => 'gray',
                'qty_90d' => 0,
                'avg_monthly' => 0,
                'desc' => 'Belum ada penjualan 90 hari di cabang ini',
            ];
        }
    }

    public function refreshQueueBranchData(?string $newBranchId): void
    {
        if (empty($this->data['print_items'])) return;

        $items = $this->data['print_items'];
        foreach ($items as &$item) {
            $productId = $item['product_id'] ?? null;
            if (!$productId) continue;

            $stock = $newBranchId ? Stock::where('product_id', $productId)->where('branch_id', $newBranchId)->first() : null;
            $product = Product::find($productId);
            if ($product) {
                $item['price'] = ($stock && $stock->selling_price > 0) ? (float)$stock->selling_price : (float)$product->selling_price;
            }
            $item['velocity'] = static::getProductVelocityCategory($productId, $newBranchId);
        }
        $this->data['print_items'] = $items;

        \Filament\Notifications\Notification::make()
            ->title('Data antrean cetak diperbarui sesuai cabang terpilih')
            ->info()
            ->send();
    }

    public function addProductToQueue($productId, $copies = 1): void
    {
        $product = Product::find($productId);
        if (!$product) return;

        $currentItems = $this->data['print_items'] ?? [];
        $branchId = $this->data['branch_id'] ?? auth()->user()->branch_id;

        // Check if product already in queue
        $existingIndex = null;
        foreach ($currentItems as $idx => $item) {
            if (($item['product_id'] ?? null) == $product->id) {
                $existingIndex = $idx;
                break;
            }
        }

        if ($existingIndex !== null) {
            $currentItems[$existingIndex]['copies'] += $copies;
        } else {
            $stock = $branchId ? Stock::where('product_id', $product->id)->where('branch_id', $branchId)->first() : null;
            $price = ($stock && $stock->selling_price > 0) ? $stock->selling_price : $product->selling_price;
            $velocity = static::getProductVelocityCategory($product->id, $branchId);

            $currentItems[] = [
                'product_id' => $product->id,
                'name' => $product->name,
                'sku' => $product->sku ?? '-',
                'barcode' => $product->barcode ?? '-',
                'price' => (float) $price,
                'copies' => (int) $copies,
                'velocity' => $velocity,
            ];
        }

        $this->data['print_items'] = $currentItems;

        \Filament\Notifications\Notification::make()
            ->title("{$product->name} ditambahkan ke antrean")
            ->success()
            ->send();
    }

    public function updateCopies($index, $copies): void
    {
        $copies = max(1, (int) $copies);
        if (isset($this->data['print_items'][$index])) {
            $this->data['print_items'][$index]['copies'] = $copies;
        }
    }

    public function changeCopiesStep($index, $delta): void
    {
        if (isset($this->data['print_items'][$index])) {
            $current = (int) ($this->data['print_items'][$index]['copies'] ?? 1);
            $next = max(1, $current + $delta);
            $this->data['print_items'][$index]['copies'] = $next;
        }
    }

    public function removeItem($index): void
    {
        if (isset($this->data['print_items'][$index])) {
            $name = $this->data['print_items'][$index]['name'] ?? 'Item';
            array_splice($this->data['print_items'], $index, 1);

            \Filament\Notifications\Notification::make()
                ->title("{$name} dihapus dari antrean")
                ->info()
                ->send();
        }
    }

    public function batchSetCopies(int $count = 1): void
    {
        $items = $this->data['print_items'] ?? [];
        if (empty($items)) {
            \Filament\Notifications\Notification::make()
                ->title('Tidak ada item di dalam antrean')
                ->warning()
                ->send();
            return;
        }

        foreach ($items as &$item) {
            $item['copies'] = $count;
        }
        
        $this->data['print_items'] = $items;

        \Filament\Notifications\Notification::make()
            ->title("Jumlah cetak semua produk diubah menjadi {$count}")
            ->success()
            ->send();
    }

    public function clearAll(): void
    {
        $this->data['print_items'] = [];
        $this->loaded_draft_ids = [];
        \Filament\Notifications\Notification::make()
            ->title('Semua data antrean berhasil dikosongkan')
            ->success()
            ->send();
    }

    public function loadDraftById(string $draftId, string $copiesMode = 'draft'): int
    {
        $draft = BarcodePrintDraft::with(['items.product', 'branch', 'user'])->find($draftId);
        if (!$draft) {
            return 0;
        }

        if ($draft->branch_id && empty($this->data['branch_id']) && !auth()->user()->branch_id) {
            $this->data['branch_id'] = $draft->branch_id;
            $this->form->fill(array_merge($this->data, ['branch_id' => $draft->branch_id]));
        }

        $branchId = $this->data['branch_id'] ?? $draft->branch_id ?? auth()->user()->branch_id;
        $currentItems = $this->data['print_items'] ?? [];
        $existingMap = [];
        foreach ($currentItems as $idx => $it) {
            $existingMap[$it['product_id']] = $idx;
        }

        $countAdded = 0;
        foreach ($draft->items as $item) {
            $product = $item->product;
            if (!$product || !$product->is_active || $product->product_type === 'digital') {
                continue;
            }

            $copies = $copiesMode === 'single' ? 1 : max(1, (int) $item->copies);

            if (isset($existingMap[$product->id])) {
                $idx = $existingMap[$product->id];
                $currentItems[$idx]['copies'] += $copies;
            } else {
                $stock = $branchId ? Stock::where('product_id', $product->id)->where('branch_id', $branchId)->first() : null;
                $price = ($stock && $stock->selling_price > 0) ? $stock->selling_price : $product->selling_price;
                $velocity = static::getProductVelocityCategory($product->id, $branchId);

                $currentItems[] = [
                    'product_id' => $product->id,
                    'name' => $product->name,
                    'sku' => $product->sku ?? '-',
                    'barcode' => $product->barcode ?? '-',
                    'price' => (float) $price,
                    'copies' => (int) $copies,
                    'velocity' => $velocity,
                ];
                $existingMap[$product->id] = count($currentItems) - 1;
            }
            $countAdded++;
        }

        $this->data['print_items'] = $currentItems;

        if (!in_array($draft->id, $this->loaded_draft_ids, true)) {
            $this->loaded_draft_ids[] = $draft->id;
        }

        if ($countAdded > 0) {
            $label = $draft->title ?: $draft->draft_number;
            \Filament\Notifications\Notification::make()
                ->title("Berhasil memuat {$countAdded} produk dari Draft ({$label})")
                ->success()
                ->send();
        } else {
            \Filament\Notifications\Notification::make()
                ->title('Tidak ada produk fisik aktif pada draft ini')
                ->warning()
                ->send();
        }

        return $countAdded;
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('load_mobile_draft')
                ->label('Muat Draft Scan HP')
                ->icon('heroicon-o-device-phone-mobile')
                ->color('primary')
                ->modalHeading('Muat Draft Scan dari HP (PWA)')
                ->modalDescription('Pilih draft hasil scan dari menu Cek Barang PWA untuk dimuat ke antrean cetak.')
                ->modalWidth('xl')
                ->form([
                    \Filament\Forms\Components\Toggle::make('include_printed')
                        ->label('Tampilkan juga draft yang sudah pernah dicetak')
                        ->default(false)
                        ->live(),

                    Select::make('draft_id')
                        ->label('Pilih Draft Scan HP')
                        ->placeholder('Pilih draft antrean...')
                        ->searchable()
                        ->options(function ($get) {
                            $branchId = auth()->user()->branch_id ?? $this->data['branch_id'] ?? null;
                            $includePrinted = (bool) $get('include_printed');

                            return BarcodePrintDraft::query()
                                ->with(['user', 'branch'])
                                ->withCount('items')
                                ->withSum('items', 'copies')
                                ->when($branchId, fn($q) => $q->where('branch_id', $branchId))
                                ->when(!$includePrinted, fn($q) => $q->where('status', 'DRAFT'))
                                ->orderByDesc('created_at')
                                ->limit(30)
                                ->get()
                                ->mapWithKeys(function ($draft) {
                                    $date = $draft->created_at ? $draft->created_at->format('d/m H:i') : '-';
                                    $staff = $draft->user?->name ?? 'Staf';
                                    $title = $draft->title ?: $draft->draft_number;
                                    $statusTag = $draft->status === 'PRINTED' ? '[Sudah Cetak] ' : '';
                                    $itemsCount = (int) ($draft->items_count ?? 0);
                                    $copiesSum = (int) ($draft->items_sum_copies ?? 0);
                                    return [$draft->id => "{$statusTag}[{$date}] {$title} • {$staff} ({$itemsCount} item / {$copiesSum} lbr)"];
                                })
                                ->toArray();
                        })
                        ->required(),

                    Select::make('copies_mode')
                        ->label('Aturan Jumlah Lembar')
                        ->options([
                            'draft' => '📱 Sesuai Qty Draft Scan HP (Default)',
                            'single' => '🏷️ Tepat 1 Lembar Per Produk (Pricecard Rak)',
                        ])
                        ->default('draft')
                        ->required(),
                ])
                ->action(function (array $data) {
                    $this->loadDraftById(
                        $data['draft_id'],
                        $data['copies_mode'] ?? 'draft'
                    );
                }),

            Action::make('load_receipt')
                ->label('Load Data Penerimaan (GR)')
                ->icon('heroicon-o-arrow-down-tray')
                ->color('info')
                ->modalHeading('Load Data dari Penerimaan Barang (GR)')
                ->modalDescription('Cari dokumen penerimaan barang berdasarkan Nama Supplier, No. Faktur, No. PO, atau No. GR.')
                ->modalWidth('xl')
                ->form([
                    Select::make('goods_receipt_id')
                        ->label('Pilih Dokumen Penerimaan Barang')
                        ->placeholder('Ketik nama supplier, no faktur, no PO, atau no GR...')
                        ->searchable()
                        ->options(function () {
                            $branchId = auth()->user()->branch_id ?? $this->data['branch_id'] ?? null;
                            return GoodsReceipt::query()
                                ->with(['supplier', 'purchaseOrder'])
                                ->withCount('items')
                                ->when($branchId, fn($q) => $q->where('branch_id', $branchId))
                                ->where(fn($q) => $q->where('status', '!=', 'DRAFT')->orWhereNull('status'))
                                ->orderBy('receipt_date', 'desc')
                                ->limit(20)
                                ->get()
                                ->mapWithKeys(function ($gr) {
                                    $supplier = $gr->supplier?->name ?? 'Tanpa Supplier';
                                    $faktur = $gr->faktur_supplier ? " | Fak: {$gr->faktur_supplier}" : '';
                                    $po = $gr->purchaseOrder?->po_number ? " | PO: {$gr->purchaseOrder->po_number}" : '';
                                    $date = $gr->receipt_date ? $gr->receipt_date->format('d/m/Y') : '-';
                                    $items = "({$gr->items_count} item)";
                                    return [$gr->id => "[{$date}] {$gr->receipt_number} • {$supplier}{$faktur}{$po} {$items}"];
                                })
                                ->toArray();
                        })
                        ->getSearchResultsUsing(function (string $search) {
                            $branchId = auth()->user()->branch_id ?? $this->data['branch_id'] ?? null;
                            return GoodsReceipt::query()
                                ->with(['supplier', 'purchaseOrder'])
                                ->withCount('items')
                                ->when($branchId, fn($q) => $q->where('branch_id', $branchId))
                                ->where(fn($q) => $q->where('status', '!=', 'DRAFT')->orWhereNull('status'))
                                ->where(function ($q) use ($search) {
                                    $q->where('receipt_number', 'like', "%{$search}%")
                                      ->orWhere('faktur_supplier', 'like', "%{$search}%")
                                      ->orWhereHas('supplier', fn($sq) => $sq->where('name', 'like', "%{$search}%"))
                                      ->orWhereHas('purchaseOrder', fn($pq) => $pq->where('po_number', 'like', "%{$search}%"));
                                })
                                ->orderBy('receipt_date', 'desc')
                                ->limit(30)
                                ->get()
                                ->mapWithKeys(function ($gr) {
                                    $supplier = $gr->supplier?->name ?? 'Tanpa Supplier';
                                    $faktur = $gr->faktur_supplier ? " | Fak: {$gr->faktur_supplier}" : '';
                                    $po = $gr->purchaseOrder?->po_number ? " | PO: {$gr->purchaseOrder->po_number}" : '';
                                    $date = $gr->receipt_date ? $gr->receipt_date->format('d/m/Y') : '-';
                                    $items = "({$gr->items_count} item)";
                                    return [$gr->id => "[{$date}] {$gr->receipt_number} • {$supplier}{$faktur}{$po} {$items}"];
                                })
                                ->toArray();
                        })
                        ->getOptionLabelUsing(function ($value): ?string {
                            $gr = GoodsReceipt::with(['supplier', 'purchaseOrder'])->withCount('items')->find($value);
                            if (!$gr) return null;
                            $supplier = $gr->supplier?->name ?? 'Tanpa Supplier';
                            $faktur = $gr->faktur_supplier ? " | Fak: {$gr->faktur_supplier}" : '';
                            $po = $gr->purchaseOrder?->po_number ? " | PO: {$gr->purchaseOrder->po_number}" : '';
                            $date = $gr->receipt_date ? $gr->receipt_date->format('d/m/Y') : '-';
                            $items = "({$gr->items_count} item)";
                            return "[{$date}] {$gr->receipt_number} • {$supplier}{$faktur}{$po} {$items}";
                        })
                        ->required(),

                    Select::make('copies_mode')
                        ->label('Aturan Jumlah Lembar Barcode')
                        ->options([
                            'received' => '📦 Sesuai Qty Diterima Faktur (Label Tempel Produk)',
                            'single' => '🏷️ Tepat 1 Lembar Per Produk (Pricecard / Display Rak)',
                            'custom' => '🔢 Kustom Jumlah Lembar Tetap Per Produk',
                        ])
                        ->default('received')
                        ->live()
                        ->required(),

                    TextInput::make('custom_copies')
                        ->label('Jumlah Lembar Per Produk')
                        ->numeric()
                        ->default(2)
                        ->minValue(1)
                        ->maxValue(1000)
                        ->visible(fn ($get) => $get('copies_mode') === 'custom')
                        ->required(fn ($get) => $get('copies_mode') === 'custom'),
                ])
                ->action(function (array $data) {
                    $this->loadReceiptItemsByIds(
                        [$data['goods_receipt_id']],
                        $data['copies_mode'] ?? 'received',
                        (int)($data['custom_copies'] ?? 1)
                    );
                }),
                
            Action::make('export_excel')
                ->label('Export CSV / Excel')
                ->icon('heroicon-o-document-arrow-down')
                ->color('success')
                ->action(function () {
                    $items = $this->data['print_items'] ?? [];
                    if (empty($items)) {
                        \Filament\Notifications\Notification::make()
                            ->title('Tidak ada data untuk diexport')
                            ->danger()
                            ->send();
                        return;
                    }
                    
                    $productIds = collect($items)->pluck('product_id')->filter()->unique();
                    $products = Product::whereIn('id', $productIds)->get()->keyBy('id');

                    $csvData = "SKU,Barcode,Nama Barang,Harga Jual,Kuantitas\n";
                    foreach ($items as $item) {
                        $product = $products->get($item['product_id'] ?? null);
                        if (!$product) continue;

                        $name = str_replace('"', '""', $product->name);
                        $sku = $product->sku ?? '';
                        $barcode = $product->barcode ?? '';
                        $price = $item['price'] ?? 0;
                        $copies = (int) ($item['copies'] ?? 1);
                        
                        $csvData .= "\"{$sku}\",\"{$barcode}\",\"{$name}\",\"{$price}\",\"{$copies}\"\n";
                    }

                    return response()->streamDownload(function () use ($csvData) {
                        echo $csvData;
                    }, 'antrean_cetak_barcode.csv', [
                        'Content-Type' => 'text/csv',
                    ]);
                }),

            Action::make('clear_all')
                ->label('Kosongkan Semua')
                ->color('danger')
                ->icon('heroicon-o-trash')
                ->requiresConfirmation()
                ->action(fn() => $this->clearAll()),
        ];
    }
    
    public function printLabel()
    {
        return $this->processPrint('print.barcode.label');
    }

    public function printPricecard()
    {
        return $this->processPrint('print.barcode.pricecard');
    }

    protected function processPrint($routeName)
    {
        $items = $this->data['print_items'] ?? [];
        if (empty($items)) {
            \Filament\Notifications\Notification::make()
                ->title('Tidak ada item untuk dicetak')
                ->danger()
                ->send();
            return;
        }

        $sessionKey = (string) Str::uuid();
        Cache::put('print_queue_' . $sessionKey, $items, now()->addHours(1));

        if (!empty($this->loaded_draft_ids)) {
            BarcodePrintDraft::whereIn('id', $this->loaded_draft_ids)
                ->where('status', 'DRAFT')
                ->update([
                    'status' => 'PRINTED',
                    'printed_at' => now(),
                    'printed_by' => auth()->id(),
                ]);
        }

        $url = route($routeName, [
            'session_key' => $sessionKey,
            'branch_id' => $this->data['branch_id'] ?? auth()->user()->branch_id,
            'date_type' => $this->data['date_type'] ?? 'cetak',
            'custom_date' => $this->data['custom_date'] ?? null,
        ]);
        
        $this->dispatch('open-url-new-tab', url: $url);
    }
}
