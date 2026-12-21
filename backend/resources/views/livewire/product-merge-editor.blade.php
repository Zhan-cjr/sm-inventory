<div>
    <style>
        .pme-card { background-color: #ffffff; border: 1px solid #e5e7eb; border-radius: 12px; padding: 1.25rem; }
        .dark .pme-card { background-color: #1f2937; border-color: #374151; }
        .pme-input { width: 100%; padding: 0.5rem 0.75rem; border-radius: 8px; border: 1px solid #d1d5db; font-size: 0.85rem; background-color: #ffffff; color: #111827; }
        .dark .pme-input { background-color: #111827; border-color: #4b5563; color: #f9fafb; }
        .pme-dropdown { margin-top: 0.35rem; border: 1px solid #d1d5db; border-radius: 8px; background-color: #ffffff; max-height: 250px; overflow-y: auto; box-shadow: 0 10px 15px -3px rgba(0,0,0,0.1); }
        .dark .pme-dropdown { background-color: #111827; border-color: #4b5563; }
        .pme-dropdown-item { width: 100%; text-align: left; padding: 0.55rem 0.75rem; border-bottom: 1px solid #f3f4f6; cursor: pointer; display: block; background: transparent; }
        .dark .pme-dropdown-item { border-bottom-color: #1f2937; }
        .pme-dropdown-item:hover { background-color: #f3f4f6; }
        .dark .pme-dropdown-item:hover { background-color: #1f2937; }
        .pme-table { width: 100%; border-collapse: collapse; font-size: 0.825rem; }
        .pme-th { text-align: left; padding: 0.65rem 0.75rem; background-color: #f9fafb; border-bottom: 1px solid #e5e7eb; font-size: 0.72rem; text-transform: uppercase; letter-spacing: 0.04em; color: #4b5563; }
        .dark .pme-th { background-color: #111827; border-bottom-color: #374151; color: #9ca3af; }
        .pme-td { padding: 0.7rem 0.75rem; border-bottom: 1px solid #f3f4f6; vertical-align: top; }
        .dark .pme-td { border-bottom-color: #374151; }
        .pme-badge { display: inline-block; font-size: 0.68rem; font-weight: 700; padding: 2px 7px; border-radius: 5px; }
        .pme-modal-card { background-color: #ffffff; color: #111827; border: 1px solid #e5e7eb; }
        .dark .pme-modal-card { background-color: #1f2937; color: #f9fafb; border-color: #374151; }
        .pme-modal-footer { background-color: #f9fafb; border-top: 1px solid #e5e7eb; }
        .dark .pme-modal-footer { background-color: #111827; border-top-color: #374151; }
    </style>

    <!-- Header Dokumen -->
    <div class="pme-card" style="margin-bottom: 1rem;">
        <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(220px, 1fr)); gap: 1rem;">
            <div>
                <label style="display: block; font-size: 0.75rem; font-weight: 700; color: #4b5563; margin-bottom: 0.25rem;" class="dark:text-gray-300">No Dokumen</label>
                <input type="text" wire:model="merge_number" readonly class="pme-input" style="background-color: #f3f4f6; font-weight: 700;" />
            </div>
            <div>
                <label style="display: block; font-size: 0.75rem; font-weight: 700; color: #4b5563; margin-bottom: 0.25rem;" class="dark:text-gray-300">Tanggal</label>
                <input type="date" wire:model="merge_date" @disabled($readOnly) class="pme-input" />
            </div>
            <div>
                <label style="display: block; font-size: 0.75rem; font-weight: 700; color: #4b5563; margin-bottom: 0.25rem;" class="dark:text-gray-300">Status</label>
                <div style="padding-top: 0.35rem;">
                    <span class="pme-badge" style="{{ $status === 'COMPLETED' ? 'background:#dcfce7;color:#166534;' : 'background:#fef3c7;color:#92400e;' }}">
                        {{ $status === 'COMPLETED' ? 'SELESAI (COMPLETED)' : 'DRAFT' }}
                    </span>
                </div>
            </div>
            <div>
                <label style="display: block; font-size: 0.75rem; font-weight: 700; color: #4b5563; margin-bottom: 0.25rem;" class="dark:text-gray-300">Catatan</label>
                <input type="text" wire:model="notes" @disabled($readOnly) placeholder="Contoh: Rapikan duplikat pasca migrasi Dago" class="pme-input" />
            </div>
        </div>
    </div>

    <!-- Panel Tambah Pasangan ke Tabel (hanya saat belum COMPLETED / bukan readOnly) -->
    @if(!$readOnly)
        <div class="pme-card" style="margin-bottom: 1rem;">
            <div style="font-size: 0.78rem; font-weight: 800; text-transform: uppercase; letter-spacing: 0.04em; color: #374151; margin-bottom: 0.75rem;" class="dark:text-gray-200">
                Tambah Pasangan Produk ke Daftar Penggabungan
            </div>

            <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(300px, 1fr)); gap: 1rem;">
                <!-- Sumber -->
                <div>
                    <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 0.35rem;">
                        <span style="font-size: 0.75rem; font-weight: 700; color: #dc2626;">1. Produk Duplikat (Sumber)</span>
                        @if($this->pickerSourceProduct)
                            <button type="button" wire:click="clearPickerSource" style="font-size: 0.72rem; font-weight: 600; color: #dc2626; cursor: pointer;">Ganti</button>
                        @endif
                    </div>

                    @if(!$this->pickerSourceProduct)
                        <input type="text" wire:model.live.debounce.300ms="sourceSearch" placeholder="Cari nama, SKU, atau barcode produk duplikat..." class="pme-input" />
                        @if($this->sourceSearchResults->isNotEmpty())
                            <div class="pme-dropdown">
                                @foreach($this->sourceSearchResults as $prod)
                                    <button type="button" wire:click="selectPickerSource('{{ $prod->id }}')" class="pme-dropdown-item">
                                        <div style="font-weight: 700; font-size: 0.825rem;">{{ $prod->name }}</div>
                                        <div style="font-size: 0.72rem; color: #6b7280;">SKU: <strong>{{ $prod->sku }}</strong> | BC: <strong>{{ $prod->barcode ?: '-' }}</strong></div>
                                        @if($prod->stocks->isNotEmpty())
                                            <div style="font-size: 0.7rem; color: #2563eb;">
                                                Stok: {{ $prod->stocks->map(fn($s) => ($s->branch?->name ?? '-') . ': ' . number_format((float)$s->quantity_on_hand, 0))->implode(', ') }}
                                            </div>
                                        @endif
                                    </button>
                                @endforeach
                            </div>
                        @endif
                    @else
                        @php($ps = $this->pickerSourceProduct)
                        <div style="padding: 0.65rem 0.75rem; border-radius: 8px; border: 1px solid #fecaca; background-color: #fef2f2; font-size: 0.8rem;" class="dark:bg-red-950/20 dark:border-red-900">
                            <div style="font-weight: 700;">{{ $ps->name }}</div>
                            <div style="font-size: 0.75rem; color: #6b7280;">SKU: <strong>{{ $ps->sku }}</strong> · BC: <strong>{{ $ps->barcode ?: '-' }}</strong></div>
                            @if($ps->stocks->isNotEmpty())
                                <div style="margin-top: 0.45rem; display: flex; flex-wrap: wrap; gap: 0.5rem;">
                                    @foreach($ps->stocks as $st)
                                        <label style="display: inline-flex; align-items: center; gap: 0.3rem; font-size: 0.75rem; cursor: pointer;">
                                            <input type="checkbox" wire:model.live="pickerBranchIds" value="{{ $st->branch_id }}" />
                                            <span>{{ $st->branch?->name ?? '-' }} ({{ number_format((float)$st->quantity_on_hand, 0) }})</span>
                                        </label>
                                    @endforeach
                                </div>
                            @endif
                        </div>
                    @endif
                </div>

                <!-- Tujuan -->
                <div>
                    <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 0.35rem;">
                        <span style="font-size: 0.75rem; font-weight: 700; color: #059669;">2. Produk Global Tujuan</span>
                        @if($this->pickerTargetProduct)
                            <button type="button" wire:click="clearPickerTarget" style="font-size: 0.72rem; font-weight: 600; color: #dc2626; cursor: pointer;">Ganti</button>
                        @endif
                    </div>

                    @if(!$this->pickerTargetProduct)
                        <input type="text" wire:model.live.debounce.300ms="targetSearch" placeholder="Cari nama, SKU, atau barcode Produk Global tujuan..." class="pme-input" />
                        @if($this->targetSearchResults->isNotEmpty())
                            <div class="pme-dropdown">
                                @foreach($this->targetSearchResults as $prod)
                                    <button type="button" wire:click="selectPickerTarget('{{ $prod->id }}')" class="pme-dropdown-item">
                                        <div style="font-weight: 700; font-size: 0.825rem;">{{ $prod->name }}</div>
                                        <div style="font-size: 0.72rem; color: #6b7280;">SKU: <strong>{{ $prod->sku }}</strong> | BC: <strong>{{ $prod->barcode ?: '-' }}</strong> | Jual: Rp {{ number_format((float)$prod->selling_price, 0, ',', '.') }}</div>
                                    </button>
                                @endforeach
                            </div>
                        @endif
                    @else
                        @php($pt = $this->pickerTargetProduct)
                        <div style="padding: 0.65rem 0.75rem; border-radius: 8px; border: 1px solid #a7f3d0; background-color: #ecfdf5; font-size: 0.8rem;" class="dark:bg-emerald-950/20 dark:border-emerald-900">
                            <div style="font-weight: 700;">{{ $pt->name }}</div>
                            <div style="font-size: 0.75rem; color: #6b7280;">SKU: <strong>{{ $pt->sku }}</strong> · BC: <strong>{{ $pt->barcode ?: '-' }}</strong> · Rp {{ number_format((float)$pt->selling_price, 0, ',', '.') }}</div>
                        </div>
                    @endif
                </div>
            </div>

            <div style="margin-top: 0.85rem; display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 0.75rem; padding-top: 0.75rem; border-top: 1px solid #f3f4f6;">
                <div style="display: flex; flex-wrap: wrap; gap: 1rem; font-size: 0.8rem;">
                    <label style="display: inline-flex; align-items: center; gap: 0.4rem; cursor: pointer;">
                        <input type="checkbox" wire:model="pickerTransferBarcode" />
                        <span>Masukkan barcode lama ke Multi-Barcode tujuan (SKU tanpa <code>SKU-</code> jadi barcode asal)</span>
                    </label>
                    <label style="display: inline-flex; align-items: center; gap: 0.4rem; cursor: pointer;">
                        <input type="checkbox" wire:model="pickerDiscontinue" />
                        <span>Discontinue produk duplikat</span>
                    </label>
                </div>

                <button
                    type="button"
                    wire:click="addRowToTable"
                    style="padding: 0.5rem 1rem; border-radius: 8px; font-weight: 700; font-size: 0.825rem; background-color: #2563eb; color: #ffffff; border: none; cursor: pointer;"
                >
                    + Tambah ke Daftar
                </button>
            </div>
        </div>
    @endif

    <!-- Tabel Daftar Produk yang Akan / Sudah Digabung -->
    <div class="pme-card" x-data="{ confirmOpen: false, submitting: false }">
        <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 0.75rem;">
            <div style="font-size: 0.8rem; font-weight: 800; text-transform: uppercase; letter-spacing: 0.04em; color: #374151;" class="dark:text-gray-200">
                Daftar Item Penggabungan ({{ count($rows) }} Baris)
            </div>
        </div>

        <div style="overflow-x: auto;">
            <table class="pme-table">
                <thead>
                    <tr>
                        <th class="pme-th" style="width: 40px; text-align: center;">No</th>
                        <th class="pme-th">Produk Duplikat (Sumber)</th>
                        <th class="pme-th">Produk Global Tujuan</th>
                        <th class="pme-th">Cabang &amp; Qty</th>
                        <th class="pme-th">Opsi</th>
                        <th class="pme-th">Status</th>
                        @if(!$readOnly)
                            <th class="pme-th" style="width: 70px; text-align: center;">Aksi</th>
                        @endif
                    </tr>
                </thead>
                <tbody>
                    @forelse($rows as $idx => $row)
                        <tr>
                            <td class="pme-td" style="text-align: center; font-weight: 600;">{{ $idx + 1 }}</td>
                            <td class="pme-td">
                                <div style="font-weight: 700;">{{ $row['source_name'] }}</div>
                                <div style="font-size: 0.75rem; color: #6b7280;">SKU: <strong>{{ $row['source_sku'] }}</strong> · BC: {{ $row['source_barcode'] }}</div>
                                @if(!empty($row['source_new_barcode']))
                                    <div style="font-size: 0.72rem; color: #4b5563;">BC baru (SKU): <code>{{ $row['source_new_barcode'] }}</code></div>
                                @endif
                            </td>
                            <td class="pme-td">
                                <div style="font-weight: 700; color: #047857;" class="dark:text-emerald-400">{{ $row['target_name'] }}</div>
                                <div style="font-size: 0.75rem; color: #6b7280;">SKU: <strong>{{ $row['target_sku'] }}</strong> · BC: {{ $row['target_barcode'] }} · Rp {{ number_format((float)$row['target_selling_price'], 0, ',', '.') }}</div>
                                @if(!empty($row['barcodes_added']))
                                    <div style="font-size: 0.72rem; color: #2563eb;">+Multi-BC: {{ implode(', ', $row['barcodes_added']) }}</div>
                                @endif
                            </td>
                            <td class="pme-td">
                                <div style="font-weight: 700;">Qty: {{ number_format((float)$row['total_qty'], 0) }}</div>
                                <div style="font-size: 0.75rem; color: #6b7280;">{{ $row['branch_summary'] }}</div>
                            </td>
                            <td class="pme-td" style="font-size: 0.75rem;">
                                <div>{{ $row['transfer_barcode_as_alias'] ? '✓ Multi-Barcode' : '– Tanpa Multi-BC' }}</div>
                                <div>{{ $row['discontinue_source'] ? '✓ Discontinue Asal' : '– Tetap Aktif' }}</div>
                            </td>
                            <td class="pme-td">
                                <span class="pme-badge" style="{{ ($row['status'] ?? 'PENDING') === 'COMPLETED' ? 'background:#dcfce7;color:#166534;' : 'background:#f1f5f9;color:#475569;' }}">
                                    {{ ($row['status'] ?? 'PENDING') === 'COMPLETED' ? 'SELESAI' : 'MENUNGGU' }}
                                </span>
                            </td>
                            @if(!$readOnly)
                                <td class="pme-td" style="text-align: center;">
                                    @if(($row['status'] ?? 'PENDING') !== 'COMPLETED')
                                        <button type="button" wire:click="removeRow({{ $idx }})" style="color: #dc2626; font-weight: 600; font-size: 0.78rem; cursor: pointer;">Hapus</button>
                                    @endif
                                </td>
                            @endif
                        </tr>
                    @empty
                        <tr>
                            <td colspan="{{ $readOnly ? 6 : 7 }}" class="pme-td" style="text-align: center; padding: 2rem; color: #6b7280;">
                                Belum ada produk di daftar. Pilih Produk Duplikat &amp; Produk Global Tujuan di atas lalu klik <strong>+ Tambah ke Daftar</strong>.
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        @if(!$readOnly)
            <div style="margin-top: 1.25rem; display: flex; justify-content: flex-end; gap: 0.75rem;">
                <button
                    type="button"
                    wire:click="saveDraft"
                    style="padding: 0.55rem 1.1rem; border-radius: 8px; font-weight: 600; font-size: 0.85rem; background-color: #ffffff; color: #374151; border: 1px solid #d1d5db; cursor: pointer;"
                >
                    Simpan Draft
                </button>
                <button
                    type="button"
                    x-on:click="confirmOpen = true"
                    @disabled(empty($rows))
                    style="padding: 0.55rem 1.25rem; border-radius: 8px; font-weight: 700; font-size: 0.85rem; background-color: #059669; color: #ffffff; border: none; cursor: pointer; {{ empty($rows) ? 'opacity: 0.5; cursor: not-allowed;' : '' }}"
                >
                    Proses &amp; Selesaikan Penggabungan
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
                            class="pme-modal-card"
                            style="width: 100%; max-width: 440px; border-radius: 14px; box-shadow: 0 25px 50px -12px rgba(0,0,0,0.35); overflow: hidden;"
                        >
                            <div style="padding: 1.25rem;">
                                <h3 style="margin: 0; font-size: 1.05rem; font-weight: 700;">Konfirmasi Proses Penggabungan</h3>
                                <p style="margin: 0.5rem 0 0 0; font-size: 0.85rem; color: #4b5563;" class="dark:text-gray-300">
                                    Anda akan memproses <strong>{{ count($rows) }} baris</strong> penggabungan produk pada dokumen <strong>{{ $merge_number }}</strong>. Stok akan dipindahkan, barcode lama didaftarkan sesuai opsi, dan produk duplikat di-discontinue.
                                </p>
                            </div>
                            <div class="pme-modal-footer" style="padding: 0.75rem 1.25rem; display: flex; justify-content: flex-end; gap: 0.5rem;">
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
                                    x-on:click="submitting = true; $wire.processMerge().finally(() => { submitting = false; confirmOpen = false; })"
                                    style="padding: 0.45rem 1rem; font-size: 0.825rem; font-weight: 700; border-radius: 8px; cursor: pointer; border: none; background-color: #059669; color: #ffffff;"
                                >
                                    <span x-show="!submitting">Ya, Proses Semua</span>
                                    <span x-show="submitting">Memproses...</span>
                                </button>
                            </div>
                        </div>
                    </div>
                </div>
            </template>
        @endif
    </div>
</div>
