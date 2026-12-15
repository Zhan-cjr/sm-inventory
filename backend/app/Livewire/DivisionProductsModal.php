<?php

namespace App\Livewire;

use Livewire\Component;
use App\Models\Product;
use App\Models\Stock;
use App\Models\Supplier;
use App\Models\SupplierDivision;
use Illuminate\Support\Facades\DB;

class DivisionProductsModal extends Component
{
    public $divisionId = null;
    public $supplierId = null;
    public $isUnassigned = false;
    public $search = '';
    public $selectedProducts = [];
    public $selectAll = false;

    // Tambah Barang Modal
    public $showAddModal = false;
    public $addSearch = '';
    public $addSelectedProducts = [];

    // Pindah Supplier / Sub Divisi Modal
    public $showMoveModal = false;
    public $targetSupplierId = '';
    public $targetDivisionId = '';

    public function mount($divisionId = null, $supplierId = null, $isUnassigned = false)
    {
        $this->divisionId = $divisionId;
        $this->supplierId = $supplierId;
        $this->isUnassigned = (bool) $isUnassigned || ($divisionId === 'unassigned') || (!$divisionId && $supplierId);

        if (!$this->isUnassigned && $divisionId) {
            $division = SupplierDivision::find($divisionId);
            if ($division) {
                $this->supplierId = $division->supplier_id;
            }
        }
    }

    protected function buildProductsQuery()
    {
        $userBranchId = auth()->user()?->branch_id;

        if ($this->isUnassigned) {
            if ($userBranchId) {
                $query = Product::where(function ($q) use ($userBranchId) {
                    $q->whereHas('stocks', function ($sq) use ($userBranchId) {
                        $sq->where('branch_id', $userBranchId)
                           ->where('supplier_id', $this->supplierId)
                           ->whereNull('supplier_division_id');
                    })->orWhere(function ($sq) use ($userBranchId) {
                        $sq->where('supplier_id', $this->supplierId)
                           ->whereNull('supplier_division_id')
                           ->whereDoesntHave('stocks', function ($sub) use ($userBranchId) {
                               $sub->where('branch_id', $userBranchId)
                                   ->whereNotNull('supplier_id');
                           });
                    });
                });
            } else {
                $query = Product::where('supplier_id', $this->supplierId)->whereNull('supplier_division_id');
            }
        } else {
            if ($userBranchId) {
                $query = Product::where(function ($q) use ($userBranchId) {
                    $q->whereHas('stocks', function ($sq) use ($userBranchId) {
                        $sq->where('branch_id', $userBranchId)
                           ->where('supplier_division_id', $this->divisionId);
                    })->orWhere(function ($sq) use ($userBranchId) {
                        $sq->where('supplier_division_id', $this->divisionId)
                           ->whereDoesntHave('stocks', function ($sub) use ($userBranchId) {
                               $sub->where('branch_id', $userBranchId)
                                   ->whereNotNull('supplier_id');
                           });
                    });
                });
            } else {
                $query = Product::where('supplier_division_id', $this->divisionId);
            }
        }

        if (!empty($this->search)) {
            $s = '%' . trim($this->search) . '%';
            $query->where(function ($q) use ($s) {
                $q->where('name', 'like', $s)
                  ->orWhere('barcode', 'like', $s)
                  ->orWhere('sku', 'like', $s);
            });
        }

        return $query;
    }

    public function updatedSelectAll($val)
    {
        if ($val) {
            $this->selectedProducts = $this->buildProductsQuery()
                ->pluck('id')
                ->map(fn($id) => (string) $id)
                ->toArray();
        } else {
            $this->selectedProducts = [];
        }
    }

    public function openAddModal()
    {
        $this->addSelectedProducts = [];
        $this->addSearch = '';
        $this->showAddModal = true;
    }

    public function closeAddModal()
    {
        $this->showAddModal = false;
    }

    public function addProductsToDivision()
    {
        if (empty($this->addSelectedProducts)) {
            session()->flash('error', 'Pilih minimal satu barang untuk ditambahkan.');
            return;
        }

        DB::beginTransaction();
        try {
            $targetDivId = $this->isUnassigned ? null : $this->divisionId;
            $userBranchId = auth()->user()?->branch_id;

            if ($userBranchId) {
                // User cabang: hanya ubah override supplier pada tabel stocks cabang sendiri
                $products = Product::whereIn('id', $this->addSelectedProducts)->get();
                foreach ($products as $product) {
                    $stock = Stock::firstOrNew([
                        'product_id' => $product->id,
                        'branch_id' => $userBranchId,
                    ]);
                    $stock->supplier_id = $this->supplierId;
                    $stock->supplier_division_id = $targetDivId;
                    $stock->syncDefaultPricesFromProduct($product);
                    $stock->save();
                }
            } else {
                // Superadmin / Pusat: ubah master produk, dan sinkronkan hanya stok yang belum di-override ke supplier lain
                Product::whereIn('id', $this->addSelectedProducts)
                    ->update([
                        'supplier_id' => $this->supplierId,
                        'supplier_division_id' => $targetDivId,
                    ]);

                Stock::whereIn('product_id', $this->addSelectedProducts)
                    ->where(function ($q) {
                        $q->whereNull('supplier_id')
                          ->orWhere('supplier_id', $this->supplierId);
                    })
                    ->update([
                        'supplier_id' => $this->supplierId,
                        'supplier_division_id' => $targetDivId,
                    ]);
            }

            DB::commit();

            $count = count($this->addSelectedProducts);
            $this->addSelectedProducts = [];
            $this->showAddModal = false;
            $msg = $this->isUnassigned
                ? "{$count} barang berhasil dipindahkan ke status Tanpa Sub-Divisi."
                : "{$count} barang berhasil ditambahkan ke sub-divisi ini.";
            session()->flash('success', $msg);
        } catch (\Exception $e) {
            DB::rollBack();
            session()->flash('error', 'Gagal menambahkan barang: ' . $e->getMessage());
        }
    }

    public function openMoveModal($singleId = null)
    {
        if ($singleId) {
            $this->selectedProducts = [(string) $singleId];
        }

        if (empty($this->selectedProducts)) {
            session()->flash('error', 'Pilih minimal satu barang untuk dipindahkan.');
            return;
        }

        if ($this->isUnassigned) {
            $this->targetSupplierId = (string) $this->supplierId;
        } else {
            $division = SupplierDivision::find($this->divisionId);
            $this->targetSupplierId = $division ? (string) $division->supplier_id : '';
        }

        $this->targetDivisionId = '';
        $this->showMoveModal = true;
    }

    public function closeMoveModal()
    {
        $this->showMoveModal = false;
    }

    public function executeMove()
    {
        if (empty($this->selectedProducts)) {
            session()->flash('error', 'Tidak ada barang yang dipilih.');
            return;
        }

        if (empty($this->targetSupplierId)) {
            session()->flash('error', 'Silakan pilih Supplier tujuan.');
            return;
        }

        DB::beginTransaction();
        try {
            $targetDivId = !empty($this->targetDivisionId) ? $this->targetDivisionId : null;
            $userBranchId = auth()->user()?->branch_id;

            if ($userBranchId) {
                // User cabang: hanya ubah override supplier pada tabel stocks cabang sendiri
                $products = Product::whereIn('id', $this->selectedProducts)->get();
                foreach ($products as $product) {
                    $stock = Stock::firstOrNew([
                        'product_id' => $product->id,
                        'branch_id' => $userBranchId,
                    ]);
                    $stock->supplier_id = $this->targetSupplierId;
                    $stock->supplier_division_id = $targetDivId;
                    $stock->syncDefaultPricesFromProduct($product);
                    $stock->save();
                }
            } else {
                // Superadmin / Pusat: ubah master produk, dan hanya update stok yang mengikuti supplier lama (jangan timpa override cabang lain)
                $updates = [
                    'supplier_id' => $this->targetSupplierId,
                    'supplier_division_id' => $targetDivId,
                ];

                Product::whereIn('id', $this->selectedProducts)->update($updates);

                Stock::whereIn('product_id', $this->selectedProducts)
                    ->where('supplier_id', $this->supplierId)
                    ->update([
                        'supplier_id' => $this->targetSupplierId,
                        'supplier_division_id' => $targetDivId,
                    ]);
            }

            DB::commit();

            $count = count($this->selectedProducts);
            $this->selectedProducts = [];
            $this->showMoveModal = false;
            $this->selectAll = false;
            session()->flash('success', "{$count} barang berhasil dipindahkan ke supplier/sub-divisi tujuan.");
        } catch (\Exception $e) {
            DB::rollBack();
            session()->flash('error', 'Gagal memindahkan barang: ' . $e->getMessage());
        }
    }

    public function detachProduct($productId)
    {
        DB::beginTransaction();
        try {
            $userBranchId = auth()->user()?->branch_id;

            if ($userBranchId) {
                $stock = Stock::firstOrNew([
                    'product_id' => $productId,
                    'branch_id' => $userBranchId,
                ]);
                if (!$stock->exists) {
                    $product = Product::findOrFail($productId);
                    $stock->supplier_id = $this->supplierId;
                    $stock->syncDefaultPricesFromProduct($product);
                }
                $stock->supplier_division_id = null;
                $stock->save();
            } else {
                Product::where('id', $productId)->update(['supplier_division_id' => null]);
                Stock::where('product_id', $productId)
                    ->where(function ($q) {
                        $q->whereNull('supplier_id')
                          ->orWhere('supplier_id', $this->supplierId);
                    })
                    ->update(['supplier_division_id' => null]);
            }

            DB::commit();
            session()->flash('success', 'Barang berhasil dilepaskan dari sub-divisi ini.');
        } catch (\Exception $e) {
            DB::rollBack();
            session()->flash('error', 'Gagal melepaskan barang: ' . $e->getMessage());
        }
    }

    public function render()
    {
        if ($this->isUnassigned) {
            $supplier = Supplier::findOrFail($this->supplierId);
            $division = null;
        } else {
            $division = SupplierDivision::with(['supplier', 'branch', 'creator'])->findOrFail($this->divisionId);
            $supplier = $division->supplier;
        }

        $products = $this->buildProductsQuery()
            ->with(['category', 'stocks'])
            ->orderBy('name')
            ->get();

        // Candidates for Add Modal
        $addCandidates = collect();
        if ($this->showAddModal && $supplier) {
            $addQuery = Product::where('supplier_id', $supplier->id)
                ->with(['category', 'supplierDivision']);

            if ($this->isUnassigned) {
                $addQuery->whereNotNull('supplier_division_id');
            } else {
                $addQuery->where(function ($q) {
                    $q->whereNull('supplier_division_id')
                      ->orWhere('supplier_division_id', '!=', $this->divisionId);
                });
            }

            if (!empty($this->addSearch)) {
                $s = '%' . trim($this->addSearch) . '%';
                $addQuery->where(function ($q) use ($s) {
                    $q->where('name', 'like', $s)
                      ->orWhere('barcode', 'like', $s)
                      ->orWhere('sku', 'like', $s);
                });
            }

            $addCandidates = $addQuery->orderBy('name')->limit(40)->get();
        }

        // Target divisions for Move Modal
        $targetDivisions = collect();
        if ($this->showMoveModal && $this->targetSupplierId) {
            $targetDivisions = SupplierDivision::where('supplier_id', $this->targetSupplierId)
                ->orderBy('name')
                ->get();
        }

        $allSuppliers = Supplier::where('is_active', true)->orderBy('name')->get(['id', 'code', 'name']);

        return view('livewire.division-products-modal', [
            'division' => $division,
            'supplier' => $supplier,
            'products' => $products,
            'addCandidates' => $addCandidates,
            'targetDivisions' => $targetDivisions,
            'allSuppliers' => $allSuppliers,
            'isUnassigned' => $this->isUnassigned,
        ]);
    }
}
