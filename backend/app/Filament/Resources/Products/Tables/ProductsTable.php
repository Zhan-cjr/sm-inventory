<?php

namespace App\Filament\Resources\Products\Tables;

use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Table;

class ProductsTable
{
    public static function resolveActiveBranchId(\Filament\Tables\Contracts\HasTable $livewire): ?string
    {
        $user = \Illuminate\Support\Facades\Auth::user();
        if ($user?->branch_id) {
            return (string) $user->branch_id;
        }

        $branchId = data_get($livewire->tableFilters, 'branch.value')
            ?? (method_exists($livewire, 'getTableFilterState') ? data_get($livewire->getTableFilterState('branch'), 'value') : null)
            ?? data_get($livewire->tableDeferredFilters, 'branch.value')
            ?? request('tableFilters.branch.value')
            ?? request('branch_id');

        return (!empty($branchId) && $branchId !== 'all') ? (string) $branchId : null;
    }

    public static function configure(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(function (\Illuminate\Database\Eloquent\Builder $query, \Filament\Tables\Contracts\HasTable $livewire) {
                $branchId = static::resolveActiveBranchId($livewire);

                if ($branchId) {
                    $query->with([
                        'stocks' => function ($q) use ($branchId) {
                            $q->where('branch_id', $branchId);
                        },
                        'stocks.racks',
                    ]);
                    $query->withSum(['stocks as stocks_sum_quantity_on_hand' => function ($q) use ($branchId) {
                        $q->where('branch_id', $branchId);
                    }], 'quantity_on_hand');
                    $query->withSum(['stocks as stocks_sum_quantity_damaged' => function ($q) use ($branchId) {
                        $q->where('branch_id', $branchId);
                    }], 'quantity_damaged');
                    $query->withSum(['stocks as stocks_sum_salable_quantity' => function ($q) use ($branchId) {
                        $q->where('branch_id', $branchId);
                    }], \Illuminate\Support\Facades\DB::raw('CASE WHEN COALESCE(quantity_on_hand, 0) - COALESCE(quantity_damaged, 0) > 0 THEN COALESCE(quantity_on_hand, 0) - COALESCE(quantity_damaged, 0) ELSE 0 END'));
                    $query->withMax(['stocks as branch_cost_price_tax' => function ($q) use ($branchId) {
                        $q->where('branch_id', $branchId);
                    }], 'cost_price_tax');
                    $query->withMax(['stocks as branch_selling_price' => function ($q) use ($branchId) {
                        $q->where('branch_id', $branchId);
                    }], 'selling_price');
                } else {
                    $query->withSum('stocks as stocks_sum_quantity_on_hand', 'quantity_on_hand');
                    $query->withSum('stocks as stocks_sum_quantity_damaged', 'quantity_damaged');
                    $query->withSum('stocks as stocks_sum_salable_quantity', \Illuminate\Support\Facades\DB::raw('CASE WHEN COALESCE(quantity_on_hand, 0) - COALESCE(quantity_damaged, 0) > 0 THEN COALESCE(quantity_on_hand, 0) - COALESCE(quantity_damaged, 0) ELSE 0 END'));
                }
                
                // Smart Search: Prioritize Exact Match for Barcode / SKU, Fallback to Meilisearch & SQL
                $search = trim((string) $livewire->getTableSearch());
                if (filled($search)) {
                    // 1. Cek Exact Match terlebih dahulu (Barcode, SKU, atau Additional Barcodes)
                    $exactMatches = \App\Models\Product::query()
                        ->where('barcode', $search)
                        ->orWhere('sku', $search)
                        ->orWhereJsonContains('metadata->additional_barcodes', $search)
                        ->pluck('id');

                    if ($exactMatches->isNotEmpty()) {
                        // Jika barcode/SKU cocok 100%, hanya tampilkan produk yang cocok eksak
                        $query->whereIn('products.id', $exactMatches);
                    } else {
                        // 2. Jika bukan exact match, pecah kata kunci per spasi (AND antar kata)
                        // Mendukung pencarian multi-kata acak sekaligus pencarian substring barcode/SKU/rak
                        $tokens = array_slice(
                            array_values(array_unique(preg_split('/\s+/', $search, -1, PREG_SPLIT_NO_EMPTY) ?: [])),
                            0,
                            6
                        );

                        foreach ($tokens as $term) {
                            $escapedTerm = str_replace(['%', '_'], ['\\%', '\\_'], $term);
                            $isCodeLike = (bool) preg_match('/^[a-zA-Z0-9\-_.]+$/', $term);

                            $query->where(function ($q) use ($escapedTerm, $isCodeLike, $branchId) {
                                $q->where('products.barcode', 'like', "%{$escapedTerm}%")
                                  ->orWhere('products.sku', 'like', "%{$escapedTerm}%")
                                  ->orWhere('products.name', 'like', "%{$escapedTerm}%");

                                if ($isCodeLike) {
                                    $q->orWhereRaw("CAST(JSON_EXTRACT(products.metadata, '$.additional_barcodes') AS CHAR) LIKE ?", ["%{$escapedTerm}%"]);
                                }

                                if ($branchId) {
                                    $q->orWhereExists(function ($sub) use ($escapedTerm, $branchId) {
                                        $sub->select(\Illuminate\Support\Facades\DB::raw(1))
                                            ->from('stocks')
                                            ->join('stock_stock_opname_rack', 'stock_stock_opname_rack.stock_id', '=', 'stocks.id')
                                            ->join('stock_opname_racks', 'stock_opname_racks.id', '=', 'stock_stock_opname_rack.rack_id')
                                            ->whereColumn('stocks.product_id', 'products.id')
                                            ->where('stocks.branch_id', $branchId)
                                            ->where(function ($rq) use ($escapedTerm) {
                                                $rq->where('stock_opname_racks.rack_code', 'like', "%{$escapedTerm}%")
                                                   ->orWhere('stock_opname_racks.rack_name', 'like', "%{$escapedTerm}%");
                                            });
                                    });
                                }
                            });
                        }

                        $escapedSearch = str_replace(['%', '_'], ['\\%', '\\_'], $search);
                        $query->orderByRaw("
                            CASE 
                                WHEN products.barcode LIKE ? OR products.sku LIKE ? THEN 1
                                WHEN products.barcode LIKE ? OR products.sku LIKE ? THEN 2
                                WHEN products.name LIKE ? THEN 3
                                WHEN products.name LIKE ? THEN 4
                                ELSE 5
                            END
                        ", ["{$escapedSearch}%", "{$escapedSearch}%", "%{$escapedSearch}%", "%{$escapedSearch}%", "{$escapedSearch}%", "%{$escapedSearch}%"]);
                    }
                }

                return $query;
            })
            ->columns([
                ImageColumn::make('image_path')
                    ->label('Foto')
                    ->disk('public')
                    ->square()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('barcode')
                    ->label('Barcode')
                    ->searchable(query: fn (\Illuminate\Database\Eloquent\Builder $query) => $query)
                    ->sortable()
                    ->toggleable(),
                TextColumn::make('sku')
                    ->label('SKU')
                    ->searchable(query: fn (\Illuminate\Database\Eloquent\Builder $query) => $query)
                    ->sortable(),
                TextColumn::make('name')
                    ->label('Nama Produk')
                    ->searchable(query: fn (\Illuminate\Database\Eloquent\Builder $query) => $query)
                    ->sortable(),
                TextColumn::make('cost_price_tax')
                    ->label('Harga Beli (+PPN)')
                    ->getStateUsing(function (\App\Models\Product $record, \Filament\Tables\Contracts\HasTable $livewire) {
                        $branchId = static::resolveActiveBranchId($livewire);
                        if ($branchId) {
                            $branchStock = $record->relationLoaded('stocks')
                                ? $record->stocks->firstWhere('branch_id', $branchId)
                                : $record->stocks()->where('branch_id', $branchId)->first();
                            if ($branchStock && $branchStock->cost_price_tax !== null) {
                                return (float) $branchStock->cost_price_tax;
                            }
                        }
                        return (float) ($record->cost_price_tax ?? 0);
                    })
                    ->money('IDR')
                    ->sortable(query: function (\Illuminate\Database\Eloquent\Builder $query, string $direction, \Filament\Tables\Contracts\HasTable $livewire) {
                        $branchId = static::resolveActiveBranchId($livewire);
                        if ($branchId) {
                            return $query->orderByRaw('COALESCE(branch_cost_price_tax, products.cost_price_tax, 0) ' . ($direction === 'desc' ? 'DESC' : 'ASC'));
                        }
                        return $query->orderBy('products.cost_price_tax', $direction);
                    })
                    ->toggleable(),
                TextColumn::make('selling_price')
                    ->label('Harga Jual')
                    ->getStateUsing(function (\App\Models\Product $record, \Filament\Tables\Contracts\HasTable $livewire) {
                        $branchId = static::resolveActiveBranchId($livewire);
                        if ($branchId) {
                            $branchStock = $record->relationLoaded('stocks')
                                ? $record->stocks->firstWhere('branch_id', $branchId)
                                : $record->stocks()->where('branch_id', $branchId)->first();
                            if ($branchStock && $branchStock->selling_price !== null) {
                                return (float) $branchStock->selling_price;
                            }
                        }
                        return (float) ($record->selling_price ?? 0);
                    })
                    ->money('IDR')
                    ->sortable(query: function (\Illuminate\Database\Eloquent\Builder $query, string $direction, \Filament\Tables\Contracts\HasTable $livewire) {
                        $branchId = static::resolveActiveBranchId($livewire);
                        if ($branchId) {
                            return $query->orderByRaw('COALESCE(branch_selling_price, products.selling_price, 0) ' . ($direction === 'desc' ? 'DESC' : 'ASC'));
                        }
                        return $query->orderBy('products.selling_price', $direction);
                    }),
                TextColumn::make('stocks_sum_salable_quantity')
                    ->label('Stok')
                    ->html()
                    ->formatStateUsing(function ($state, \App\Models\Product $record) {
                        if ($record->product_type === 'digital') {
                            return '<span style="display: inline-block; padding: 2px 8px; border-radius: 9999px; font-size: 11px; font-weight: 600; background-color: #e0f2fe; color: #0369a1; border: 1px solid #bae6fd;">Digital</span>';
                        }
                        $salable = (float) ($state ?? 0);
                        $bs = (float) ($record->stocks_sum_quantity_damaged ?? 0);
                        $salableFormatted = rtrim(rtrim(number_format($salable, 2, '.', ''), '0'), '.');
                        if ($salableFormatted === '') {
                            $salableFormatted = '0';
                        }
                        $html = '<div style="line-height: 1.3;">'
                            . '<div style="font-weight: 600;">' . e($salableFormatted) . '</div>';
                        if ($bs > 0) {
                            $bsFormatted = rtrim(rtrim(number_format($bs, 2, '.', ''), '0'), '.');
                            $html .= '<div style="margin-top: 3px;">'
                                . '<span style="display: inline-block; padding: 1px 7px; border-radius: 9999px; font-size: 11px; font-weight: 600; background-color: #fee2e2; color: #b91c1c; border: 1px solid #fecaca;">BS: ' . e($bsFormatted) . '</span>'
                                . '</div>';
                        }
                        $html .= '</div>';
                        return $html;
                    })
                    ->sortable()
                    ->summarize(\Filament\Tables\Columns\Summarizers\Sum::make()->label('Total Layak')),
                TextColumn::make('stocks_sum_quantity_damaged')
                    ->label('Stok BS')
                    ->formatStateUsing(fn ($state, \App\Models\Product $record) => $record->product_type === 'digital' ? '-' : (float) ($state ?? 0))
                    ->color(fn ($state) => (float) $state > 0 ? 'danger' : 'gray')
                    ->sortable()
                    ->summarize(\Filament\Tables\Columns\Summarizers\Sum::make()->label('Total BS'))
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('stocks.racks.rack_code')
                    ->label('No Rak')
                    ->badge()
                    ->separator(',')
                    ->getStateUsing(function ($record, \Filament\Tables\Contracts\HasTable $livewire) {
                        $branchId = static::resolveActiveBranchId($livewire);
                        if (! $branchId) {
                            return [];
                        }

                        $stocks = $record->relationLoaded('stocks')
                            ? $record->stocks->where('branch_id', $branchId)
                            : $record->stocks()->where('branch_id', $branchId)->with('racks')->get();

                        return $stocks
                            ->flatMap(fn ($stock) => $stock->racks->pluck('rack_code'))
                            ->filter()
                            ->unique()
                            ->values()
                            ->all();
                    })
                    ->searchable(query: fn (\Illuminate\Database\Eloquent\Builder $query) => $query)
                    ->visible(fn (\Filament\Tables\Contracts\HasTable $livewire) => static::resolveActiveBranchId($livewire) !== null)
                    ->toggleable(),
                TextColumn::make('supplier.name')
                    ->label('Supplier')
                    ->sortable()
                    ->toggleable(),
                TextColumn::make('supplierDivision.name')
                    ->label('Sub Divisi')
                    ->placeholder('-')
                    ->sortable()
                    ->toggleable(),
                TextColumn::make('category.name')
                    ->label('Kategori')
                    ->placeholder('-')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('sub_category')
                    ->label('Sub Kategori')
                    ->placeholder('-')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                IconColumn::make('is_active')
                    ->label('Status')
                    ->boolean(),
                TextColumn::make('listing_status')
                    ->label('Listing')
                    ->badge()
                    ->formatStateUsing(fn (string $state): string => match ($state) {
                        'TRIAL' => 'Pantauan Listing',
                        'PASSED' => 'Lolos Listing',
                        'DELISTED' => 'Delisted',
                        default => 'Reguler',
                    })
                    ->color(fn (string $state): string => match ($state) {
                        'TRIAL' => 'warning',
                        'PASSED' => 'success',
                        'DELISTED' => 'danger',
                        default => 'gray',
                    })
                    ->toggleable(isToggledHiddenByDefault: true),
                \Filament\Tables\Columns\ToggleColumn::make('is_ecommerce_active')
                    ->label('Tampil E-Commerce')
                    ->disabled(fn () => auth()->user()?->branch_id !== null),
            ])
            ->recordUrl(function ($record, \Filament\Tables\Contracts\HasTable $livewire) {
                $branchId = static::resolveActiveBranchId($livewire);
                return \App\Filament\Resources\Products\ProductResource::getUrl('edit', array_filter([
                    'record' => $record,
                    'branch_id' => $branchId,
                ]));
            })
            ->filters([
                \Filament\Tables\Filters\Filter::make('category')
                    ->form([
                        \Filament\Forms\Components\Select::make('category_id')
                            ->label('Kategori')
                            ->placeholder('Semua Kategori')
                            ->options(fn () => \App\Models\Category::where('is_active', true)->orderBy('name')->pluck('name', 'id'))
                            ->searchable()
                            ->preload()
                            ->live()
                            ->afterStateUpdated(fn (callable $set) => $set('sub_category', null)),
                        \Filament\Forms\Components\Select::make('sub_category')
                            ->label('Sub Kategori')
                            ->placeholder(fn ($get) => empty($get('category_id')) ? 'Semua Sub Kategori' : 'Pilih Sub Kategori')
                            ->options(function ($get) {
                                $categoryId = $get('category_id');
                                $query = \App\Models\Product::whereNotNull('sub_category')
                                    ->where('sub_category', '!=', '');

                                if (filled($categoryId)) {
                                    $query->where('category_id', $categoryId);
                                }

                                return $query->distinct()
                                    ->orderBy('sub_category')
                                    ->pluck('sub_category', 'sub_category');
                            })
                            ->searchable()
                            ->preload(),
                    ])
                    ->query(function (\Illuminate\Database\Eloquent\Builder $query, array $data): \Illuminate\Database\Eloquent\Builder {
                        return $query
                            ->when(
                                $data['category_id'] ?? null,
                                fn (\Illuminate\Database\Eloquent\Builder $query, $categoryId): \Illuminate\Database\Eloquent\Builder => $query->where('category_id', $categoryId)
                            )
                            ->when(
                                $data['sub_category'] ?? null,
                                fn (\Illuminate\Database\Eloquent\Builder $query, $subCategory): \Illuminate\Database\Eloquent\Builder => $query->where('sub_category', $subCategory)
                            );
                    })
                    ->indicateUsing(function (array $data): array {
                        $indicators = [];
                        if (!empty($data['category_id'])) {
                            $category = \App\Models\Category::find($data['category_id']);
                            if ($category) {
                                $indicators[] = \Filament\Tables\Filters\Indicator::make('Kategori: ' . $category->name)
                                    ->removeField('category_id');
                            }
                        }

                        if (!empty($data['sub_category'])) {
                            $indicators[] = \Filament\Tables\Filters\Indicator::make('Sub Kategori: ' . $data['sub_category'])
                                ->removeField('sub_category');
                        }
                        return $indicators;
                    }),
                \Filament\Tables\Filters\Filter::make('supplier')
                    ->form([
                        \Filament\Forms\Components\Select::make('supplier_id')
                            ->label('Supplier')
                            ->placeholder('Semua Supplier')
                            ->options(fn () => \App\Models\Supplier::where('is_active', true)->orderBy('name')->pluck('name', 'id'))
                            ->searchable()
                            ->preload()
                            ->live()
                            ->afterStateUpdated(fn (callable $set) => $set('supplier_division_id', null)),
                        \Filament\Forms\Components\Select::make('supplier_division_id')
                            ->label('Sub Divisi Supplier')
                            ->placeholder('Semua Sub Divisi')
                            ->options(function ($get) {
                                $supplierId = $get('supplier_id');
                                if (filled($supplierId)) {
                                    return \App\Models\SupplierDivision::where('supplier_id', $supplierId)
                                        ->orderBy('name')
                                        ->pluck('name', 'id');
                                }
                                return \App\Models\SupplierDivision::orderBy('name')->pluck('name', 'id');
                            })
                            ->searchable()
                            ->preload(),
                    ])
                    ->query(function (\Illuminate\Database\Eloquent\Builder $query, array $data): \Illuminate\Database\Eloquent\Builder {
                        return $query
                            ->when(
                                $data['supplier_id'] ?? null,
                                fn (\Illuminate\Database\Eloquent\Builder $query, $supplierId): \Illuminate\Database\Eloquent\Builder => $query->where('supplier_id', $supplierId)
                            )
                            ->when(
                                $data['supplier_division_id'] ?? null,
                                fn (\Illuminate\Database\Eloquent\Builder $query, $divisionId): \Illuminate\Database\Eloquent\Builder => $query->where('supplier_division_id', $divisionId)
                            );
                    })
                    ->indicateUsing(function (array $data): array {
                        $indicators = [];
                        if (!empty($data['supplier_id'])) {
                            $supplier = \App\Models\Supplier::find($data['supplier_id']);
                            if ($supplier) {
                                $indicators[] = \Filament\Tables\Filters\Indicator::make('Supplier: ' . $supplier->name)
                                    ->removeField('supplier_id');
                            }
                        }

                        if (!empty($data['supplier_division_id'])) {
                            $division = \App\Models\SupplierDivision::find($data['supplier_division_id']);
                            if ($division) {
                                $indicators[] = \Filament\Tables\Filters\Indicator::make('Sub Divisi: ' . $division->name)
                                    ->removeField('supplier_division_id');
                            }
                        }
                        return $indicators;
                    }),
                \Filament\Tables\Filters\SelectFilter::make('branch')
                    ->label('Cabang')
                    ->relationship('stocks.branch', 'name')
                    ->hidden(fn () => auth()->user()?->branch_id !== null),
                \Filament\Tables\Filters\TernaryFilter::make('has_bad_stock')
                    ->label('Stok BS')
                    ->placeholder('Semua Produk')
                    ->trueLabel('Memiliki Stok BS (> 0)')
                    ->falseLabel('Tanpa Stok BS')
                    ->queries(
                        true: fn (\Illuminate\Database\Eloquent\Builder $query, \Filament\Tables\Contracts\HasTable $livewire) => $query->whereHas('stocks', function ($sq) use ($livewire) {
                            $branchId = static::resolveActiveBranchId($livewire);
                            if ($branchId) {
                                $sq->where('branch_id', $branchId);
                            }
                            $sq->where('quantity_damaged', '>', 0);
                        }),
                        false: fn (\Illuminate\Database\Eloquent\Builder $query, \Filament\Tables\Contracts\HasTable $livewire) => $query->whereDoesntHave('stocks', function ($sq) use ($livewire) {
                            $branchId = static::resolveActiveBranchId($livewire);
                            if ($branchId) {
                                $sq->where('branch_id', $branchId);
                            }
                            $sq->where('quantity_damaged', '>', 0);
                        }),
                    ),
                \Filament\Tables\Filters\TernaryFilter::make('is_active')
                    ->label('Status Produk')
                    ->placeholder('Semua Produk')
                    ->trueLabel('Produk Aktif')
                    ->falseLabel('Produk Non Aktif')
                    ->default(true),
                \Filament\Tables\Filters\SelectFilter::make('listing_status')
                    ->label('Status Listing')
                    ->options([
                        'REGULAR' => 'Reguler',
                        'TRIAL' => 'Masa Uji Coba (Trial)',
                        'PASSED' => 'Lolos Listing',
                        'DELISTED' => 'Dihentikan (Delisted)',
                    ]),
            ])
            ->headerActions([
                \Filament\Actions\ActionGroup::make([
                    \Filament\Actions\ExportAction::make('export_products')
                        ->label('Export Xlsx (Raw Data)')
                        ->exporter(\App\Filament\Exports\ProductExporter::class)
                        ->icon('heroicon-o-document-arrow-down')
                        ->color('success')
                        ->modalHeading('Pilih Kolom Export')
                        ->modalSubmitActionLabel('Proses Export'),
                    \Filament\Actions\Action::make('export_xls')
                        ->label('Export Xlsx (Format Cetak)')
                        ->icon('heroicon-o-document-text')
                        ->url(fn (\Filament\Tables\Contracts\HasTable $livewire) => route('print.report', [
                            'type' => 'produk',
                            'export' => 'xls',
                            'tableFilters' => $livewire->tableFilters,
                            'tableSearchQuery' => method_exists($livewire, 'getTableSearch') ? $livewire->getTableSearch() : null
                        ]), true)
                ])
                ->label('Export')
                ->icon('heroicon-o-arrow-down-tray')
                ->color('success')
                ->button(),
            ])
            ->recordActions([
                Action::make('kartu_stok')
                    ->label('Kartu Stok')
                    ->icon('heroicon-o-document-magnifying-glass')
                    ->color('info')
                    ->modalHeading(fn ($record) => "Kartu Stok: {$record->name}")
                    ->modalWidth('4xl')
                    ->modalFooterActions([])
                    ->modalContent(fn ($record, \Filament\Tables\Contracts\HasTable $livewire) => view(
                        'filament.components.stock-card-livewire', 
                        [
                            'record' => $record,
                            'branchId' => static::resolveActiveBranchId($livewire)
                        ]
                    )),
                EditAction::make()
                    ->url(function ($record, \Filament\Tables\Contracts\HasTable $livewire) {
                        $branchId = static::resolveActiveBranchId($livewire);
                        return \App\Filament\Resources\Products\ProductResource::getUrl('edit', array_filter([
                            'record' => $record,
                            'branch_id' => $branchId,
                        ]));
                    }),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    BulkAction::make('assign_to_branch')
                        ->label('Tetapkan ke Cabang')
                        ->icon('heroicon-o-building-storefront')
                        ->form([
                            \Filament\Forms\Components\Select::make('branch_id')
                                ->label('Pilih Cabang')
                                ->options(fn () => \App\Models\Branch::all()->pluck('name', 'id'))
                                ->searchable()
                                ->default(fn() => auth()->user()?->branch_id)
                                ->disabled(fn() => auth()->user()?->branch_id !== null)
                                ->dehydrated()
                                ->required(),
                            \Filament\Forms\Components\TextInput::make('quantity')
                                ->label('Stok Awal')
                                ->numeric()
                                ->default(0)
                                ->required(),
                        ])
                        ->action(function ($records, array $data): void {
                            @set_time_limit(0);
                            $productIds = $records->pluck('id')->filter()->unique()->toArray();
                            if (empty($productIds)) {
                                return;
                            }

                            $branchId = $data['branch_id'];
                            $quantity = $data['quantity'] ?? 0;
                            $now = now();

                            $payload = [];
                            foreach ($productIds as $productId) {
                                $payload[] = [
                                    'id' => (string) \Illuminate\Support\Str::uuid(),
                                    'branch_id' => $branchId,
                                    'product_id' => $productId,
                                    'quantity_on_hand' => $quantity,
                                    'quantity_reserved' => 0,
                                    'min_qty' => 3,
                                    'max_qty' => 15,
                                    'is_active' => 1,
                                    'lead_time' => 3,
                                    'safety_stock' => 0,
                                    'desired_inventory_days' => 14,
                                    'version' => 1,
                                    'created_at' => $now,
                                    'updated_at' => $now,
                                ];
                            }

                            foreach (array_chunk($payload, 500) as $chunk) {
                                \App\Models\Stock::upsert(
                                    $chunk,
                                    ['branch_id', 'product_id'],
                                    ['quantity_on_hand', 'updated_at']
                                );
                            }

                            // Invalidate cache once after mass assignment
                            \Illuminate\Support\Facades\Cache::forget('ecommerce_products_all');
                            \Illuminate\Support\Facades\Cache::forget('ecommerce_products_' . $branchId);
                            \Illuminate\Support\Facades\Cache::forget('pos_products_json_gz_branch_' . $branchId);

                            \Filament\Notifications\Notification::make()
                                ->title('Berhasil Menetapkan ke Cabang')
                                ->body(count($productIds) . ' produk berhasil ditetapkan ke cabang.')
                                ->success()
                                ->send();
                        })
                        ->deselectRecordsAfterCompletion(),
                    BulkAction::make('cetak_label_barcode')
                        ->label('Cetak Label Barcode')
                        ->icon('heroicon-o-qr-code')
                        ->color('success')
                        ->form([
                            \Filament\Forms\Components\TextInput::make('copies')
                                ->label('Jumlah Label per Produk')
                                ->numeric()
                                ->default(1)
                                ->minValue(1)
                                ->required(),
                        ])
                        ->action(function (\Illuminate\Support\Collection $records, array $data) {
                            $productIds = $records->pluck('id')->toArray();
                            return redirect()->route('print.barcode.label', [
                                'product_ids' => $productIds,
                                'copies' => $data['copies'],
                            ]);
                        })
                        ->deselectRecordsAfterCompletion(),
                    BulkAction::make('cetak_pricecard_rak')
                        ->label('Cetak Pricecard Rak')
                        ->icon('heroicon-o-tag')
                        ->color('warning')
                        ->form([
                            \Filament\Forms\Components\TextInput::make('copies')
                                ->label('Jumlah Pricecard per Produk')
                                ->numeric()
                                ->default(1)
                                ->minValue(1)
                                ->required(),
                        ])
                        ->action(function (\Illuminate\Support\Collection $records, array $data, \Filament\Tables\Contracts\HasTable $livewire) {
                            $productIds = $records->pluck('id')->toArray();
                            return redirect()->route('print.barcode.pricecard', array_filter([
                                'product_ids' => $productIds,
                                'copies' => $data['copies'],
                                'branch_id' => static::resolveActiveBranchId($livewire),
                            ]));
                        })
                        ->deselectRecordsAfterCompletion(),
                    DeleteBulkAction::make()
                        ->visible(fn () => auth()->user()?->branch_id === null),
                ]),
            ]);
    }
}
