<x-filament-panels::page>
    <style>
        .mp-card {
            background-color: #ffffff;
            border: 1px solid #e5e7eb;
            border-radius: 12px;
            padding: 1.25rem;
        }
        .dark .mp-card {
            background-color: #1f2937;
            border-color: #374151;
        }
        .mp-input {
            width: 100%;
            padding: 0.55rem 0.75rem;
            border-radius: 8px;
            border: 1px solid #d1d5db;
            font-size: 0.875rem;
            background-color: #ffffff;
            color: #111827;
        }
        .dark .mp-input {
            background-color: #111827;
            border-color: #4b5563;
            color: #f9fafb;
        }
        .mp-dropdown {
            margin-top: 0.35rem;
            border: 1px solid #d1d5db;
            border-radius: 8px;
            background-color: #ffffff;
            max-height: 280px;
            overflow-y: auto;
            box-shadow: 0 10px 15px -3px rgba(0, 0, 0, 0.1);
        }
        .dark .mp-dropdown {
            background-color: #111827;
            border-color: #4b5563;
        }
        .mp-dropdown-item {
            width: 100%;
            text-align: left;
            padding: 0.6rem 0.75rem;
            border-bottom: 1px solid #f3f4f6;
            cursor: pointer;
            display: block;
            background: transparent;
        }
        .dark .mp-dropdown-item {
            border-bottom-color: #1f2937;
        }
        .mp-dropdown-item:hover {
            background-color: #f3f4f6;
        }
        .dark .mp-dropdown-item:hover {
            background-color: #1f2937;
        }
        .mp-badge {
            display: inline-block;
            font-size: 0.7rem;
            font-weight: 700;
            padding: 2px 7px;
            border-radius: 5px;
        }
        .mp-modal-card {
            background-color: #ffffff;
            color: #111827;
            border: 1px solid #e5e7eb;
        }
        .dark .mp-modal-card {
            background-color: #1f2937;
            color: #f9fafb;
            border-color: #374151;
        }
        .mp-modal-footer {
            background-color: #f9fafb;
            border-top: 1px solid #e5e7eb;
        }
        .dark .mp-modal-footer {
            background-color: #111827;
            border-top-color: #374151;
        }
    </style>

    @if($lastMergeResult)
        <div style="margin-bottom: 1rem; padding: 1rem 1.25rem; border-radius: 10px; background-color: #ecfdf5; border: 1px solid #a7f3d0; color: #065f46;">
            <div style="font-weight: 700; font-size: 0.95rem;">
                Penggabungan Berhasil: {{ $lastMergeResult['source_sku'] }} → {{ $lastMergeResult['target_sku'] }}
            </div>
            <div style="font-size: 0.85rem; margin-top: 0.25rem;">
                • Produk asal: <strong>{{ $lastMergeResult['source_name'] }}</strong>
                ({{ $lastMergeResult['source_discontinued'] ? 'Non-Aktif / Discontinue' : 'Tetap Aktif' }}{{ $lastMergeResult['source_new_barcode'] ? ', barcode baru: ' . $lastMergeResult['source_new_barcode'] : '' }})<br>
                • Produk global tujuan: <strong>{{ $lastMergeResult['target_name'] }}</strong><br>
                • Stok dipindahkan: <strong>{{ $lastMergeResult['branches_moved'] }} cabang</strong> (Total Qty: <strong>{{ number_format($lastMergeResult['total_qty_moved'], 0) }}</strong>)
                @if(!empty($lastMergeResult['barcodes_added']))
                    <br>• Multi-barcode ditambahkan ke tujuan: <strong>{{ implode(', ', $lastMergeResult['barcodes_added']) }}</strong>
                @endif
            </div>
        </div>
    @endif

    <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(340px, 1fr)); gap: 1rem;">
        <!-- Kiri: Produk Duplikat (Sumber) -->
        <div class="mp-card">
            <div style="display: flex; align-items: center; justify-content: space-between; margin-bottom: 0.75rem;">
                <div>
                    <div style="font-size: 0.7rem; font-weight: 800; text-transform: uppercase; letter-spacing: 0.05em; color: #dc2626;">1. Produk Duplikat (Sumber)</div>
                    <div style="font-size: 0.825rem; color: #6b7280;">Stok &amp; barcode akan dipindahkan lalu di-discontinue</div>
                </div>
                @if($this->sourceProduct)
                    <button type="button" wire:click="clearSource" style="font-size: 0.75rem; font-weight: 600; color: #dc2626; cursor: pointer;">Ganti</button>
                @endif
            </div>

            @if(!$this->sourceProduct)
                <input
                    type="text"
                    wire:model.live.debounce.300ms="sourceSearch"
                    placeholder="Cari nama, SKU, atau barcode produk duplikat (min. 2 huruf)..."
                    class="mp-input"
                />
                @if($this->sourceSearchResults->isNotEmpty())
                    <div class="mp-dropdown">
                        @foreach($this->sourceSearchResults as $prod)
                            <button type="button" wire:click="selectSourceProduct('{{ $prod->id }}')" class="mp-dropdown-item">
                                <div style="display: flex; justify-content: space-between; align-items: center; gap: 0.5rem;">
                                    <span style="font-weight: 700; font-size: 0.85rem;">{{ $prod->name }}</span>
                                    <span class="mp-badge" style="{{ $prod->is_active ? 'background:#dcfce7;color:#166534;' : 'background:#fee2e2;color:#991b1b;' }}">
                                        {{ $prod->is_active ? 'Aktif' : 'Non-Aktif' }}
                                    </span>
                                </div>
                                <div style="font-size: 0.75rem; color: #6b7280; margin-top: 2px;">
                                    SKU: <strong>{{ $prod->sku }}</strong> | BC: <strong>{{ $prod->barcode ?: '-' }}</strong> | Jual: Rp {{ number_format((float)$prod->selling_price, 0, ',', '.') }}
                                </div>
                                @if($prod->stocks->isNotEmpty())
                                    <div style="font-size: 0.72rem; color: #2563eb; margin-top: 2px;">
                                        Stok: {{ $prod->stocks->map(fn($s) => ($s->branch?->name ?? '-') . ': ' . number_format((float)$s->quantity_on_hand, 0))->implode(', ') }}
                                    </div>
                                @endif
                            </button>
                        @endforeach
                    </div>
                @elseif(mb_strlen(trim($sourceSearch)) >= 2)
                    <div style="margin-top: 0.5rem; font-size: 0.8rem; color: #6b7280;">Produk tidak ditemukan.</div>
                @endif
            @else
                @php($src = $this->sourceProduct)
                <div style="padding: 0.85rem; border-radius: 8px; border: 1px solid #fecaca; background-color: #fef2f2;" class="dark:bg-red-950/20 dark:border-red-900">
                    <div style="font-weight: 700; font-size: 0.95rem; color: #111827;" class="dark:text-gray-100">{{ $src->name }}</div>
                    <div style="font-size: 0.8rem; color: #4b5563; margin-top: 0.25rem;" class="dark:text-gray-300">
                        SKU: <strong>{{ $src->sku }}</strong> · Barcode: <strong>{{ $src->barcode ?: '-' }}</strong><br>
                        Harga Jual: Rp {{ number_format((float)$src->selling_price, 0, ',', '.') }} · Status: <strong>{{ $src->is_active ? 'Aktif' : 'Non-Aktif' }}</strong>
                    </div>

                    @if($src->stocks->isNotEmpty())
                        <div style="margin-top: 0.75rem; padding-top: 0.65rem; border-top: 1px dashed #fca5a5;">
                            <div style="font-size: 0.75rem; font-weight: 700; margin-bottom: 0.35rem; color: #991b1b;">Pilih Cabang yang Stoknya Dipindahkan:</div>
                            @foreach($src->stocks as $st)
                                <label style="display: flex; align-items: center; gap: 0.5rem; font-size: 0.825rem; margin-bottom: 0.25rem; cursor: pointer;">
                                    <input type="checkbox" wire:model.live="selectedBranchIds" value="{{ $st->branch_id }}" />
                                    <span>{{ $st->branch?->name ?? $st->branch_id }}</span>
                                    <span class="mp-badge" style="background:#dbeafe; color:#1e40af;">Qty: {{ number_format((float)$st->quantity_on_hand, 0) }}</span>
                                </label>
                            @endforeach
                        </div>
                    @else
                        <div style="margin-top: 0.5rem; font-size: 0.78rem; color: #b45309;">Produk ini belum memiliki stok di cabang mana pun.</div>
                    @endif
                </div>
            @endif
        </div>

        <!-- Kanan: Produk Global Tujuan -->
        <div class="mp-card">
            <div style="display: flex; align-items: center; justify-content: space-between; margin-bottom: 0.75rem;">
                <div>
                    <div style="font-size: 0.7rem; font-weight: 800; text-transform: uppercase; letter-spacing: 0.05em; color: #059669;">2. Produk Global Tujuan</div>
                    <div style="font-size: 0.825rem; color: #6b7280;">Mencari ke seluruh Master Produk Global (termasuk yang belum ada di cabang)</div>
                </div>
                @if($this->targetProduct)
                    <button type="button" wire:click="clearTarget" style="font-size: 0.75rem; font-weight: 600; color: #dc2626; cursor: pointer;">Ganti</button>
                @endif
            </div>

            @if(!$this->targetProduct)
                <input
                    type="text"
                    wire:model.live.debounce.300ms="targetSearch"
                    placeholder="Cari nama, SKU, atau barcode Produk Global tujuan (min. 2 huruf)..."
                    class="mp-input"
                />
                @if($this->targetSearchResults->isNotEmpty())
                    <div class="mp-dropdown">
                        @foreach($this->targetSearchResults as $prod)
                            <button type="button" wire:click="selectTargetProduct('{{ $prod->id }}')" class="mp-dropdown-item">
                                <div style="display: flex; justify-content: space-between; align-items: center; gap: 0.5rem;">
                                    <span style="font-weight: 700; font-size: 0.85rem;">{{ $prod->name }}</span>
                                    <span class="mp-badge" style="background:#dcfce7;color:#166534;">Global Aktif</span>
                                </div>
                                <div style="font-size: 0.75rem; color: #6b7280; margin-top: 2px;">
                                    SKU: <strong>{{ $prod->sku }}</strong> | BC: <strong>{{ $prod->barcode ?: '-' }}</strong> | Jual: Rp {{ number_format((float)$prod->selling_price, 0, ',', '.') }}
                                </div>
                                <div style="font-size: 0.72rem; color: #059669; margin-top: 2px;">
                                    @if($prod->stocks->isNotEmpty())
                                        Terdaftar di: {{ $prod->stocks->map(fn($s) => ($s->branch?->name ?? '-') . ' (' . number_format((float)$s->quantity_on_hand, 0) . ')')->implode(', ') }}
                                    @else
                                        Belum ditetapkan di cabang mana pun (akan otomatis ditetapkan saat digabung)
                                    @endif
                                </div>
                            </button>
                        @endforeach
                    </div>
                @elseif(mb_strlen(trim($targetSearch)) >= 2)
                    <div style="margin-top: 0.5rem; font-size: 0.8rem; color: #6b7280;">Produk Global tidak ditemukan.</div>
                @endif
            @else
                @php($dst = $this->targetProduct)
                <div style="padding: 0.85rem; border-radius: 8px; border: 1px solid #a7f3d0; background-color: #ecfdf5;" class="dark:bg-emerald-950/20 dark:border-emerald-900">
                    <div style="font-weight: 700; font-size: 0.95rem; color: #111827;" class="dark:text-gray-100">{{ $dst->name }}</div>
                    <div style="font-size: 0.8rem; color: #4b5563; margin-top: 0.25rem;" class="dark:text-gray-300">
                        SKU: <strong>{{ $dst->sku }}</strong> · Barcode: <strong>{{ $dst->barcode ?: '-' }}</strong><br>
                        Harga Jual Global: <strong>Rp {{ number_format((float)$dst->selling_price, 0, ',', '.') }}</strong> · Supplier: {{ $dst->supplier?->name ?? '-' }}
                    </div>
                    <div style="margin-top: 0.65rem; padding-top: 0.55rem; border-top: 1px dashed #6ee7b7; font-size: 0.78rem;">
                        @if($dst->stocks->isNotEmpty())
                            <strong>Stok Cabang Saat Ini:</strong>
                            {{ $dst->stocks->map(fn($s) => ($s->branch?->name ?? '-') . ': ' . number_format((float)$s->quantity_on_hand, 0))->implode(', ') }}
                        @else
                            <span style="color: #047857;">Belum ada di stok cabang mana pun — cabang terpilih akan otomatis ditetapkan saat digabung.</span>
                        @endif
                    </div>
                </div>
            @endif
        </div>
    </div>

    <!-- Opsi & Eksekusi -->
    @if($this->sourceProduct && $this->targetProduct)
        <div class="mp-card" style="margin-top: 1rem;" x-data="{ confirmOpen: false, submitting: false }">
            <div style="font-size: 0.8rem; font-weight: 800; text-transform: uppercase; letter-spacing: 0.05em; color: #374151; margin-bottom: 0.75rem;" class="dark:text-gray-200">
                3. Opsi Penggabungan &amp; Ringkasan Dampak
            </div>

            <div style="display: flex; flex-direction: column; gap: 0.6rem;">
                <label style="display: flex; align-items: flex-start; gap: 0.6rem; cursor: pointer; font-size: 0.875rem;">
                    <input type="checkbox" wire:model.live="transferBarcodeAsAlias" style="margin-top: 3px;" />
                    <div>
                        <div style="font-weight: 600;">Masukkan barcode lama ke Multi-Barcode Produk Global tujuan</div>
                        <div style="font-size: 0.78rem; color: #6b7280;">
                            Barcode <strong>{{ $this->sourceProduct->barcode ?: '-' }}</strong> akan ditambahkan ke multi-barcode <strong>{{ $this->targetProduct->sku }}</strong>, dan barcode pada produk duplikat diganti menjadi <strong>{{ $this->sourcePlaceholderBarcodePreview ?? '(kosong/null)' }}</strong> (kode SKU tanpa awalan <code>SKU-</code>).
                        </div>
                    </div>
                </label>

                <label style="display: flex; align-items: flex-start; gap: 0.6rem; cursor: pointer; font-size: 0.875rem;">
                    <input type="checkbox" wire:model.live="discontinueSource" style="margin-top: 3px;" />
                    <div>
                        <div style="font-weight: 600;">Nonaktifkan (Discontinue) produk duplikat setelah stok dipindahkan</div>
                        <div style="font-size: 0.78rem; color: #6b7280;">
                            Produk <strong>{{ $this->sourceProduct->sku }}</strong> dan stok cabangnya akan dinonaktifkan (<code>is_active = 0</code>).
                        </div>
                    </div>
                </label>
            </div>

            <div style="margin-top: 1.25rem; display: flex; justify-content: flex-end;">
                <button
                    type="button"
                    x-on:click="confirmOpen = true"
                    style="padding: 0.6rem 1.25rem; border-radius: 8px; font-weight: 700; font-size: 0.875rem; background-color: #059669; color: #ffffff; border: none; cursor: pointer;"
                >
                    Proses Gabung Produk
                </button>
            </div>

            <template x-teleport="body">
                <div
                    x-show="confirmOpen"
                    x-cloak
                    x-on:keydown.escape.window="if (confirmOpen && !submitting) confirmOpen = false"
                    style="position: fixed; top: 0; right: 0; bottom: 0; left: 0; z-index: 99999; background-color: rgba(15, 23, 42, 0.55); backdrop-filter: blur(4px);"
                >
                    <div style="min-height: 100vh; width: 100%; display: flex; align-items: center; justify-content: center; padding: 1rem; box-sizing: border-box;">
                        <div
                            x-show="confirmOpen"
                            x-transition.opacity.duration.150ms
                            x-on:click.outside="if (!submitting) confirmOpen = false"
                            class="mp-modal-card"
                            style="width: 100%; max-width: 460px; border-radius: 14px; box-shadow: 0 25px 50px -12px rgba(0,0,0,0.35); overflow: hidden;"
                        >
                            <div style="padding: 1.25rem;">
                                <h3 style="margin: 0; font-size: 1.05rem; font-weight: 700;">Konfirmasi Penggabungan Produk</h3>
                                <p style="margin: 0.5rem 0 0 0; font-size: 0.85rem; color: #4b5563;" class="dark:text-gray-300">
                                    Gabungkan <strong>{{ $this->sourceProduct->name }}</strong> (<code>{{ $this->sourceProduct->sku }}</code>) ke Produk Global <strong>{{ $this->targetProduct->name }}</strong> (<code>{{ $this->targetProduct->sku }}</code>)?
                                </p>
                                <div style="margin-top: 0.75rem; font-size: 0.78rem; color: #6b7280; padding: 0.65rem; border-radius: 8px; border: 1px dashed #cbd5e1;">
                                    • Cabang terpilih: <strong>{{ count($selectedBranchIds) }} cabang</strong><br>
                                    • Transfer barcode ke multi-barcode: <strong>{{ $transferBarcodeAsAlias ? 'Ya' : 'Tidak' }}</strong><br>
                                    • Discontinue produk duplikat: <strong>{{ $discontinueSource ? 'Ya' : 'Tidak' }}</strong>
                                </div>
                            </div>
                            <div class="mp-modal-footer" style="padding: 0.75rem 1.25rem; display: flex; justify-content: flex-end; gap: 0.5rem;">
                                <button
                                    type="button"
                                    x-on:click="confirmOpen = false"
                                    x-bind:disabled="submitting"
                                    style="padding: 0.45rem 0.95rem; font-size: 0.825rem; font-weight: 600; border-radius: 8px; cursor: pointer; border: 1px solid #d1d5db; background: #ffffff; color: #374151;"
                                >
                                    Batal
                                </button>
                                <button
                                    type="button"
                                    x-bind:disabled="submitting"
                                    x-on:click="submitting = true; $wire.executeMerge().finally(() => { submitting = false; confirmOpen = false; })"
                                    style="padding: 0.45rem 1rem; font-size: 0.825rem; font-weight: 700; border-radius: 8px; cursor: pointer; border: none; background-color: #059669; color: #ffffff;"
                                >
                                    <span x-show="!submitting">Ya, Gabungkan</span>
                                    <span x-show="submitting">Memproses...</span>
                                </button>
                            </div>
                        </div>
                    </div>
                </div>
            </template>
        </div>
    @endif
</x-filament-panels::page>
