<div class="h-full flex flex-col bg-white dark:bg-gray-900 rounded-xl shadow-sm border border-gray-200 dark:border-gray-800 overflow-hidden font-sans text-sm"
     x-data="{
        focusRowQty(index) {
            setTimeout(() =>
 {
                let el = document.getElementById('qty-' + index);
                if (el) { el.focus(); el.select(); }
            }, 100);
        },
        handleGridNav(event) {
            let current = event.target;
            if (!current.classList.contains('pos-grid-input')) return;
            
            let key = event.key;
            if (['ArrowUp', 'ArrowDown', 'ArrowLeft', 'ArrowRight', 'Enter'].includes(key)) {
                let tr = current.closest('tr');
                let tbody = tr.closest('tbody');
                if (!tr || !tbody) return;
                
                let rowInputs = Array.from(tr.querySelectorAll('.pos-grid-input:not([disabled])'));
                let colIndex = rowInputs.indexOf(current);
                if (colIndex === -1) return;
                
                let rows = Array.from(tbody.querySelectorAll('tr'));
                let rowIndex = rows.indexOf(tr);
                
                let target = null;
                
                if (key === 'ArrowRight' || key === 'Enter') {
                    event.preventDefault();
                    if (colIndex < rowInputs.length - 1) {
                        target = rowInputs[colIndex + 1];
                    } else if (key === 'Enter') {
                        target = document.getElementById('search-input');
                    }
                } else if (key === 'ArrowLeft') {
                    event.preventDefault();
                    if (colIndex > 0) {
                        target = rowInputs[colIndex - 1];
                    }
                } else if (key === 'ArrowUp') {
                    event.preventDefault();
                    if (rowIndex > 0) {
                        let prevRowInputs = Array.from(rows[rowIndex - 1].querySelectorAll('.pos-grid-input:not([disabled])'));
                        if (prevRowInputs.length > colIndex) target = prevRowInputs[colIndex];
                    }
                } else if (key === 'ArrowDown') {
                    event.preventDefault();
                    if (rowIndex < rows.length - 1) {
                        let nextRowInputs = Array.from(rows[rowIndex + 1].querySelectorAll('.pos-grid-input:not([disabled])'));
                        if (nextRowInputs.length > colIndex) target = nextRowInputs[colIndex];
                    }
                }
                
                if (target) {
                    target.focus();
                    if (typeof target.select === 'function') target.select();
                }
            }
        }
     }"
     @item-added.window="focusRowQty($event.detail.index)">
    <style>
        .pos-input { padding: 0.375rem 0.5rem; border: 1px solid #d1d5db; width: 100%; border-radius: 0.375rem; background-color: #f9fafb; font-size: 0.875rem; }
        .pos-grid-input { padding: 0.35rem 0.4rem !important; font-size: 0.85rem !important; font-weight: 600 !important; width: 100% !important; }
        .pos-input:focus { outline: none; border-color: #3b82f6; box-shadow: 0 0 0 1px #3b82f6; }
        .pos-label { font-weight: 500; color: #4b5563; font-size: 0.875rem; padding-right: 0.5rem; }
        .pos-grid-th { background-color: #f3f4f6; border-bottom: 1px solid #e5e7eb; padding: 0.5rem; text-align: left; font-weight: 600; color: #374151; font-size: 0.75rem; text-transform: uppercase; letter-spacing: 0.05em;}
        .pos-grid-td { border-bottom: 1px solid #f3f4f6; padding: 0.5rem; background-color: white; font-size: 0.875rem; color: #1f2937; }
        
        .dark .pos-input { background-color: #1f2937 !important; border-color: #374151 !important; color: #f3f4f6 !important; }
        .dark .pos-input:focus { border-color: #60a5fa !important; box-shadow: 0 0 0 1px #60a5fa !important; }
        .dark .pos-label { color: #9ca3af !important; }
        .dark .pos-grid-th { background-color: #111827 !important; border-color: #374151 !important; color: #d1d5db !important; }
        .dark .pos-grid-td { background-color: #1f2937 !important; border-color: #374151 !important; color: #f3f4f6 !important; }
        .dark .bg-white { background-color: #1f2937 !important; }
        .dark .empty-state { color: #9ca3af !important; }
        
        .grid-layout { display: grid; grid-template-columns: 1fr 1fr; gap: 1rem; }
        .flex-between { display: flex; justify-content: space-between; align-items: center; }
        .flex-end { display: flex; justify-content: flex-end; align-items: center; }

        /* Hide number spin buttons */
        input[type=number].pos-input::-webkit-outer-spin-button,
        input[type=number].pos-input::-webkit-inner-spin-button {
            -webkit-appearance: none;
            margin: 0;
        }
        input[type=number].pos-input {
            -moz-appearance: textfield;
        }

        .search-result-item { border-left: 4px solid transparent; transition: all 0.1s ease-in-out; }
        .highlighted-item { background-color: #dbeafe !important; border-left: 4px solid #2563eb !important; }
        .dark .highlighted-item { background-color: #374151 !important; border-left: 4px solid #60a5fa !important; }
    </style>

    @if($readOnly)
        @php
            $poStatusLower = strtolower((string) ($purchaseOrder->status ?? ''));
            $poStatusMeta = match ($poStatusLower) {
                'pending_approval' => ['label' => 'MENUNGGU PERSETUJUAN', 'bg' => '#fef3c7', 'text' => '#b45309', 'border' => '#fcd34d'],
                'approved' => ['label' => 'DISETUJUI (APPROVED)', 'bg' => '#dcfce7', 'text' => '#166534', 'border' => '#86efac'],
                'rejected' => ['label' => 'DITOLAK', 'bg' => '#fee2e2', 'text' => '#b91c1c', 'border' => '#fca5a5'],
                'partially_received' => ['label' => 'DITERIMA SEBAGIAN', 'bg' => '#dbeafe', 'text' => '#1d4ed8', 'border' => '#93c5fd'],
                'completed' => ['label' => 'SELESAI', 'bg' => '#dcfce7', 'text' => '#166534', 'border' => '#86efac'],
                default => ['label' => strtoupper($poStatusLower ?: 'DRAFT'), 'bg' => '#f3f4f6', 'text' => '#374151', 'border' => '#d1d5db'],
            };
        @endphp
        <div style="padding: 0.65rem 1rem; background-color: #eff6ff; border-bottom: 1px solid #bfdbfe; color: #1e40af; font-size: 0.85rem; font-weight: 500; display: flex; align-items: center; justify-content: space-between; gap: 0.75rem; flex-wrap: wrap;" class="dark:bg-blue-950/40 dark:border-blue-900 dark:text-blue-200"
             x-data x-init="$nextTick(() => { $el.parentElement.querySelectorAll('input:not(.pos-approval-input), select:not(.pos-approval-input), textarea:not(.pos-approval-input)').forEach(el => { el.disabled = true; }); })">
            <span>Mode Lihat (Read-Only) &mdash; Data tidak dapat diubah di halaman ini. Klik tombol <strong>Edit</strong> di kanan atas jika perlu melakukan perubahan.</span>
            <span style="font-size: 0.72rem; font-weight: 800; padding: 0.2rem 0.6rem; border-radius: 9999px; background-color: {{ $poStatusMeta['bg'] }}; color: {{ $poStatusMeta['text'] }}; border: 1px solid {{ $poStatusMeta['border'] }}; white-space: nowrap;">
                Status: {{ $poStatusMeta['label'] }}
            </span>
        </div>
    @endif

    <!-- Top Section (Order & Supplier) -->
    <div style="padding: 1rem; border-bottom: 1px solid #e5e7eb;" class="dark:border-gray-700 bg-gray-50 dark:bg-gray-800">
        <div class="grid-layout">
            
            <!-- Order Panel -->
            <div>
                <div style="font-weight: 600; font-size: 1rem; margin-bottom: 0.5rem; color: #111827;" class="dark:text-gray-200">Detail Pemesanan</div>
                <table style="width: 100%; border-collapse: separate; border-spacing: 0 0.5rem;">
                    <tr>
                        <td style="width: 30%;" class="pos-label">No Nota</td>
                        <td><input type="text" class="pos-input" style="background-color: #e5e7eb; cursor: not-allowed;" readonly wire:model="po_number"></td>
                    </tr>
                    <tr>
                        <td class="pos-label">Tanggal</td>
                        <td><input onfocus="this.select()" type="date" class="pos-input" wire:model.live="po_date" @if($purchaseOrder) disabled style="background-color: #e5e7eb; cursor: not-allowed;" @endif></td>
                    </tr>
                    <tr>
                        <td class="pos-label">Tgl Kedaluwarsa</td>
                        <td><input onfocus="this.select()" type="date" class="pos-input" wire:model="expired_date" @if($purchaseOrder) disabled style="background-color: #e5e7eb; cursor: not-allowed;" @endif></td>
                    </tr>
                    <tr>
                        <td class="pos-label">Faktur</td>
                        <td><input onfocus="this.select()" type="text" class="pos-input" wire:model="faktur"></td>
                    </tr>
                    <tr>
                        <td class="pos-label">Lokasi Cabang</td>
                        <td>
                            <select class="pos-input" wire:model="branch_id" @if(auth()->user()->branch_id || $purchaseOrder) disabled style="background-color: #e5e7eb; cursor: not-allowed;" @endif>
                                <option value="">-- Pusat / Global (Semua Cabang) --</option>
                                @foreach($branches as $branch)
                                    <option value="{{ $branch->id }}">{{ $branch->name }}</option>
                                @endforeach
                            </select>
                        </td>
                    </tr>
                    <tr>
                        <td class="pos-label">Catatan</td>
                        <td><input onfocus="this.select()" type="text" class="pos-input" wire:model="notes" placeholder="Catatan tambahan..."></td>
                    </tr>
                </table>
            </div>

            <!-- Supplier Panel -->
            <div>
                <div class="flex-between" style="margin-bottom: 0.5rem;">
                    <div style="font-weight: 600; font-size: 1rem; color: #111827;" class="dark:text-gray-200">Detail Supplier</div>
                    <div style="display: flex; align-items: center; gap: 0.5rem;">
                        {{-- Tombol Promo Supplier --}}
                        <button type="button" 
                                wire:click="openPromoModal" 
                                class="pos-input" 
                                style="display: flex; align-items: center; gap: 0.4rem; background: #059669; color: white; border: none; cursor: pointer; padding: 0.25rem 0.75rem; border-radius: 0.375rem; font-weight: 600;"
                                title="Upload Excel atau Paste Teks WA Promo Supplier">
                            <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" fill="currentColor" viewBox="0 0 16 16"><path d="M2.5 1A1.5 1.5 0 0 0 1 2.5v11A1.5 1.5 0 0 0 2.5 15h6.086a1.5 1.5 0 0 0 1.06-.44l4.915-4.914A1.5 1.5 0 0 0 15 8.586V2.5A1.5 1.5 0 0 0 13.5 1h-11zM2 2.5a.5.5 0 0 1 .5-.5h11a.5.5 0 0 1 .5.5V8H9.5A1.5 1.5 0 0 0 8 9.5V14H2.5a.5.5 0 0 1-.5-.5v-11zm7 11.293V9.5a.5.5 0 0 1 .5-.5h4.293L9 13.793z"/></svg>
                            Promo Supplier
                        </button>

                        @if($supplier_id)
                        <div x-data="{ openSaran: false }" style="position: relative;">
                            <button @click="openSaran = !openSaran" 
                                    class="pos-input" 
                                    style="display: flex; align-items: center; gap: 0.45rem; background: linear-gradient(135deg, #2563eb, #1d4ed8); color: white; border: none; cursor: pointer; padding: 0.35rem 0.85rem; border-radius: 0.45rem; font-weight: 600; font-size: 0.82rem; box-shadow: 0 4px 6px -1px rgba(37, 99, 235, 0.25); transition: all 0.15s ease;">
                                <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.5"><path stroke-linecap="round" stroke-linejoin="round" d="M13 10V3L4 14h7v7l9-11h-7z"/></svg>
                                <span>Saran Order</span>
                                <svg xmlns="http://www.w3.org/2000/svg" width="12" height="12" fill="currentColor" viewBox="0 0 16 16" style="transition: transform 0.2s;" :style="openSaran ? 'transform: rotate(180deg)' : ''"><path fill-rule="evenodd" d="M1.646 4.646a.5.5 0 0 1 .708 0L8 10.293l5.646-5.647a.5.5 0 0 1 .708.708l-6 6a.5.5 0 0 1-.708 0l-6-6a.5.5 0 0 1 0-.708z"/></svg>
                                <span wire:loading wire:target="applySaranOrder" class="animate-spin" style="margin-left: 0.2rem;">
                                    <svg xmlns="http://www.w3.org/2000/svg" width="12" height="12" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="3"><path stroke-linecap="round" stroke-linejoin="round" d="M4 4v5h.582m15.356 2A8.001 8.001 0 004.582 9m0 0H9m11 11v-5h-.581m0 0a8.003 8.003 0 01-15.357-2m15.357 2H15" /></svg>
                                </span>
                            </button>
                            <div x-show="openSaran" @click.away="openSaran = false" 
                                 x-transition:enter="transition ease-out duration-150"
                                 x-transition:enter-start="opacity-0 transform scale-95"
                                 x-transition:enter-end="opacity-100 transform scale-100"
                                 x-transition:leave="transition ease-in duration-100"
                                 x-transition:leave-start="opacity-100 transform scale-100"
                                 x-transition:leave-end="opacity-0 transform scale-95"
                                 style="position: absolute; right: 0; top: calc(100% + 6px); z-index: 100; border-radius: 0.75rem; width: 21rem; box-shadow: 0 20px 25px -5px rgba(0, 0, 0, 0.25), 0 8px 10px -6px rgba(0, 0, 0, 0.15); overflow: hidden; background-color: #ffffff !important; border: 1px solid #cbd5e1;" 
                                 class="pos-dropdown-bg dark:bg-gray-800 dark:border-gray-700">
                                
                                <div style="padding: 0.75rem 1rem; background-color: #f8fafc; border-bottom: 1px solid #e2e8f0;" class="dark:bg-gray-900 dark:border-gray-700">
                                    <div style="font-size: 0.72rem; font-weight: 800; color: #1e293b; letter-spacing: 0.05em; text-transform: uppercase;" class="dark:text-gray-200">
                                        Pilih Metode Saran Restock
                                    </div>
                                    <div style="font-size: 0.75rem; color: #64748b; margin-top: 2px;" class="dark:text-gray-400">
                                        Otomatis mengisi keranjang sesuai parameter cabang
                                    </div>
                                </div>

                                <div style="padding: 0.6rem; background-color: #ffffff;" class="pos-dropdown-bg dark:bg-gray-800">
                                    {{-- Opsi 1: Min-Max --}}
                                    <button type="button" wire:click="applySaranOrder('minmax')" @click="openSaran = false" 
                                            style="background-color: #ffffff; border: 1px solid #e2e8f0; margin-bottom: 0.5rem;"
                                            class="w-full text-left p-3 rounded-lg transition-all group hover:bg-blue-50 hover:border-blue-300 dark:bg-gray-800 dark:border-gray-700 dark:hover:bg-gray-700">
                                        <div style="display: flex; align-items: flex-start; gap: 0.75rem;">
                                            <div style="padding: 0.45rem; border-radius: 0.5rem; background-color: #eff6ff; color: #2563eb; flex-shrink: 0;" class="group-hover:bg-blue-600 group-hover:text-white transition-colors">
                                                <svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M9 12l2 2 4-4m5.618-4.016A11.955 11.955 0 0112 2.944a11.955 11.955 0 01-8.618 3.04A12.02 12.02 0 003 9c0 5.591 3.824 10.29 9 11.622 5.176-1.332 9-6.03 9-11.622 0-1.042-.133-2.052-.382-3.016z"/></svg>
                                            </div>
                                            <div style="flex-grow: 1;">
                                                <div style="display: flex; align-items: center; justify-content: space-between;">
                                                    <span style="font-weight: 700; font-size: 0.85rem; color: #0f172a;" class="dark:text-gray-100 group-hover:text-blue-700">Batas Stok Min/Max</span>
                                                    <span style="font-size: 0.65rem; font-weight: 700; padding: 2px 7px; border-radius: 9999px; background-color: #dbeafe; color: #1e40af;">Ambang Siklus</span>
                                                </div>
                                                <div style="font-size: 0.75rem; color: #475569; margin-top: 3px; line-height: 1.35;" class="dark:text-gray-300">
                                                    Order saat stok &lt; ambang batas siklus (Min + Penjualan Siklus). Mengisi kembali hingga plafon max cabang.
                                                </div>
                                            </div>
                                        </div>
                                    </button>

                                    {{-- Opsi 2: Trend Penjualan WMA Cerdas --}}
                                    <button type="button" wire:click="applySaranOrder('sales')" @click="openSaran = false" 
                                            style="background-color: #ffffff; border: 1px solid #e2e8f0;"
                                            class="w-full text-left p-3 rounded-lg transition-all group hover:bg-emerald-50 hover:border-emerald-300 dark:bg-gray-800 dark:border-gray-700 dark:hover:bg-gray-700">
                                        <div style="display: flex; align-items: flex-start; gap: 0.75rem;">
                                            <div style="padding: 0.45rem; border-radius: 0.5rem; background-color: #ecfdf5; color: #059669; flex-shrink: 0;" class="group-hover:bg-emerald-600 group-hover:text-white transition-colors">
                                                <svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M13 7h8m0 0v8m0-8l-8 8-4-4-6 6"/></svg>
                                            </div>
                                            <div style="flex-grow: 1;">
                                                <div style="display: flex; align-items: center; justify-content: space-between;">
                                                    <span style="font-weight: 700; font-size: 0.85rem; color: #0f172a;" class="dark:text-gray-100 group-hover:text-emerald-700">Trend Penjualan Cerdas</span>
                                                    <span style="font-size: 0.65rem; font-weight: 700; padding: 2px 7px; border-radius: 9999px; background-color: #d1fae5; color: #065f46;">WMA + PO Jalan</span>
                                                </div>
                                                <div style="font-size: 0.75rem; color: #475569; margin-top: 3px; line-height: 1.35;" class="dark:text-gray-300">
                                                    Analisa bobot 3 bulan + lead time dikurangi kuantitas PO yang masih di jalan.
                                                </div>
                                            </div>
                                        </div>
                                    </button>
                                </div>
                            </div>
                        </div>
                        @else
                        <button class="pos-input" style="display: flex; align-items: center; gap: 0.45rem; background: #cbd5e1; color: #64748b; border: none; cursor: not-allowed; padding: 0.35rem 0.85rem; border-radius: 0.45rem; font-weight: 600; font-size: 0.82rem;" disabled>
                            <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.5"><path stroke-linecap="round" stroke-linejoin="round" d="M13 10V3L4 14h7v7l9-11h-7z"/></svg>
                            <span>Saran Order</span>
                        </button>
                        @endif
                    </div>
                </div>
                <table style="width: 100%; border-collapse: separate; border-spacing: 0 0.5rem;">
                    <tr>
                        <td style="width: 30%;" class="pos-label">Supplier</td>
                        <td>
                            <div x-data="{ 
                                open: false, 
                                search: '', 
                                suppliers: @js($suppliers),
                                get filteredSuppliers() {
                                    if (this.search === '') return this.suppliers;
                                    return this.suppliers.filter(s => 
                                        (s.name || '').toLowerCase().includes(this.search.toLowerCase()) || 
                                        (s.code || '').toLowerCase().includes(this.search.toLowerCase())
                                    );
                                },
                                selectSupplier(id) {
                                    @this.set('supplier_id', id);
                                    this.open = false;
                                    this.search = '';
                                }
                            }" style="position: relative;">
                                <button type="button" @if($purchaseOrder) disabled @else @click="open = !open" @endif
                                        class="pos-input flex-between {{ $purchaseOrder ? '' : 'bg-white dark:bg-gray-800' }}" 
                                        style="display: flex; justify-content: space-between; align-items: center; width: 100%; {{ $purchaseOrder ? 'background-color: #e5e7eb; cursor: not-allowed;' : 'cursor: pointer;' }}">
                                    <span>{{ $supplier_id ? (collect($suppliers)->firstWhere('id', $supplier_id)['code'] . ' - ' . collect($suppliers)->firstWhere('id', $supplier_id)['name']) : 'Pilih Supplier...' }}</span>
                                    <svg style="width: 1rem; height: 1rem; color: #9ca3af;" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7"></path></svg>
                                </button>
                                
                                <div x-show="open" @click.away="open = false" 
                                     style="position: absolute; left: 0; z-index: 50; margin-top: 0.25rem;  border-radius: 0.375rem; box-shadow: 0 10px 15px -3px rgba(0, 0, 0, 0.1); max-height: 15rem; overflow-y: auto; width: 100%; min-width: 300px; max-width: 500px;" 
                                     class="pos-dropdown-bg border border-gray-200 dark:border-gray-700">
                                    <div style="position: sticky; top: 0; padding: 0.5rem; background: white; border-bottom: 1px solid #f3f4f6;" class="pos-dropdown-bg border border-gray-200 dark:border-gray-700">
                                        <input onfocus="this.select()" type="text" x-model="search" class="pos-input" placeholder="Cari supplier..." autofocus @keydown.escape="open = false">
                                    </div>
                                    <template x-for="s in filteredSuppliers" :key="s.id">
                                        <div @click="selectSupplier(s.id)" 
                                             style="padding: 0.5rem; cursor: pointer; border-bottom: 1px solid #f9fafb;"
                                             class="hover:bg-blue-50 dark:hover:bg-gray-700 dark:border-gray-700"
                                             :style="s.id == '{{ $supplier_id }}' ? 'background-color: #eff6ff;' : ''">
                                            <div style="font-weight: 700; color: #1f2937;" class="dark:text-gray-200" x-text="s.code"></div>
                                            <div style="font-size: 0.75rem; color: #6b7280;" class="dark:text-gray-400" x-text="s.name"></div>
                                        </div>
                                    </template>
                                    <div x-show="filteredSuppliers.length === 0" style="padding: 1rem; text-align: center; color: #9ca3af; font-style: italic;">
                                        Supplier tidak ditemukan.
                                    </div>
                                </div>
                            </div>
                        </td>
                    </tr>
                    @php
                        $selectedSupplier = collect($suppliers)->firstWhere('id', $supplier_id);
                    @endphp
                    <tr>
                        <td class="pos-label">Sub Divisi</td>
                        <td>
                            <select wire:model.live="supplier_division_id" class="pos-input dark:bg-gray-800 dark:text-gray-200 dark:border-gray-700" style="width: 100%;">
                                <option value="">-- Semua Sub Divisi --</option>
                                @if($selectedSupplier && $selectedSupplier->divisions)
                                    @foreach($selectedSupplier->divisions as $div)
                                        <option value="{{ $div->id }}">{{ $div->name }}</option>
                                    @endforeach
                                @endif
                            </select>
                        </td>
                    </tr>
                    <tr>
                        <td class="pos-label">Alamat</td>
                        <td><div class="pos-input" style="background-color: transparent; border-color: transparent; padding-left: 0;">{{ $selectedSupplier ? $selectedSupplier->address : '-' }}</div></td>
                    </tr>
                    <tr>
                        <td class="pos-label">No Telp</td>
                        <td><div class="pos-input" style="background-color: transparent; border-color: transparent; padding-left: 0;">{{ $selectedSupplier ? $selectedSupplier->phone : '-' }}</div></td>
                    </tr>
                    @if($supplier_id)
                        @php
                            $activeCycle = \App\Services\SuggestedOrderService::resolveInventoryCycle($supplier_id, $supplier_division_id, $branch_id);
                            $cycleDays = (int)($activeCycle['target_days'] ?? 14);
                            $cycleLead = (int)($activeCycle['lead_time'] ?? 3);
                            $cycleDesc = match ($cycleDays) {
                                7 => '7 Hari (1 Minggu)',
                                14 => '14 Hari (2 Minggu)',
                                21 => '21 Hari (3 Minggu)',
                                30 => '30 Hari (1 Bulan)',
                                default => "{$cycleDays} Hari",
                            };
                        @endphp
                        <tr>
                            <td class="pos-label" style="vertical-align: top; padding-top: 0.6rem;">Siklus Order</td>
                            <td>
                                <div style="display: inline-flex; flex-wrap: wrap; align-items: center; gap: 0.45rem; padding: 0.25rem 0.6rem; border-radius: 0.375rem; background-color: #eff6ff; border: 1px solid #bfdbfe; color: #1e40af; font-size: 0.78rem; font-weight: 600;"
                                     class="dark:bg-blue-950/40 dark:border-blue-800 dark:text-blue-200"
                                     title="Parameter ini dikunci sesuai pengaturan Master Supplier ({{ $activeCycle['source_label'] ?? 'Default Supplier' }})">
                                    <span>📅 Cover Stok: {{ $cycleDesc }}</span>
                                    <span style="color: #93c5fd;">|</span>
                                    <span>🚚 Lead Time: {{ $cycleLead }} Hari</span>
                                    <span style="font-size: 0.68rem; padding: 1px 6px; border-radius: 9999px; background-color: #dbeafe; color: #1d4ed8;" class="dark:bg-blue-900 dark:text-blue-200">
                                        {{ $activeCycle['source_label'] ?? 'Default Supplier' }}
                                    </span>
                                </div>

                                {{-- Penjelasan Alur Perhitungan Metode Saran Order --}}
                                @if($lastSaranMethod === 'minmax')
                                    <div style="margin-top: 0.45rem; padding: 0.5rem 0.65rem; border-radius: 0.375rem; background-color: #f0fdf4; border: 1px solid #bbf7d0; font-size: 0.73rem; color: #166534; line-height: 1.45;" class="dark:bg-green-950/40 dark:border-green-800 dark:text-green-200">
                                        <div style="font-weight: 700; display: flex; align-items: center; gap: 4px; margin-bottom: 2px;">
                                            <span>🛡️ Metode Aktif: Batas Stok Min/Max (Ambang Toleransi Siklus)</span>
                                        </div>
                                        <div>
                                            <strong>Alur Perhitungan:</strong> Sistem memeriksa stok fisik + PO jalan terhadap <strong>Ambang Batas Order</strong> (<code>Min Stok + Penjualan {{ $cycleDesc }}</code>). Jika stok di bawah ambang batas (diprediksi habis sebelum sales berkunjung lagi), sistem menyarankan order hingga mengisi penuh ke <strong>Plafon Max Stok</strong> cabang.
                                        </div>
                                    </div>
                                @elseif($lastSaranMethod === 'sales')
                                    <div style="margin-top: 0.45rem; padding: 0.5rem 0.65rem; border-radius: 0.375rem; background-color: #eff6ff; border: 1px solid #bfdbfe; font-size: 0.73rem; color: #1e40af; line-height: 1.45;" class="dark:bg-blue-950/40 dark:border-blue-800 dark:text-blue-200">
                                        <div style="font-weight: 700; display: flex; align-items: center; gap: 4px; margin-bottom: 2px;">
                                            <span>📈 Metode Aktif: Trend Penjualan Cerdas (WMA 3 Bulan + PO Jalan)</span>
                                        </div>
                                        <div>
                                            <strong>Alur Perhitungan:</strong> Sistem menganalisa laju penjualan 3 bulan dengan pembobotan tren terkini (3:2:1) untuk memproyeksikan kebutuhan selama <strong>Cover Stok {{ $cycleDesc }} + Lead Time {{ $cycleLead }} Hari</strong>, lalu dikurangi sisa stok fisik saat ini dan PO yang sedang jalan.
                                        </div>
                                    </div>
                                @else
                                    <div style="margin-top: 0.35rem; font-size: 0.72rem; color: #64748b; line-height: 1.4;" class="dark:text-gray-400">
                                        <span style="font-weight: 600; color: #475569;" class="dark:text-gray-300">💡 Alur Saran Order:</span>
                                        Gunakan tombol <strong style="color: #2563eb;">Saran Order</strong> untuk mengisi otomatis:
                                        <span style="display: inline-block; margin-left: 3px;">• <strong>Min/Max</strong>: Order saat stok di bawah ambang siklus (Min + Laju Penjualan Siklus) untuk mengisi hingga batas Max.</span>
                                        <span style="display: inline-block; margin-left: 3px;">• <strong>Trend Cerdas (WMA)</strong>: Mengisi kebutuhan riil tren penjualan 3 bulan dikurangi stok fisik &amp; PO jalan.</span>
                                    </div>
                                @endif
                            </td>
                        </tr>
                    @endif
                </table>
            </div>

        </div>
    </div>

    <!-- Barcode Scanner Input -->
    <div style="padding: 1rem; border-bottom: 1px solid #e5e7eb; display: flex; align-items: center; gap: 1rem;" class="bg-white dark:bg-gray-900 dark:border-gray-800">
        <div style="font-weight: 600; white-space: nowrap; color: #374151;" class="dark:text-gray-300">Cari / Scan Produk</div>
        <div style="flex: 1; position: relative;"
             x-data="{ 
                highlightedIndex: -1,
                updateHighlight() {
                    let items = document.querySelectorAll('.search-result-item');
                    items.forEach((item, idx) => {
                        if (idx === this.highlightedIndex) {
                            item.classList.add('highlighted-item');
                        } else {
                            item.classList.remove('highlighted-item');
                        }
                    });
                },
                moveDown() {
                    let items = document.querySelectorAll('.search-result-item');
                    let max = items.length - 1;
                    if (this.highlightedIndex < max) {
                        this.highlightedIndex++;
                        this.updateHighlight();
                        this.scrollToHighlighted();
                    }
                },
                moveUp() {
                    if (this.highlightedIndex > 0) {
                        this.highlightedIndex--;
                        this.updateHighlight();
                        this.scrollToHighlighted();
                    }
                },
                scrollToHighlighted() {
                    this.$nextTick(() => {
                        let items = document.querySelectorAll('.search-result-item');
                        if (items[this.highlightedIndex]) {
                            items[this.highlightedIndex].scrollIntoView({ block: 'nearest' });
                        }
                    });
                },
                selectCurrent() {
                    if (this.highlightedIndex >= 0) {
                        let items = document.querySelectorAll('.search-result-item');
                        if (items[this.highlightedIndex]) {
                            items[this.highlightedIndex].click();
                        }
                    } else {
                        @this.call('searchProduct');
                    }
                    this.highlightedIndex = -1;
                }
             }">
            @php
                $isSearchDisabled = empty($branch_id);
                $searchDisabledReason = 'Pilih Lokasi Cabang terlebih dahulu.';
            @endphp
            <input onfocus="this.select()" type="text" id="search-input" class="pos-input" style="font-size: 1rem; padding: 0.5rem 1rem; {{ $isSearchDisabled ? 'background-color: #f3f4f6; cursor: not-allowed;' : '' }}"
                   placeholder="{{ $isSearchDisabled ? $searchDisabledReason : 'Mulai ketik nama produk, SKU, atau scan barcode... lalu tekan Enter' }}"
                   {{ $isSearchDisabled ? 'disabled' : '' }}
                   wire:model.live.debounce.150ms="searchQuery"
                   @input="highlightedIndex = -1; $nextTick(() => updateHighlight())"
                   @keydown.arrow-down.prevent="moveDown()"
                   @keydown.arrow-up.prevent="moveUp()"
                   @keydown.enter.prevent="selectCurrent()"
                   @keydown.escape="$wire.set('searchQuery', '')"
                   autofocus>

            <!-- Interactive Search Dropdown -->
            @if(count($searchResults) > 0)
            <div style="position: absolute; left: 0; right: 0; top: 100%; z-index: 100;  border-radius: 0.375rem; box-shadow: 0 10px 15px -3px rgba(0, 0, 0, 0.1); margin-top: 0.25rem; max-height: 300px; overflow-y: auto;" class="pos-dropdown-bg border border-gray-200 dark:border-gray-700">
                @foreach($searchResults as $index => $result)
                <div wire:click="selectProduct('{{ $result->id }}')" 
                     class="search-result-item hover:bg-blue-50 dark:hover:bg-gray-700 dark:border-gray-700"
                     style="padding: 0.75rem; cursor: pointer; border-bottom: 1px solid #f9fafb; display: flex; justify-content: space-between; align-items: center;">
                    <div>
                        <div style="font-weight: 700; color: #1f2937;" class="dark:text-gray-200">{{ $result->sku }}</div>
                        <div style="font-size: 0.75rem; color: #6b7280;" class="dark:text-gray-400">{{ $result->name }}</div>
                    </div>
                    <div style="font-weight: 600; color: #3b82f6;">Rp {{ number_format($result->cost_price_tax > 0 ? $result->cost_price_tax : $result->cost_price, 0) }}</div>
                </div>
                @endforeach
            </div>
            @endif
        </div>
        <div x-data="{ open: false }" style="position: relative;">
            <button @click="open = !open" class="pos-input bg-white dark:bg-gray-800" style="display: flex; align-items: center; gap: 0.5rem; cursor: pointer;">
                <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" fill="currentColor" viewBox="0 0 16 16"><path d="M1 2a1 1 0 0 1 1-1h2a1 1 0 0 1 1 1v2a1 1 0 0 1-1 1H2a1 1 0 0 1-1-1V2zm5 0a1 1 0 0 1 1-1h2a1 1 0 0 1 1 1v2a1 1 0 0 1-1 1H7a1 1 0 0 1-1-1V2zm5 0a1 1 0 0 1 1-1h2a1 1 0 0 1 1 1v2a1 1 0 0 1-1 1h-2a1 1 0 0 1-1-1V2zM1 7a1 1 0 0 1 1-1h2a1 1 0 0 1 1 1v2a1 1 0 0 1-1 1H2a1 1 0 0 1-1-1V7zm5 0a1 1 0 0 1 1-1h2a1 1 0 0 1 1 1v2a1 1 0 0 1-1 1H7a1 1 0 0 1-1-1V7zm5 0a1 1 0 0 1 1-1h2a1 1 0 0 1 1 1v2a1 1 0 0 1-1 1h-2a1 1 0 0 1-1-1V7zM1 12a1 1 0 0 1 1-1h2a1 1 0 0 1 1 1v2a1 1 0 0 1-1 1H2a1 1 0 0 1-1-1v-2zm5 0a1 1 0 0 1 1-1h2a1 1 0 0 1 1 1v2a1 1 0 0 1-1 1H7a1 1 0 0 1-1-1v-2zm5 0a1 1 0 0 1 1-1h2a1 1 0 0 1 1 1v2a1 1 0 0 1-1 1h-2a1 1 0 0 1-1-1v-2z"/></svg>
                Pilih Kolom
            </button>
            <div x-show="open" @click.away="open = false" style="position: absolute; right: 0; top: 100%; z-index: 50; border: 1px solid #e5e7eb; border-radius: 0.5rem; padding: 0.5rem; width: 12rem; box-shadow: 0 10px 15px -3px rgba(0, 0, 0, 0.1);" class="pos-dropdown-bg border border-gray-200 dark:border-gray-700">
                @foreach(['sku' => 'SKU', 'barcode' => 'Barcode', 'name' => 'Nama Produk', 'avg_bln' => 'Sales 30 HR', 'avg_minggu' => 'Sales 7 HR', 'stock' => 'Stok', 'last_return' => 'Retur Terakhir', 'min_qty' => 'Min Qty', 'max_qty' => 'Max Qty', 'qty_saran' => 'Qty Saran', 'qty' => 'Qty Pesan', 'unit_cost' => 'Harga Satuan', 'discount_1' => 'Dis1', 'discount_2' => 'Dis2', 'discount_3' => 'Dis3'] as $key => $label)
                    <label class="flex items-center gap-2 p-1 hover:bg-gray-50 dark:hover:bg-gray-700 cursor-pointer rounded">
                        <input type="checkbox" wire:model.live="visibleColumns" value="{{ $key }}" class="rounded text-blue-600">
                        <span class="text-xs">{{ $label }}</span>
                    </label>
                @endforeach
            </div>
        </div>
    </div>

    @if($readOnly && !empty($purchaseOrder?->revision_summary['is_revision']))
        @php
            $deletedRevItems = $purchaseOrder->revision_summary['deleted_items'] ?? [];
            $revisedItemCount = collect($cart)->filter(fn ($ci) => !empty($ci['revision_status']))->count();
        @endphp
        <div style="padding: 0.65rem 1rem; background-color: #eff6ff; border-bottom: 1.5px solid #3b82f6; color: #1e3a8a; font-size: 0.8rem;">
            <div style="font-weight: 800; color: #1d4ed8;">
                🔄 PO Hasil Revisi — {{ $revisedItemCount }} item ditandai berubah{{ !empty($deletedRevItems) ? ', ' . count($deletedRevItems) . ' item dihapus' : '' }}
            </div>
            @if(!empty($deletedRevItems))
                <div style="margin-top: 0.25rem; font-size: 0.76rem;">
                    <strong>🗑️ Dihapus saat revisi:</strong>
                    @foreach($deletedRevItems as $di)
                        <span style="display: inline-block; margin-right: 0.75rem;">
                            • {{ $di['product_name'] ?? 'Produk' }} (Qty: {{ rtrim(rtrim(number_format((float)($di['qty'] ?? 0), 2, '.', ''), '0'), '.') ?: '0' }}){{ !empty($di['was_flagged']) ? ' [Ex-Ditolak]' : '' }}
                        </span>
                    @endforeach
                </div>
            @endif
        </div>
    @endif

    <!-- Data Grid -->
    <div style="flex: 1; overflow-y: auto;" class="bg-white dark:bg-gray-900">
        <table style="width: 100%; border-collapse: collapse; text-align: left;">
            <thead style="position: sticky; top: 0; z-index: 10; box-shadow: 0 1px 2px 0 rgba(0, 0, 0, 0.05);">
                <tr>
                    <th class="pos-grid-th" style="width: 2.5rem; text-align: center;">No</th>
                    @if(in_array('sku', $visibleColumns)) <th class="pos-grid-th" style="width: 8.5rem;">SKU</th> @endif
                    @if(in_array('barcode', $visibleColumns)) <th class="pos-grid-th" style="width: 9.5rem;">Barcode</th> @endif
                    @if(in_array('name', $visibleColumns)) <th class="pos-grid-th" style="min-width: 20rem; width: 32%;">Nama Produk</th> @endif
                    @if(in_array('avg_bln', $visibleColumns)) <th class="pos-grid-th" style="width: 5rem; text-align: right;">Sales 30 HR</th> @endif
                    @if(in_array('avg_minggu', $visibleColumns)) <th class="pos-grid-th" style="width: 5rem; text-align: right;">Sales 7 HR</th> @endif
                    @if(in_array('stock', $visibleColumns)) <th class="pos-grid-th" style="width: 4.5rem; text-align: right;">Stok</th> @endif
                    @if(in_array('last_return', $visibleColumns)) <th class="pos-grid-th" style="width: 8rem; text-align: right;" title="Transaksi Retur Pembelian & Koreksi Retur (90 Hari Terakhir)">Retur Terakhir</th> @endif
                    @if(in_array('min_qty', $visibleColumns)) <th class="pos-grid-th" style="width: 4rem; text-align: right;">Min</th> @endif
                    @if(in_array('max_qty', $visibleColumns)) <th class="pos-grid-th" style="width: 4rem; text-align: right;">Max</th> @endif
                    @if(in_array('qty_saran', $visibleColumns)) <th class="pos-grid-th" style="width: 5rem; text-align: right; background-color: #e0f2fe; color: #0369a1;">Qty Saran</th> @endif
                    @if(in_array('qty', $visibleColumns)) <th class="pos-grid-th" style="width: 5.5rem; text-align: right;">Qty Pesan</th> @endif
                    @if(in_array('unit_cost', $visibleColumns)) <th class="pos-grid-th" style="width: 11rem; min-width: 11rem; text-align: right;">Harga Satuan</th> @endif
                    @if(in_array('discount_1', $visibleColumns)) <th class="pos-grid-th" style="width: 4.5rem; text-align: right;">Dis1 (%)</th> @endif
                    @if(in_array('discount_2', $visibleColumns)) <th class="pos-grid-th" style="width: 4.5rem; text-align: right;">Dis2 (%)</th> @endif
                    @if(in_array('discount_3', $visibleColumns)) <th class="pos-grid-th" style="width: 4.5rem; text-align: right;">Dis3 (%)</th> @endif
                    <th class="pos-grid-th" style="width: 11rem; min-width: 11rem; text-align: right;">Total</th>
                    <th class="pos-grid-th" style="width: 2.5rem; text-align: center;"></th>
                </tr>
            </thead>
            <tbody @keydown="handleGridNav($event)">
                @forelse($cart as $index => $item)
                    <tr style="{{ !empty($item['is_flagged_rejected']) ? 'background-color: #fee2e2; border-left: 4px solid #dc2626;' : '' }}" class="{{ !empty($item['is_flagged_rejected']) ? 'dark:bg-red-950/40' : '' }}">
                        <td class="pos-grid-td" style="text-align: center;">{{ $loop->iteration }}</td>
                        @if(in_array('sku', $visibleColumns)) <td class="pos-grid-td">{{ $item['sku'] }}</td> @endif
                        @if(in_array('barcode', $visibleColumns)) <td class="pos-grid-td">{{ $item['barcode'] }}</td> @endif
                        @if(in_array('name', $visibleColumns)) 
                            <td class="pos-grid-td" style="font-weight: 500; min-width: 20rem;">
                                <div style="display: flex; align-items: flex-start; justify-content: space-between; gap: 0.45rem;">
                                    <div style="white-space: normal; word-break: break-word; line-height: 1.35; flex: 1;">
                                        {{ $item['name'] }}
                                    </div>
                                    <button type="button"
                                            wire:click="openStockCardModal('{{ $item['product_id'] }}', @js($item['name']))"
                                            style="flex-shrink: 0; cursor: pointer; display: inline-flex; align-items: center; gap: 0.25rem; font-size: 0.68rem; font-weight: 600; padding: 0.15rem 0.45rem; border-radius: 0.375rem; background-color: #eff6ff; color: #1d4ed8; border: 1px solid #bfdbfe; transition: all 0.15s; white-space: nowrap;"
                                            onmouseover="this.style.backgroundColor='#2563eb'; this.style.color='#ffffff';"
                                            onmouseout="this.style.backgroundColor='#eff6ff'; this.style.color='#1d4ed8';"
                                            title="Lihat mutasi keluar-masuk Kartu Stok produk ini di cabang terpilih">
                                        <svg xmlns="http://www.w3.org/2000/svg" width="11" height="11" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.2"><path stroke-linecap="round" stroke-linejoin="round" d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"/></svg>
                                        Kartu Stok
                                    </button>
                                </div>

                                {{-- Approver Flagged Reject Badge --}}
                                @if(!empty($item['is_flagged_rejected']))
                                    <div style="margin-top: 0.3rem;">
                                        <span style="display: inline-flex; align-items: center; gap: 0.3rem; font-size: 0.72rem; font-weight: 800; padding: 0.18rem 0.55rem; border-radius: 0.375rem; background-color: #fee2e2; color: #991b1b; border: 1px solid #fca5a5;">
                                            ⚠️ Ditandai Approver{{ !empty($item['approver_reject_note']) ? ': ' . $item['approver_reject_note'] : '' }}
                                        </span>
                                    </div>
                                @elseif(!empty($item['revision_status']))
                                    <div style="margin-top: 0.3rem;">
                                        @php
                                            $rev = $item['revision_status'];
                                            $revBg = $rev === 'revised_rejected' ? '#dbeafe' : ($rev === 'added' ? '#dcfce7' : '#fef3c7');
                                            $revColor = $rev === 'revised_rejected' ? '#1e40af' : ($rev === 'added' ? '#166534' : '#92400e');
                                            $revBorder = $rev === 'revised_rejected' ? '#93c5fd' : ($rev === 'added' ? '#86efac' : '#fcd34d');
                                            $prevQ = rtrim(rtrim(number_format((float)($item['previous_qty'] ?? 0), 2, '.', ''), '0'), '.');
                                            $currQ = rtrim(rtrim(number_format((float)($item['quantity_ordered'] ?? 0), 2, '.', ''), '0'), '.');
                                        @endphp
                                        <span style="display: inline-flex; align-items: center; gap: 0.3rem; font-size: 0.72rem; font-weight: 800; padding: 0.18rem 0.55rem; border-radius: 0.375rem; background-color: {{ $revBg }}; color: {{ $revColor }}; border: 1px solid {{ $revBorder }};">
                                            @if($rev === 'revised_rejected')
                                                ✏️ Direvisi (Ex-Ditolak): Qty {{ $prevQ ?: '0' }} → {{ $currQ ?: '0' }}
                                            @elseif($rev === 'added')
                                                ➕ Ditambahkan saat Revisi
                                            @else
                                                🔄 Diubah saat Revisi: Qty {{ $prevQ ?: '0' }} → {{ $currQ ?: '0' }}
                                            @endif
                                        </span>
                                        @if(!empty($item['previous_reject_note']))
                                            <span style="font-size: 0.7rem; color: #991b1b; margin-left: 0.25rem; font-weight: 600;">
                                                (Alasan tolak sebelumnya: "{{ $item['previous_reject_note'] }}")
                                            </span>
                                        @endif
                                    </div>
                                @endif

                                {{-- Promo Supplier Badge --}}
                                @if(!empty($item['promo_note']))
                                    <div style="margin-top: 0.25rem;">
                                        <span style="display: inline-flex; align-items: center; gap: 0.3rem; font-size: 0.72rem; font-weight: 700; padding: 0.15rem 0.5rem; border-radius: 0.375rem; background-color: #dcfce7; color: #166534; border: 1px solid #bbf7d0;"
                                              title="Promo On-Faktur dari Supplier">
                                            <svg xmlns="http://www.w3.org/2000/svg" width="12" height="12" fill="currentColor" viewBox="0 0 16 16"><path d="M2 2a1 1 0 0 1 1-1h4.586a1 1 0 0 1 .707.293l7 7a1 1 0 0 1 0 1.414l-4.586 4.586a1 1 0 0 1-1.414 0l-7-7A1 1 0 0 1 2 6.586V2zm3.5 4a1.5 1.5 0 1 0 0-3 1.5 1.5 0 0 0 0 3z"/></svg>
                                            Promo: {{ $item['promo_note'] }}
                                        </span>
                                    </div>
                                @endif
                                
                                {{-- Smart Badge 1: Habis via Retur --}}
                                @if(!empty($item['is_empty_due_to_return']))
                                    <div style="margin-top: 0.35rem; display: flex; align-items: center; gap: 0.4rem; flex-wrap: wrap;">
                                        <span style="display: inline-flex; align-items: center; gap: 0.25rem; font-size: 0.7rem; font-weight: 600; padding: 0.15rem 0.5rem; border-radius: 0.375rem; background-color: #ffe4e6; color: #9f1239; border: 1px solid #fecdd3;"
                                              title="Stok kosong karena diretur {{ $item['last_return']['qty'] ?? 0 }} pcs ({{ $item['last_return']['days_ago'] ?? 0 }} hari lalu), belum ada barang masuk lagi, dan penjualan 90 hari sangat kecil ({{ (int)($item['sales_90d'] ?? 0) }} pcs). Disarankan discontinue.">
                                            <svg xmlns="http://www.w3.org/2000/svg" width="12" height="12" fill="currentColor" viewBox="0 0 16 16"><path d="M8.982 1.566a1.13 1.13 0 0 0-1.96 0L.165 13.233c-.457.778.091 1.767.98 1.767h13.713c.889 0 1.438-.99.98-1.767L8.982 1.566zM8 5c.535 0 .954.462.9.995l-.35 3.507a.552.552 0 0 1-1.1 0L7.1 5.995A.905.905 0 0 1 8 5zm.002 6a1 1 0 1 1 0 2 1 1 0 0 1 0-2z"/></svg>
                                            Habis via Retur ({{ $item['last_return']['days_ago'] ?? 0 }} hr lalu) — Disarankan Discontinue
                                        </span>
                                        <button type="button" 
                                                wire:click="discontinueBranchProduct('{{ $item['product_id'] }}')"
                                                wire:confirm="Yakin ingin mendiscontinue produk ini khusus di cabang ini? Produk akan dinonaktifkan di cabang ini dan tidak muncul lagi di saran order."
                                                style="cursor: pointer; font-size: 0.68rem; font-weight: 600; padding: 0.15rem 0.45rem; border-radius: 0.25rem; background-color: #fee2e2; color: #b91c1c; border: 1px solid #fca5a5; transition: background 0.15s;"
                                                onmouseover="this.style.backgroundColor='#dc2626'; this.style.color='#ffffff';"
                                                onmouseout="this.style.backgroundColor='#fee2e2'; this.style.color='#b91c1c';"
                                                title="Klik untuk menonaktifkan produk ini khusus di cabang ini">
                                            Discontinue Cabang
                                        </button>
                                    </div>
                                @elseif(!empty($item['is_oos_with_history']))
                                    {{-- Smart Badge 3: Pasokan Sempat Kosong / OOS with history --}}
                                    <div style="margin-top: 0.35rem; display: flex; align-items: center; gap: 0.4rem; flex-wrap: wrap;">
                                        <span style="display: inline-flex; align-items: center; gap: 0.25rem; font-size: 0.7rem; font-weight: 600; padding: 0.15rem 0.5rem; border-radius: 0.375rem; background-color: #eff6ff; color: #1e40af; border: 1px solid #bfdbfe;"
                                              title="Stok menipis/kosong karena pasokan macet. Penjualan 30 hari = 0, namun riwayat penjualan 90 hari tercatat {{ (int)$item['sales_90d'] }} pcs (rata-rata ~{{ $item['avg_sales_active'] }} pcs/bln saat aktif). Aman untuk diorder.">
                                            📦 Pasokan Menipis/Kosong (Riwayat 90 HR: {{ (int)$item['sales_90d'] }} pcs)
                                        </span>
                                    </div>
                                @elseif(!empty($item['is_slow_moving_alert']))
                                    {{-- Smart Badge 2: Slow Moving / Kosong Lama --}}
                                    @php
                                        $isOutOfStockLong = ((float)($item['stock'] ?? 0) <= 0) && !empty($item['last_sale_date']);
                                        $sales180 = (int)($item['sales_180d'] ?? 0);
                                        $sales90 = (int)($item['sales_90d'] ?? 0);
                                    @endphp
                                    <div style="margin-top: 0.35rem; display: flex; align-items: center; gap: 0.4rem; flex-wrap: wrap;">
                                        @if($isOutOfStockLong)
                                            <span style="display: inline-flex; align-items: center; gap: 0.25rem; font-size: 0.7rem; font-weight: 600; padding: 0.15rem 0.5rem; border-radius: 0.375rem; background-color: #fef3c7; color: #92400e; border: 1px solid #fde68a;"
                                                  title="Stok habis sejak penjualan terakhir {{ $item['last_sale_date'] }} ({{ $item['days_since_last_sale'] }} hari lalu). Penjualan 90 hari: {{ $sales90 }} pcs, 6 bulan terakhir: {{ $sales180 }} pcs. Cek Kartu Stok untuk memastikan apakah layak order ulang.">
                                                <svg xmlns="http://www.w3.org/2000/svg" width="12" height="12" fill="currentColor" viewBox="0 0 16 16"><path d="M8 15A7 7 0 1 1 8 1a7 7 0 0 1 0 14zm0 1A8 8 0 1 0 8 0a8 8 0 0 0 0 16z"/><path d="m8.93 6.588-2.29.287-.082.38.45.083c.294.07.352.176.288.469l-.738 3.468c-.194.897.105 1.319.808 1.319.545 0 1.178-.252 1.465-.598l.088-.416c-.2.176-.492.246-.686.246-.275 0-.375-.193-.304-.533L8.93 6.588zM9 4.5a1 1 0 1 1-2 0 1 1 0 0 1 2 0z"/></svg>
                                                Kosong sejak {{ $item['last_sale_date'] }} ({{ $item['days_since_last_sale'] }} hr lalu) &bull; 90hr: {{ $sales90 }} &bull; 6 Bln: {{ $sales180 }} pcs
                                            </span>
                                        @else
                                            <span style="display: inline-flex; align-items: center; gap: 0.25rem; font-size: 0.7rem; font-weight: 600; padding: 0.15rem 0.5rem; border-radius: 0.375rem; background-color: #fef3c7; color: #92400e; border: 1px solid #fde68a;"
                                                  title="Produk slow-moving: Penjualan 30 hari {{ $item['avg_bln'] }} pcs, 90 hari {{ $sales90 }} pcs, 6 bulan {{ $sales180 }} pcs. Sisa stok {{ $item['stock'] }} pcs.">
                                                <svg xmlns="http://www.w3.org/2000/svg" width="12" height="12" fill="currentColor" viewBox="0 0 16 16"><path d="M8 15A7 7 0 1 1 8 1a7 7 0 0 1 0 14zm0 1A8 8 0 1 0 8 0a8 8 0 0 0 0 16z"/><path d="m8.93 6.588-2.29.287-.082.38.45.083c.294.07.352.176.288.469l-.738 3.468c-.194.897.105 1.319.808 1.319.545 0 1.178-.252 1.465-.598l.088-.416c-.2.176-.492.246-.686.246-.275 0-.375-.193-.304-.533L8.93 6.588zM9 4.5a1 1 0 1 1-2 0 1 1 0 0 1 2 0z"/></svg>
                                                @if(!empty($item['last_sale_date']))
                                                    Slow Moving (90hr: {{ $sales90 }} &bull; 6 Bln: {{ $sales180 }} pcs &bull; Jual terakhir: {{ $item['last_sale_date'] }})
                                                @elseif($item['avg_bln'] <= 0)
                                                    Slow Moving (Sales 90 HR: {{ $sales90 }} pcs &bull; 6 Bln: {{ $sales180 }} pcs) — Disarankan Tinjau Ulang
                                                @else
                                                    Slow Moving ({{ !empty($item['is_sales_from_history']) ? 'Histori' : 'Sales' }} 30 HR: {{ $item['avg_bln'] }} pcs &bull; 6 Bln: {{ $sales180 }} pcs) — Disarankan Tinjau Ulang
                                                @endif
                                            </span>
                                        @endif
                                        @if(!$readOnly)
                                            <button type="button" 
                                                    wire:click="updateRow({{ $index }}, 'qty', 0)"
                                                    style="cursor: pointer; font-size: 0.68rem; font-weight: 600; padding: 0.15rem 0.45rem; border-radius: 0.25rem; background-color: #fffbeb; color: #b45309; border: 1px solid #fcd34d; transition: background 0.15s;"
                                                    onmouseover="this.style.backgroundColor='#d97706'; this.style.color='#ffffff';"
                                                    onmouseout="this.style.backgroundColor='#fffbeb'; this.style.color='#b45309';"
                                                    title="Klik untuk mengubah Qty Pesan menjadi 0">
                                                Set Qty 0
                                            </button>
                                        @endif
                                    </div>
                                @endif
                            </td> 
                        @endif
                        @if(in_array('avg_bln', $visibleColumns)) 
                            <td class="pos-grid-td" style="text-align: right; color: #8b5cf6;">
                                <div>{{ $item['avg_bln'] ?? 0 }}</div>
                                @if(!empty($item['is_sales_from_history']) && (float)($item['avg_bln'] ?? 0) > 0)
                                    <div style="margin-top: 1px;">
                                        @if(($item['sales_source_type'] ?? '') === 'blended')
                                            <span style="display: inline-block; font-size: 0.58rem; font-weight: 700; padding: 1px 4px; border-radius: 3px; background-color: #e0f2fe; color: #0369a1; border: 1px solid #bae6fd; white-space: nowrap;"
                                                  title="Transisi migrasi: {{ $item['live_days'] ?? 1 }} hari kasir baru ({{ $item['live_sales_qty'] ?? 0 }} pcs) + sisa {{ max(0, 30 - ($item['live_days'] ?? 1)) }} hari histori Excel ({{ $item['hist_sales_qty'] ?? 0 }} pcs)">
                                                Transisi
                                            </span>
                                        @else
                                            <span style="display: inline-block; font-size: 0.58rem; font-weight: 700; padding: 1px 4px; border-radius: 3px; background-color: #ede9fe; color: #6d28d9; border: 1px solid #ddd6fe; white-space: nowrap;"
                                                  title="Rata-rata penjualan diambil dari histori import aplikasi lama">
                                                Histori
                                            </span>
                                        @endif
                                    </div>
                                @elseif(!empty($item['is_oos_with_history']))
                                    <div style="margin-top: 2px;">
                                        <span style="display: inline-block; font-size: 0.62rem; font-weight: 700; padding: 1px 4px; border-radius: 4px; background-color: #eff6ff; color: #1d4ed8; border: 1px solid #bfdbfe; white-space: nowrap;"
                                              title="Pasokan sempat kosong. Total jual 90 hari: {{ (int)$item['sales_90d'] }} pcs (~{{ $item['avg_sales_active'] }} pcs/bln)">
                                            90hr: {{ (int)$item['sales_90d'] }}
                                        </span>
                                    </div>
                                @endif
                            </td> 
                        @endif
                        @if(in_array('avg_minggu', $visibleColumns)) <td class="pos-grid-td" style="text-align: right; color: #a855f7;">{{ $item['avg_minggu'] }}</td> @endif
                        @if(in_array('stock', $visibleColumns)) 
                            <td class="pos-grid-td" style="text-align: right; color: #6b7280; vertical-align: top;">
                                <div>{{ $item['stock'] }}</div>
                                @if(!empty($item['damaged_stock']) && (float)$item['damaged_stock'] > 0)
                                    <div style="margin-top: 1px;">
                                        <span style="display: inline-block; font-size: 0.58rem; color: #dc2626; background: #fee2e2; border: 1px solid #fecaca; padding: 0px 4px; border-radius: 3px; font-weight: 700; white-space: nowrap;"
                                              title="Ada barang rusak di Karantina BS: {{ (int)$item['damaged_stock'] }} pcs (Total Fisik Toko: {{ (int)$item['physical_stock'] }} pcs)">
                                            BS: {{ (int)$item['damaged_stock'] }}
                                        </span>
                                    </div>
                                @endif
                            </td> 
                        @endif
                        @if(in_array('last_return', $visibleColumns))
                            <td class="pos-grid-td" style="text-align: right;">
                                @if(!empty($item['last_return']))
                                    <div title="No Dok: {{ $item['last_return']['doc_number'] }}&#10;Tipe: {{ $item['last_return']['type_label'] }}&#10;Tgl: {{ $item['last_return']['date_formatted'] }}&#10;Alasan: {{ $item['last_return']['reason'] }}"
                                         style="cursor: help; line-height: 1.2;">
                                        <span style="font-weight: 700; color: #e11d48;">{{ number_format($item['last_return']['qty'], 0) }} pcs</span>
                                        <div style="font-size: 0.7rem; color: #6b7280;">({{ $item['last_return']['days_ago'] == 0 ? 'hari ini' : $item['last_return']['days_ago'] . ' hr lalu' }})</div>
                                    </div>
                                @else
                                    <span style="color: #9ca3af;">-</span>
                                @endif
                            </td>
                        @endif
                        @if(in_array('min_qty', $visibleColumns)) <td class="pos-grid-td" style="text-align: right; color: #ef4444;">{{ $item['min_qty'] }}</td> @endif
                        @if(in_array('max_qty', $visibleColumns)) <td class="pos-grid-td" style="text-align: right; color: #10b981;">{{ $item['max_qty'] }}</td> @endif
                        @if(in_array('qty_saran', $visibleColumns)) 
                            <td class="pos-grid-td" style="text-align: right; font-weight: bold; color: #0284c7; background-color: {{ !empty($item['is_flagged_rejected']) ? '#fecaca' : '#f0f9ff' }}; vertical-align: top;">
                                <div>{{ $item['qty_saran'] }}</div>
                                @if(!empty($item['saran_reason']))
                                    <div style="font-size: 0.62rem; font-weight: 500; color: #475569; margin-top: 2px; line-height: 1.25; white-space: normal; max-width: 145px; margin-left: auto;">
                                        {{ $item['saran_reason'] }}
                                    </div>
                                @endif
                                @if(!empty($item['carton_text']) && (float)($item['qty_saran'] ?? 0) > 0)
                                    <div style="margin-top: 2px;">
                                        <button type="button" 
                                                wire:click="applyCartonRounding({{ $index }})"
                                                class="hover:opacity-80 active:scale-95 transition-all"
                                                style="cursor: pointer; display: inline-flex; align-items: center; gap: 2px; font-size: 0.6rem; font-weight: 700; padding: 1px 5px; border-radius: 4px; background-color: #ecfdf5; color: #047857; border: 1px solid #a7f3d0; white-space: nowrap;"
                                                title="Klik untuk membulatkan Qty Pesan ke kelipatan dus (isi {{ $item['carton_size'] ?? '-' }} pcs/dus)">
                                            <span>📦</span> <span>{{ $item['carton_text'] }}</span>
                                        </button>
                                    </div>
                                @endif
                                @if(!empty($item['on_order_qty']) && (float)$item['on_order_qty'] > 0)
                                    <div style="margin-top: 2px;">
                                        <span style="display: inline-block; font-size: 0.58rem; font-weight: 600; padding: 1px 4px; border-radius: 4px; background-color: #fef3c7; color: #92400e; border: 1px solid #fde68a; white-space: nowrap;"
                                              title="Ada PO aktif yang sedang berjalan/belum diterima: {{ (int)$item['on_order_qty'] }} pcs">
                                            🚚 PO Jalan: {{ (int)$item['on_order_qty'] }}
                                        </span>
                                    </div>
                                @endif
                            </td> 
                        @endif
                        @if(in_array('qty', $visibleColumns))
                        @php
                            $rowQty = (float) ($item['qty'] ?? 0);
                            $rowSaran = (float) ($item['qty_saran'] ?? 0);
                            $rowAvgBln = (float) ($item['avg_bln'] ?? 0);
                            $rowSales90 = (float) ($item['sales_90d'] ?? 0);
                            $rowStock = (float) ($item['stock'] ?? 0);
                            $avg90Monthly = $rowSales90 > 0 ? round($rowSales90 / 3, 2) : 0;
                            // Jika stok kosong/OOS atau laju 30 hari jauh di bawah rata-rata 90 hari,
                            // gunakan rata-rata 90 hari agar estimasi tidak terdistorsi oleh stockout.
                            $isStockoutSkewed = ($rowStock <= 0 || !empty($item['is_oos_with_history']) || ($rowAvgBln > 0 && $avg90Monthly >= ($rowAvgBln * 2)))
                                && $avg90Monthly > $rowAvgBln;
                            $effMonthly = $rowAvgBln > 0
                                ? ($isStockoutSkewed ? $avg90Monthly : $rowAvgBln)
                                : $avg90Monthly;
                            $estDays = ($rowQty > 0 && $effMonthly > 0) ? (int) round(($rowQty / $effMonthly) * 30) : null;
                            $effMonthlyDisplay = round($effMonthly, 1);
                        @endphp
                        <td class="pos-grid-td" style="padding: 0.25rem; vertical-align: top; min-width: 8.5rem;">
                            <input onfocus="this.select()" type="number" id="qty-{{ $index }}" class="pos-input pos-grid-input" style="text-align: right; {{ $rowQty > $rowSaran ? 'border-color: #f59e0b; background-color: #fffbeb;' : '' }}" 
                                   wire:model.lazy="cart.{{ $index }}.qty"
                                   wire:change="recalculateRow({{ $index }})">
                            @if($rowQty > 0)
                                <div style="margin-top: 3px; text-align: right; line-height: 1.3;">
                                    @if($effMonthly <= 0 && $rowSales90 <= 0)
                                        <span style="display: inline-block; font-size: 0.62rem; font-weight: 700; padding: 1px 5px; border-radius: 4px; background-color: #fee2e2; color: #991b1b; white-space: nowrap;"
                                              title="Tidak ada penjualan dalam 90 hari terakhir">
                                            ⛔ Belum laku 90 hr
                                        </span>
                                    @elseif($estDays !== null && $estDays > 60)
                                        <span style="display: inline-block; font-size: 0.62rem; font-weight: 700; padding: 1px 5px; border-radius: 4px; background-color: #fee2e2; color: #991b1b; white-space: nowrap;"
                                              title="Estimasi stok ini habis dalam ~{{ $estDays }} hari ({{ round($estDays / 30, 1) }} bln) berdasarkan laju {{ $effMonthlyDisplay }} pcs/bln (30hr: {{ (int)$rowAvgBln }}, 90hr: {{ (int)$rowSales90 }})">
                                            ⏳ Habis ~{{ $estDays }} hari ({{ round($estDays / 30, 1) }} bln)
                                        </span>
                                    @elseif($estDays !== null)
                                        <span style="display: inline-block; font-size: 0.62rem; font-weight: 600; color: #059669; white-space: nowrap;"
                                              title="Estimasi stok habis dalam ~{{ $estDays }} hari berdasarkan laju {{ $effMonthlyDisplay }} pcs/bln (30hr: {{ (int)$rowAvgBln }}, 90hr: {{ (int)$rowSales90 }})">
                                            ⏱️ Habis ~{{ $estDays }} hari
                                        </span>
                                    @endif
                                    @if($rowQty > $rowSaran)
                                        <div style="font-size: 0.62rem; font-weight: 700; color: #dc2626; white-space: nowrap; margin-top: 1px;">
                                            Melebihi saran (+{{ $rowQty - $rowSaran }})
                                        </div>
                                    @endif
                                </div>
                            @endif
                        </td>
                        @endif
                        @if(in_array('unit_cost', $visibleColumns))
                        <td class="pos-grid-td" style="padding: 0.25rem; min-width: 11rem;">
                            <div x-data="{ raw: @entangle('cart.' . $index . '.unit_cost'), focused: false, get display() { if (this.focused) return this.raw; let rawStr = (this.raw || 0).toString(); let num = parseFloat(rawStr.replace(/,/g, '')); return isNaN(num) ? '' : num.toLocaleString('en-US', {minimumFractionDigits: 2, maximumFractionDigits: 2}); }, set display(val) { this.raw = (val || '').toString().replace(/,/g, ''); $wire.recalculateRow({{ $index }}); } }">
                                <input type="text" x-model.lazy="display" @focus="focused = true; $nextTick(() => $el.select())" @blur="focused = false" id="cost-{{ $index }}" class="pos-input pos-grid-input" style="text-align: right;">
                            </div>
                        </td>
                        @endif
                        @if(in_array('discount_1', $visibleColumns))
                        <td class="pos-grid-td" style="padding: 0.25rem;">
                            <input onfocus="this.select()" type="number" id="dis1-{{ $index }}" class="pos-input pos-grid-input" style="text-align: right;" 
                                   wire:model.lazy="cart.{{ $index }}.discount_1"
                                   wire:change="recalculateRow({{ $index }})">
                        </td>
                        @endif
                        @if(in_array('discount_2', $visibleColumns))
                        <td class="pos-grid-td" style="padding: 0.25rem;">
                            <input onfocus="this.select()" type="number" id="dis2-{{ $index }}" class="pos-input pos-grid-input" style="text-align: right;" 
                                   wire:model.lazy="cart.{{ $index }}.discount_2"
                                   wire:change="recalculateRow({{ $index }})">
                        </td>
                        @endif
                        @if(in_array('discount_3', $visibleColumns))
                        <td class="pos-grid-td" style="padding: 0.25rem;">
                            <input onfocus="this.select()" type="number" id="dis3-{{ $index }}" class="pos-input pos-grid-input" style="text-align: right;" 
                                   wire:model.lazy="cart.{{ $index }}.discount_3"
                                   wire:change="recalculateRow({{ $index }})">
                        </td>
                        @endif
                        <td class="pos-grid-td" style="text-align: right; font-weight: 600; color: #111827; min-width: 11rem; white-space: nowrap;" class="dark:text-gray-100">
                            {{ number_format($item['subtotal'], 2) }}
                        </td>
                        <td class="pos-grid-td" style="text-align: center;">
                            @if(!$readOnly)
                                <button wire:click="removeItem({{ $index }})" class="text-red-500 hover:text-red-700 transition-colors" title="Hapus Barang">
                                    <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" fill="currentColor" viewBox="0 0 16 16"><path d="M5.5 5.5A.5.5 0 0 1 6 6v6a.5.5 0 0 1-1 0V6a.5.5 0 0 1 .5-.5zm2.5 0a.5.5 0 0 1 .5.5v6a.5.5 0 0 1-1 0V6a.5.5 0 0 1 .5-.5zm3 .5a.5.5 0 0 0-1 0v6a.5.5 0 0 0 1 0V6z"/><path fill-rule="evenodd" d="M14.5 3a1 1 0 0 1-1 1H13v9a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V4h-.5a1 1 0 0 1-1-1V2a1 1 0 0 1 1-1H6a1 1 0 0 1 1-1h2a1 1 0 0 1 1 1h3.5a1 1 0 0 1 1 1v1zM4.118 4 4 4.059V13a1 1 0 0 0 1 1h6a1 1 0 0 0 1-1V4.059L11.882 4H4.118zM2.5 3V2h11v1h-11z"/></svg>
                                </button>
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="10" style="text-align: center; padding: 3rem; color: #6b7280; font-style: italic;">
                            Keranjang kosong. Silakan gunakan kotak pencarian di atas untuk menambahkan produk.
                        </td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>

    @if(($riskSummary['over_count'] ?? 0) > 0 || ($riskSummary['slow_count'] ?? 0) > 0)
        @php
            $isHighRisk = ($riskSummary['slow_percent'] ?? 0) >= 50;
        @endphp
        <div style="padding: 0.75rem 1rem; background-color: {{ $isHighRisk ? '#fef2f2' : '#fffbeb' }}; border-top: 1.5px solid {{ $isHighRisk ? '#ef4444' : '#f59e0b' }}; font-size: 0.8rem; color: {{ $isHighRisk ? '#7f1d1d' : '#78350f' }};">
            <div style="display: flex; flex-wrap: wrap; align-items: center; gap: 0.75rem 1.25rem;">
                <strong style="font-size: 0.84rem; color: {{ $isHighRisk ? '#b91c1c' : '#b45309' }};">
                    {{ $isHighRisk ? '🚨 Peringatan Cash Flow PO:' : '⚠️ Analisa Dampak PO:' }}
                </strong>
                @if(!empty($visitCycleDays))
                    <span>
                        Siklus Kunjungan: <strong>{{ $visitCycleDays }} Hari{{ ($leadTimeDays ?? 0) > 0 ? ' (Lead Time: ' . $leadTimeDays . ' Hr)' : '' }}</strong>
                    </span>
                @endif
                @if(($riskSummary['slow_count'] ?? 0) > 0)
                    <span>
                        Modal Lambat Berputar (Slow / Belum Laku):
                        <strong>{{ $riskSummary['slow_count'] }} dari {{ $riskSummary['total_count'] }} item ({{ $riskSummary['slow_percent'] }}% nilai PO — Rp {{ number_format($riskSummary['slow_amount'], 0, ',', '.') }})</strong>
                    </span>
                @endif
                @if(($riskSummary['dead_count'] ?? 0) > 0)
                    <span>
                        Belum Laku 90hr: <strong>{{ $riskSummary['dead_count'] }} item (Rp {{ number_format($riskSummary['dead_amount'], 0, ',', '.') }})</strong>
                    </span>
                @endif
                @if(($riskSummary['over_count'] ?? 0) > 0)
                    <span>
                        Melebihi Saran: <strong>{{ $riskSummary['over_count'] }} item (+{{ number_format($riskSummary['over_excess_qty'] ?? 0, 0) }} qty — selisih Rp {{ number_format($riskSummary['over_excess_amount'] ?? 0, 0, ',', '.') }})</strong>
                    </span>
                @endif
                <span>
                    Barang Lancar (Fast Moving): <strong style="color: #047857;">{{ $riskSummary['healthy_count'] ?? 0 }} item ({{ $riskSummary['healthy_percent'] ?? 0 }}% — Rp {{ number_format($riskSummary['healthy_amount'] ?? 0, 0, ',', '.') }})</strong>
                </span>
            </div>
            <div style="margin-top: 0.35rem; font-size: 0.75rem; line-height: 1.4; opacity: 0.92;">
                @if($isHighRisk)
                    💡 <strong>Catatan Bisnis:</strong> {{ $riskSummary['slow_percent'] }}% nilai PO ini masuk ke barang lambat/belum laku. Dana sebesar <strong>Rp {{ number_format($riskSummary['slow_amount'], 0, ',', '.') }}</strong> berisiko tertahan lebih lama di rak sehingga mengurangi ruang modal putar untuk barang yang cepat laku (<em>Fast Moving</em>).
                @elseif(($riskSummary['slow_count'] ?? 0) > 0)
                    💡 <strong>Tips Cash Flow:</strong> Pertimbangkan menunda atau mengecilkan qty item lambat/belum laku (Rp {{ number_format($riskSummary['slow_amount'], 0, ',', '.') }}) agar modal toko lebih banyak berputar di barang <em>Fast Moving</em>.
                @else
                    💡 <strong>Tips Over-Order:</strong> Terdapat {{ $riskSummary['over_count'] ?? 0 }} item dipesan melebihi saran order (kelebihan +{{ number_format($riskSummary['over_excess_qty'] ?? 0, 0) }} qty senilai <strong>Rp {{ number_format($riskSummary['over_excess_amount'] ?? 0, 0, ',', '.') }}</strong>). Pastikan kelebihan ini sesuai kebutuhan atau minimal kemasan dus agar stok tidak menumpuk.
                @endif
            </div>
        </div>
    @endif

    <!-- Footer Summary & Actions -->
    <div style="padding: 1rem; border-top: 1px solid #e5e7eb; display: flex; justify-content: space-between; align-items: center;" class="bg-gray-50 dark:bg-gray-800 dark:border-gray-700">
        
        <!-- Actions Button -->
        <div style="display: flex; gap: 0.5rem; align-items: flex-end; margin-right: auto; flex-wrap: wrap;">
            @if(!$readOnly)
                <button wire:click="save" wire:loading.attr="disabled" wire:target="save,confirmOverOrderSave,confirmForceDuplicateSave" style="background-color: #10b981; color: white; padding: 0.5rem 1rem; border-radius: 0.375rem; font-weight: 600; font-size: 0.875rem; border: none; cursor: pointer; display: flex; align-items: center; gap: 0.5rem;" class="hover:bg-emerald-600 transition-colors disabled:opacity-50 disabled:cursor-not-allowed">
                    <svg wire:loading.remove wire:target="save,confirmOverOrderSave,confirmForceDuplicateSave" xmlns="http://www.w3.org/2000/svg" width="16" height="16" fill="currentColor" viewBox="0 0 16 16"><path d="M2 1a2 2 0 0 0-2 2v10a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V4.207a1 1 0 0 0-.293-.707l-2.5-2.5A1 1 0 0 0 10.5 1H2zm1 2h7.086L12 4.914V13H3V3z"/><path d="M4 4h5v2H4V4zm0 5h8v4H4V9z"/></svg>
                    <span wire:loading.remove wire:target="save,confirmOverOrderSave,confirmForceDuplicateSave">SIMPAN</span>
                    <span wire:loading wire:target="save,confirmOverOrderSave,confirmForceDuplicateSave">Menyimpan...</span>
                </button>
            @elseif($this->canApprovePo)
                <button type="button" wire:click="openApprovalDecisionModal('approve')" wire:loading.attr="disabled" style="background-color: #10b981; color: white; padding: 0.5rem 1rem; border-radius: 0.375rem; font-weight: 700; font-size: 0.875rem; border: none; cursor: pointer; display: flex; align-items: center; gap: 0.45rem;" class="hover:bg-emerald-600 transition-colors disabled:opacity-50 disabled:cursor-not-allowed">
                    <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.5"><path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7"/></svg>
                    <span>Approve PO</span>
                </button>
                <button type="button" wire:click="openApprovalDecisionModal('reject')" wire:loading.attr="disabled" style="background-color: #ef4444; color: white; padding: 0.5rem 0.9rem; border-radius: 0.375rem; font-weight: 600; font-size: 0.875rem; border: none; cursor: pointer; display: flex; align-items: center; gap: 0.4rem;" class="hover:bg-red-600 transition-colors disabled:opacity-50 disabled:cursor-not-allowed">
                    <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.5"><path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12"/></svg>
                    <span>Tolak PO</span>
                </button>
            @endif
            <a href="{{ route('filament.admin.resources.purchase-orders.index') }}" style="background-color: #fff; color: #374151; padding: 0.5rem 1rem; border-radius: 0.375rem; font-weight: 500; font-size: 0.875rem; border: 1px solid #d1d5db; text-decoration: none; display: flex; align-items: center; gap: 0.5rem;" class="hover:bg-gray-50 dark:bg-gray-700 dark:text-gray-200 dark:border-gray-600 dark:hover:bg-gray-600 transition-colors">
                {{ $readOnly ? 'Kembali' : 'Batal' }}
            </a>
            @if(!$readOnly)
                <label class="flex items-center gap-2 text-sm text-gray-700 dark:text-gray-300 ml-4 cursor-pointer">
                    <input type="checkbox" wire:model="cetak_nota" class="rounded text-blue-600">
                    Cetak Nota setelah simpan
                </label>
            @endif
        </div>
        
        <!-- Totals -->
        <div style="display: flex; align-items: center; gap: 2rem;">

            <div style="text-align: right;">
                <div style="color: #6b7280; font-size: 0.75rem; text-transform: uppercase; font-weight: 600; letter-spacing: 0.05em;" class="dark:text-gray-400">Total Baris / Qty</div>
                <div style="font-weight: 600; font-size: 1rem; color: #374151;" class="dark:text-gray-200">{{ $totalLines }} Baris / {{ number_format($totalQty, 0) }} Qty</div>
            </div>

            <div style="text-align: right; min-width: 8rem;">
                <div style="color: #6b7280; font-size: 0.75rem; text-transform: uppercase; font-weight: 600; letter-spacing: 0.05em;" class="dark:text-gray-400">Subtotal Gross</div>
                <div style="font-weight: 600; font-size: 1rem; color: #374151;" class="dark:text-gray-200">Rp {{ number_format($subtotal, 2) }}</div>
            </div>

            <div style="text-align: right; min-width: 10rem;">
                <div style="color: #6b7280; font-size: 0.75rem; text-transform: uppercase; font-weight: 600; letter-spacing: 0.05em;" class="dark:text-gray-400">Disc. Subtotal</div>
                <div class="flex items-center justify-end gap-1">
                    <select wire:model.live="discount_subtotal_type" class="pos-input" style="width: 4rem; padding: 0.125rem 0.25rem;">
                        <option value="nominal">Rp</option>
                        <option value="percent">%</option>
                    </select>
                    <input onfocus="this.select()" type="number" wire:model.live="discount_subtotal" class="pos-input" style="width: 6rem; padding: 0.125rem 0.25rem; text-align: right;">
                </div>
            </div>



            <div style="text-align: right; min-width: 10rem;">
                <div style="color: #6b7280; font-size: 0.75rem; text-transform: uppercase; font-weight: 600; letter-spacing: 0.05em;" class="dark:text-gray-400">Grand Total</div>
                <div style="font-weight: 700; font-size: 1.5rem; color: #047857;" class="dark:text-emerald-400">Rp {{ number_format($grandTotal, 2) }}</div>
            </div>
        </div>
    </div>

@if($showZeroQtyModal)
    <div class="pos-modal-overlay">
        <div class="pos-modal-card">
            <div style="display: flex; align-items: flex-start; gap: 1rem; flex-shrink: 0;">
                <div class="pos-modal-icon-bg">
                    <svg style="width: 24px; height: 24px; min-width: 24px; min-height: 24px;" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z"/>
                    </svg>
                </div>
                <div style="flex: 1 1 0%;">
                    <h3 class="pos-modal-title">Kuantitas masih 0</h3>
                    <p class="pos-modal-body" style="margin-top: 0.25rem;">
                        Terdapat produk dengan kuantitas 0 (kosong) di keranjang. Anda dapat menghapus semua produk tersebut atau membatalkan untuk mengedit.
                    </p>
                </div>
            </div>

            <div class="pos-modal-list-container">
                <div style="font-weight: 600; font-size: 0.75rem; text-transform: uppercase; letter-spacing: 0.05em; color: #6b7280; margin-bottom: 0.5rem;" class="dark:text-gray-400">
                    Daftar Produk (Qty = 0):
                </div>
                <div class="pos-modal-list">
                    @php
                        $productsArray = array_filter(array_map('trim', explode(',', $zeroQtyProductNames)));
                    @endphp
                    <ul style="margin: 0; padding-left: 1.25rem; list-style-type: disc;">
                        @foreach($productsArray as $prodName)
                            <li style="margin-bottom: 0.25rem; word-break: break-word;">{{ $prodName }}</li>
                        @endforeach
                    </ul>
                </div>
            </div>

            <div class="pos-modal-footer">
                <button wire:click="$set('showZeroQtyModal', false)" type="button" class="pos-btn-cancel">
                    Cancel
                </button>
                <button wire:click="removeZeroQtyItems" type="button" class="pos-btn-danger">
                    Hapus Semua
                </button>
            </div>
        </div>
    </div>
    @endif

    @if($showApprovalDecisionModal)
    <div class="pos-modal-overlay" style="z-index: 9999999;">
        <div class="pos-modal-card" style="max-width: 32rem; width: 95%;">
            <div style="display: flex; align-items: flex-start; gap: 1rem;">
                @if($approvalDecisionAction === 'reject')
                    <div style="background-color: #fee2e2; color: #dc2626; padding: 0.75rem; border-radius: 9999px; flex-shrink: 0;">
                        <svg style="width: 24px; height: 24px;" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"/>
                        </svg>
                    </div>
                    <div style="flex: 1 1 0%;">
                        <h3 class="pos-modal-title" style="color: #b91c1c;">Tolak Pesanan Pembelian</h3>
                        <p class="pos-modal-body" style="margin-top: 0.35rem;">
                            Apakah Anda yakin ingin menolak PO <strong>{{ $po_number }}</strong>? Tuliskan alasan penolakan di bawah ini.
                        </p>
                    </div>
                @else
                    <div style="background-color: #d1fae5; color: #059669; padding: 0.75rem; border-radius: 9999px; flex-shrink: 0;">
                        <svg style="width: 24px; height: 24px;" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"/>
                        </svg>
                    </div>
                    <div style="flex: 1 1 0%;">
                        <h3 class="pos-modal-title" style="color: #047857;">Setujui Pesanan Pembelian</h3>
                        <p class="pos-modal-body" style="margin-top: 0.35rem;">
                            Setujui PO <strong>{{ $po_number }}</strong> senilai <strong>Rp {{ number_format($grandTotal, 2) }}</strong>? Setelah disetujui, PO dapat diproses untuk penerimaan gudang.
                        </p>
                    </div>
                @endif
            </div>

            <div>
                <label style="display: block; font-size: 0.8rem; font-weight: 600; color: #374151; margin-bottom: 0.35rem;" class="dark:text-gray-300">
                    {{ $approvalDecisionAction === 'reject' ? 'Alasan Penolakan (Wajib diisi)' : 'Catatan Approval (Opsional)' }}
                </label>
                <textarea wire:model="approvalDecisionNotes"
                          rows="3"
                          class="pos-input pos-approval-input"
                          placeholder="{{ $approvalDecisionAction === 'reject' ? 'Tuliskan alasan penolakan PO ini...' : 'Catatan tambahan untuk pembuat PO (opsional)...' }}"></textarea>
            </div>

            <div class="pos-modal-footer" style="margin-top: 0.5rem; display: flex; justify-content: flex-end; gap: 0.5rem;">
                <button wire:click="closeApprovalDecisionModal" type="button" class="pos-btn-cancel" style="font-size: 0.85rem;">
                    Batal
                </button>
                @if($approvalDecisionAction === 'reject')
                    <button wire:click="submitApprovalDecision" wire:loading.attr="disabled" wire:target="submitApprovalDecision" type="button" style="background-color: #ef4444; color: white; padding: 0.5rem 1.15rem; border-radius: 0.375rem; font-weight: 700; font-size: 0.85rem; border: none; cursor: pointer;" class="hover:bg-red-600 disabled:opacity-50 disabled:cursor-not-allowed">
                        <span wire:loading.remove wire:target="submitApprovalDecision">Ya, Tolak PO</span>
                        <span wire:loading wire:target="submitApprovalDecision">Memproses...</span>
                    </button>
                @else
                    <button wire:click="submitApprovalDecision" wire:loading.attr="disabled" wire:target="submitApprovalDecision" type="button" style="background-color: #10b981; color: white; padding: 0.5rem 1.15rem; border-radius: 0.375rem; font-weight: 700; font-size: 0.85rem; border: none; cursor: pointer;" class="hover:bg-emerald-600 disabled:opacity-50 disabled:cursor-not-allowed">
                        <span wire:loading.remove wire:target="submitApprovalDecision">Ya, Approve PO</span>
                        <span wire:loading wire:target="submitApprovalDecision">Memproses...</span>
                    </button>
                @endif
            </div>
        </div>
    </div>
    @endif

    @if($showDuplicatePoModal)
    <div class="pos-modal-overlay" style="z-index: 9999999;">
        <div class="pos-modal-card" style="max-width: 34rem; width: 95%;">
            <div style="display: flex; align-items: flex-start; gap: 1rem;">
                <div style="background-color: #fef3c7; color: #d97706; padding: 0.75rem; border-radius: 9999px; flex-shrink: 0;">
                    <svg style="width: 24px; height: 24px;" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z"/>
                    </svg>
                </div>
                <div style="flex: 1 1 0%;">
                    <h3 class="pos-modal-title">Deteksi Pesanan Pembelian Kembar</h3>
                    <p class="pos-modal-body" style="margin-top: 0.4rem;">
                        Pesanan dengan supplier, cabang, dan rincian barang yang <strong>100% sama</strong> baru saja berhasil disimpan dengan nomor <strong>{{ $duplicatePoNumber }}</strong>.
                    </p>
                    <p class="pos-modal-body" style="margin-top: 0.4rem;">
                        Apakah Anda ingin membuka daftar PO tersebut, atau memang sengaja membuat PO kedua yang identik?
                    </p>
                </div>
            </div>
            <div class="pos-modal-footer" style="margin-top: 1.25rem; display: flex; justify-content: flex-end; gap: 0.5rem;">
                <button wire:click="cancelDuplicateSaveRedirect" type="button" style="background-color: #10b981; color: white; padding: 0.5rem 1rem; border-radius: 0.375rem; font-weight: 600; font-size: 0.85rem; border: none; cursor: pointer;">
                    Batal &amp; Buka Daftar PO
                </button>
                <button wire:click="confirmForceDuplicateSave" wire:loading.attr="disabled" type="button" class="pos-btn-cancel" style="font-size: 0.85rem;">
                    Ya, Sengaja Buat PO Baru
                </button>
            </div>
        </div>
    </div>
    @endif

    {{-- MODAL ALASAN ORDER MELEBIHI SARAN --}}
    @if($showOverOrderModal)
    <div class="pos-modal-overlay" style="z-index: 9999999;">
        <div class="pos-modal-card" style="max-width: 52rem; width: 95%; max-height: 90vh; display: flex; flex-direction: column;">
            {{-- Header --}}
            <div style="display: flex; align-items: flex-start; gap: 1rem; flex-shrink: 0; border-bottom: 1px solid #e5e7eb; padding-bottom: 0.75rem;" class="dark:border-gray-700">
                <div style="background-color: #fef3c7; color: #d97706; padding: 0.75rem; border-radius: 9999px; flex-shrink: 0;" class="dark:bg-amber-950 dark:text-amber-300">
                    <svg style="width: 26px; height: 26px;" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z"/>
                    </svg>
                </div>
                <div style="flex: 1 1 0%;">
                    <h3 class="pos-modal-title" style="color: #b45309;" class="dark:text-amber-400">Konfirmasi Alasan Order Melebihi Saran</h3>
                    <p class="pos-modal-body" style="margin-top: 0.25rem;">
                        Terdapat <strong>{{ count($overOrderProducts) }}</strong> produk yang dipesan melebihi saran order AI. Ketik alasan yang jelas per item (minimal 5 karakter) agar PO dapat disimpan dan diajukan ke Approver.
                    </p>
                </div>
            </div>

            {{-- List of Over-order items --}}
            <div style="flex: 1 1 auto; overflow-y: auto; max-height: 56vh; margin-top: 0.75rem; padding-right: 0.25rem; display: flex; flex-direction: column; gap: 0.6rem;">
                @foreach($overOrderProducts as $idx => $overItem)
                    <div style="background-color: #ffffff; border: 1px solid #e2e8f0; border-radius: 0.5rem; padding: 0.75rem; box-shadow: 0 1px 2px 0 rgba(0, 0, 0, 0.05);" class="dark:bg-gray-900 dark:border-gray-700">
                        <div style="display: flex; justify-content: space-between; align-items: flex-start; margin-bottom: 0.45rem; gap: 0.5rem;">
                            <div style="font-weight: 700; font-size: 0.88rem; color: #1e293b;" class="dark:text-gray-100">
                                {{ $overItem['name'] }}
                            </div>
                            <div style="display: flex; align-items: center; gap: 0.4rem; flex-wrap: wrap; justify-content: flex-end;">
                                <span style="font-size: 0.72rem; padding: 2px 7px; border-radius: 4px; background-color: #ecfdf5; color: #047857; font-weight: 700; border: 1px solid #a7f3d0;">
                                    Saran: {{ $overItem['qty_saran'] }}
                                </span>
                                <span style="font-size: 0.72rem; padding: 2px 7px; border-radius: 4px; background-color: #fee2e2; color: #dc2626; font-weight: 700; border: 1px solid #fecaca;">
                                    Pesan: {{ $overItem['qty'] }}
                                </span>
                                @if(($overItem['auto_detected'] ?? '') === 'promo')
                                    <span style="font-size: 0.68rem; padding: 2px 6px; border-radius: 4px; background-color: #f0fdf4; color: #15803d; font-weight: 700; border: 1px solid #bbf7d0;">
                                        🏷️ Promo Terdeteksi
                                    </span>
                                @elseif(($overItem['auto_detected'] ?? '') === 'carton')
                                    <span style="font-size: 0.68rem; padding: 2px 6px; border-radius: 4px; background-color: #eff6ff; color: #1d4ed8; font-weight: 700; border: 1px solid #bfdbfe;">
                                        📦 Pembulatan Dus
                                    </span>
                                @elseif(mb_strlen(trim($overItem['reason_note'] ?? '')) < 5)
                                    <span style="font-size: 0.68rem; padding: 2px 6px; border-radius: 4px; background-color: #fef2f2; color: #b91c1c; font-weight: 700; border: 1px solid #fecaca;">
                                        ⚠️ Wajib Ketik Alasan
                                    </span>
                                @endif
                                @if(!empty($overItem['carton_text']) && ($overItem['auto_detected'] ?? '') !== 'carton')
                                    <span style="font-size: 0.68rem; padding: 2px 6px; border-radius: 4px; background-color: #f8fafc; color: #64748b; font-weight: 600; border: 1px solid #e2e8f0;">
                                        📦 {{ $overItem['carton_text'] }}
                                    </span>
                                @endif
                            </div>
                        </div>

                        <div>
                            <label style="display: block; font-size: 0.72rem; font-weight: 700; color: #64748b; margin-bottom: 3px;" class="dark:text-gray-400">
                                Alasan Order Melebihi Saran (Wajib ketik manual, min. 5 karakter) <span style="color: #ef4444;">*</span>
                            </label>
                            <input
                                type="text"
                                wire:model.live.debounce.200ms="overOrderProducts.{{ $idx }}.reason_note"
                                class="pos-input"
                                style="width: 100%; font-size: 0.82rem; padding: 0.4rem 0.6rem; {{ mb_strlen(trim($overItem['reason_note'] ?? '')) < 5 ? 'border: 1.5px solid #ef4444; background-color: #fef2f2;' : '' }}"
                                placeholder="Contoh: Wajib minimal order 1 dus dari distributor, permintaan konsumen acara, stok promo..."
                            />
                        </div>
                    </div>
                @endforeach
            </div>

            {{-- Footer Actions --}}
            <div class="pos-modal-footer" style="margin-top: 1rem; border-top: 1px solid #e5e7eb; padding-top: 0.75rem; display: flex; justify-content: flex-end; gap: 0.5rem;" class="dark:border-gray-700">
                <button wire:click="closeOverOrderModal" type="button" class="pos-btn-cancel">
                    Kembali Periksa
                </button>
                <button wire:click="confirmOverOrderSave" wire:loading.attr="disabled" wire:target="save,confirmOverOrderSave,confirmForceDuplicateSave" type="button" style="background-color: #10b981; color: white; padding: 0.5rem 1.25rem; border-radius: 0.375rem; font-weight: 700; font-size: 0.875rem; border: none; cursor: pointer; display: flex; align-items: center; gap: 0.5rem;" class="hover:bg-emerald-600 transition-colors disabled:opacity-50 disabled:cursor-not-allowed">
                    <span wire:loading.remove wire:target="save,confirmOverOrderSave,confirmForceDuplicateSave">Simpan &amp; Ajukan Persetujuan</span>
                    <span wire:loading wire:target="save,confirmOverOrderSave,confirmForceDuplicateSave">Menyimpan...</span>
                </button>
            </div>
        </div>
    </div>
    @endif

    {{-- MODAL IMPORT PROMO SUPPLIER --}}
    @if($showPromoModal)
    <div class="pos-modal-overlay" style="z-index: 9999999;">
        <div class="pos-modal-card" style="max-width: 64rem; width: 95%; max-height: 90vh; display: flex; flex-direction: column;">
            {{-- Modal Header --}}
            <div style="display: flex; justify-content: space-between; align-items: center; border-bottom: 1px solid #e5e7eb; padding-bottom: 0.75rem;" class="dark:border-gray-700">
                <div style="display: flex; align-items: center; gap: 0.75rem;">
                    <div style="background-color: #d1fae5; color: #059669; padding: 0.5rem; border-radius: 0.5rem;" class="dark:bg-emerald-950 dark:text-emerald-300">
                        <svg xmlns="http://www.w3.org/2000/svg" width="22" height="22" fill="currentColor" viewBox="0 0 16 16">
                            <path d="M2.5 1A1.5 1.5 0 0 0 1 2.5v11A1.5 1.5 0 0 0 2.5 15h6.086a1.5 1.5 0 0 0 1.06-.44l4.915-4.914A1.5 1.5 0 0 0 15 8.586V2.5A1.5 1.5 0 0 0 13.5 1h-11zM2 2.5a.5.5 0 0 1 .5-.5h11a.5.5 0 0 1 .5.5V8H9.5A1.5 1.5 0 0 0 8 9.5V14H2.5a.5.5 0 0 1-.5-.5v-11zm7 11.293V9.5a.5.5 0 0 1 .5-.5h4.293L9 13.793z"/>
                        </svg>
                    </div>
                    <div>
                        <h3 class="pos-modal-title" style="font-size: 1.15rem;">Muat Promo On-Faktur Supplier</h3>
                        <p style="font-size: 0.8rem; color: #6b7280; margin: 0;">Upload file Excel (.xlsx/.xls) atau tempel chat WhatsApp promo dari supplier.</p>
                    </div>
                </div>
                <button type="button" wire:click="closePromoModal" class="text-gray-400 hover:text-gray-600 dark:hover:text-gray-200" style="cursor: pointer; background: transparent; border: none;">
                    <svg xmlns="http://www.w3.org/2000/svg" width="22" height="22" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" /></svg>
                </button>
            </div>

            {{-- Modal Body (Scrollable) --}}
            <div style="flex: 1 1 auto; overflow-y: auto; padding: 0.75rem 0; display: flex; flex-direction: column; gap: 1rem;">
                {{-- Source Selector Tabs --}}
                <div style="display: flex; gap: 0.5rem; border-bottom: 2px solid #e5e7eb;" class="dark:border-gray-700">
                    <button type="button" 
                            wire:click="$set('promoSource', 'excel')"
                            style="padding: 0.5rem 1rem; font-weight: 600; font-size: 0.85rem; border-bottom: 2px solid {{ $promoSource === 'excel' ? '#059669' : 'transparent' }}; color: {{ $promoSource === 'excel' ? '#059669' : '#6b7280' }}; margin-bottom: -2px; cursor: pointer; background: transparent; border-top: none; border-left: none; border-right: none;">
                        📊 File Excel Promo
                    </button>
                    <button type="button" 
                            wire:click="$set('promoSource', 'text')"
                            style="padding: 0.5rem 1rem; font-weight: 600; font-size: 0.85rem; border-bottom: 2px solid {{ $promoSource === 'text' ? '#059669' : 'transparent' }}; color: {{ $promoSource === 'text' ? '#059669' : '#6b7280' }}; margin-bottom: -2px; cursor: pointer; background: transparent; border-top: none; border-left: none; border-right: none;">
                        💬 Teks Chat WhatsApp
                    </button>
                </div>

                {{-- Tab 1: Upload Excel --}}
                @if($promoSource === 'excel')
                    <div style="display: flex; flex-direction: column; gap: 0.75rem; background: #f9fafb; padding: 1rem; border-radius: 0.5rem; border: 1px dashed #d1d5db;" class="dark:bg-gray-800 dark:border-gray-700">
                        <div style="display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 0.5rem;">
                            <div>
                                <label style="font-weight: 600; font-size: 0.85rem; color: #374151;" class="dark:text-gray-200">Pilih File Excel:</label>
                                <input type="file" wire:model="promoFile" accept=".xlsx,.xls,.csv" class="pos-input" style="margin-top: 0.25rem;">
                            </div>
                            <div wire:loading wire:target="promoFile" style="font-size: 0.8rem; color: #059669; font-weight: 600;">
                                ⏳ Membaca struktur file Excel...
                            </div>
                        </div>

                        {{-- Options if Sheet/Columns detected --}}
                        @if(count($excelSheets) > 0)
                            <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(180px, 1fr)); gap: 0.75rem; margin-top: 0.5rem; padding-top: 0.75rem; border-top: 1px solid #e5e7eb;" class="dark:border-gray-700">
                                <div>
                                    <label class="pos-label" style="font-size: 0.75rem;">Sheet Excel:</label>
                                    <select wire:model.live="selectedSheet" class="pos-input" style="font-size: 0.8rem;">
                                        @foreach($excelSheets as $sh)
                                            <option value="{{ $sh }}">{{ $sh }}</option>
                                        @endforeach
                                    </select>
                                </div>
                                <div>
                                    <label class="pos-label" style="font-size: 0.75rem;">Kolom Barcode:</label>
                                    <select wire:model="selectedBarcodeCol" class="pos-input" style="font-size: 0.8rem;">
                                        @foreach($excelColumns as $colLetter => $colName)
                                            <option value="{{ $colLetter }}">Kolom {{ $colLetter }} ({{ $colName }})</option>
                                        @endforeach
                                    </select>
                                </div>
                                <div>
                                    <label class="pos-label" style="font-size: 0.75rem;">Kolom Promo / Diskon:</label>
                                    <select wire:model="selectedPromoCol" class="pos-input" style="font-size: 0.8rem;">
                                        @foreach($excelColumns as $colLetter => $colName)
                                            <option value="{{ $colLetter }}">Kolom {{ $colLetter }} ({{ $colName }})</option>
                                        @endforeach
                                    </select>
                                </div>
                                <div>
                                    <label class="pos-label" style="font-size: 0.75rem;">Mulai Baris:</label>
                                    <input type="number" min="1" wire:model="startRow" class="pos-input" style="font-size: 0.8rem;">
                                </div>
                            </div>
                        @endif
                    </div>
                @else
                {{-- Tab 2: WhatsApp Text --}}
                    <div style="display: flex; flex-direction: column; gap: 0.5rem;">
                        <label style="font-weight: 600; font-size: 0.85rem; color: #374151;" class="dark:text-gray-200">
                            Tempel (Paste) Salinan Chat WhatsApp Sales:
                        </label>
                        <textarea wire:model="promoText" 
                                  rows="6" 
                                  class="pos-input" 
                                  style="font-family: monospace; font-size: 0.8rem; resize: vertical;"
                                  placeholder="Contoh format chat WA:&#10;- 8998866608923 SOKLIN SOFTENER TWILIGHT Disc. 10%&#10;- 8998866803892 SOKLIN ALL IN1 SCT Pot. Rp 2.500/Box&#10;- 8998866632553 Sedaap Kecap Pch 550Gr Disc. 7,3%"></textarea>
                    </div>
                @endif

                {{-- Action Button: Parse / Analyze --}}
                <div style="display: flex; justify-content: flex-end;">
                    <button type="button" 
                            wire:click="processPromoData" 
                            class="pos-input" 
                            style="background-color: #2563eb; color: white; border: none; font-weight: 600; cursor: pointer; display: flex; align-items: center; gap: 0.4rem; padding: 0.4rem 1rem;">
                        <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" fill="currentColor" viewBox="0 0 16 16"><path d="M11.742 10.344a6.5 6.5 0 1 0-1.397 1.398h-.001c.03.04.062.078.098.115l3.85 3.85a1 1 0 0 0 1.415-1.414l-3.85-3.85a1.007 1.007 0 0 0-.115-.1zM12 6.5a5.5 5.5 0 1 1-11 0 5.5 5.5 0 0 1 11 0z"/></svg>
                        <span>Baca & Cocokkan dengan Master Barang</span>
                        <span wire:loading wire:target="processPromoData" class="animate-spin">⏳</span>
                    </button>
                </div>

                {{-- Error Alert --}}
                @if(!empty($promoErrorMessage))
                    <div style="padding: 0.75rem 1rem; background-color: #fee2e2; color: #b91c1c; border-radius: 0.375rem; border: 1px solid #fca5a5; font-size: 0.85rem;">
                        ⚠️ {{ $promoErrorMessage }}
                    </div>
                @endif

                {{-- Parsed Preview Results --}}
                @if(count($parsedPromoItems) > 0)
                    @php
                        $matchedCount = collect($parsedPromoItems)->where('is_matched', true)->count();
                        $needOrderCount = collect($parsedPromoItems)->where('recommendation', 'need_order')->count();
                        $inCartCount = collect($parsedPromoItems)->where('in_cart', true)->count();
                        $slowCount = collect($parsedPromoItems)->where('recommendation', 'slow_moving')->count();
                        $selectedCount = collect($parsedPromoItems)->where('selected', true)->count();
                    @endphp

                    <div style="border-top: 1px solid #e5e7eb; padding-top: 1rem; display: flex; flex-direction: column; gap: 0.75rem;" class="dark:border-gray-700">
                        {{-- Summary Cards --}}
                        <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(130px, 1fr)); gap: 0.5rem;">
                            <div style="padding: 0.5rem; background-color: #f3f4f6; border-radius: 0.375rem; text-align: center;" class="dark:bg-gray-800">
                                <div style="font-size: 0.7rem; color: #6b7280;">Total Promo Dibaca</div>
                                <div style="font-size: 1.15rem; font-weight: 700; color: #111827;" class="dark:text-gray-100">{{ count($parsedPromoItems) }}</div>
                            </div>
                            <div style="padding: 0.5rem; background-color: #ecfdf5; border-radius: 0.375rem; text-align: center; border: 1px solid #a7f3d0;" class="dark:bg-emerald-950 dark:border-emerald-800">
                                <div style="font-size: 0.7rem; color: #047857;">Cocok di Master</div>
                                <div style="font-size: 1.15rem; font-weight: 700; color: #065f46;" class="dark:text-emerald-300">{{ $matchedCount }}</div>
                            </div>
                            <div style="padding: 0.5rem; background-color: #eff6ff; border-radius: 0.375rem; text-align: center; border: 1px solid #bfdbfe;" class="dark:bg-blue-950 dark:border-blue-800">
                                <div style="font-size: 0.7rem; color: #1d4ed8;">🟢 Butuh Order (Saran > 0)</div>
                                <div style="font-size: 1.15rem; font-weight: 700; color: #1e40af;" class="dark:text-blue-300">{{ $needOrderCount }}</div>
                            </div>
                            <div style="padding: 0.5rem; background-color: #fef3c7; border-radius: 0.375rem; text-align: center; border: 1px solid #fde68a;" class="dark:bg-amber-950 dark:border-amber-800">
                                <div style="font-size: 0.7rem; color: #b45309;">Di Keranjang Saat Ini</div>
                                <div style="font-size: 1.15rem; font-weight: 700; color: #92400e;" class="dark:text-amber-300">{{ $inCartCount }}</div>
                            </div>
                        </div>

                        {{-- Action Controls & Filters --}}
                        <div style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 0.5rem;">
                            <div style="display: flex; gap: 0.35rem; align-items: center; flex-wrap: wrap;">
                                <button type="button" wire:click="selectOnlyNeedOrderPromo" class="pos-input" style="font-size: 0.75rem; background-color: #dbeafe; color: #1e40af; border-color: #bfdbfe; font-weight: 600; cursor: pointer; padding: 0.2rem 0.5rem;">
                                    🟢 Pilih yang Butuh Order Saja
                                </button>
                                <button type="button" wire:click="setAllPromoSelection(true)" class="pos-input" style="font-size: 0.75rem; font-weight: 500; cursor: pointer; padding: 0.2rem 0.5rem;">
                                    Pilih Semua
                                </button>
                                <button type="button" wire:click="setAllPromoSelection(false)" class="pos-input" style="font-size: 0.75rem; font-weight: 500; cursor: pointer; padding: 0.2rem 0.5rem;">
                                    Kosongkan
                                </button>
                            </div>

                            <label style="display: flex; align-items: center; gap: 0.4rem; font-size: 0.8rem; cursor: pointer; color: #374151;" class="dark:text-gray-300">
                                <input type="checkbox" wire:model="updateExistingCartOnly" class="rounded text-emerald-600">
                                <span>Hanya perbarui diskon barang yang <b>sudah ada di keranjang</b></span>
                            </label>
                        </div>

                        {{-- Table of Parsed Promo Items --}}
                        <div style="max-height: 280px; overflow-y: auto; border: 1px solid #e5e7eb; border-radius: 0.375rem;" class="dark:border-gray-700">
                            <table style="width: 100%; border-collapse: collapse; font-size: 0.75rem;">
                                <thead style="position: sticky; top: 0; background-color: #f3f4f6; z-index: 5;" class="dark:bg-gray-800">
                                    <tr>
                                        <th style="padding: 0.4rem; text-align: center; width: 2.5rem;">Pilih</th>
                                        <th style="padding: 0.4rem; text-align: left;">Barcode</th>
                                        <th style="padding: 0.4rem; text-align: left;">Nama Produk (Database)</th>
                                        <th style="padding: 0.4rem; text-align: left;">Promo Terbaca</th>
                                        <th style="padding: 0.4rem; text-align: right;">Stok</th>
                                        <th style="padding: 0.4rem; text-align: right;">Jual/Bln</th>
                                        <th style="padding: 0.4rem; text-align: right;">Qty Saran</th>
                                        <th style="padding: 0.4rem; text-align: center;">Status</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach($parsedPromoItems as $idx => $pItem)
                                    <tr style="border-bottom: 1px solid #f3f4f6;" class="hover:bg-gray-50 dark:hover:bg-gray-800 dark:border-gray-700">
                                        <td style="padding: 0.4rem; text-align: center;">
                                            @if($pItem['is_matched'])
                                                <input type="checkbox" 
                                                       wire:click="togglePromoItemSelection({{ $idx }})" 
                                                       {{ $pItem['selected'] ? 'checked' : '' }} 
                                                       class="rounded text-emerald-600 cursor-pointer">
                                            @else
                                                <span style="color: #9ca3af;">-</span>
                                            @endif
                                        </td>
                                        <td style="padding: 0.4rem; font-family: monospace;">{{ $pItem['barcode'] }}</td>
                                        <td style="padding: 0.4rem; font-weight: 600;">
                                            @if($pItem['is_matched'])
                                                {{ $pItem['product_name'] }}
                                                @if($pItem['in_cart'])
                                                    <span style="font-size: 0.65rem; color: #2563eb; background: #dbeafe; padding: 1px 4px; border-radius: 3px; margin-left: 4px;">Di Keranjang</span>
                                                @endif
                                            @else
                                                <span style="color: #ef4444; font-style: italic;">Tidak ditemukan: {{ $pItem['file_name'] }}</span>
                                            @endif
                                        </td>
                                        <td style="padding: 0.4rem;">
                                            <span style="font-weight: 700; color: #047857; background: #ecfdf5; padding: 1px 6px; border-radius: 4px; border: 1px solid #a7f3d0;">
                                                {{ $pItem['promo_raw'] }}
                                            </span>
                                        </td>
                                        <td style="padding: 0.4rem; text-align: right; color: #4b5563;" class="dark:text-gray-300">
                                            {{ $pItem['is_matched'] ? number_format($pItem['current_stock'], 0) : '-' }}
                                        </td>
                                        <td style="padding: 0.4rem; text-align: right; color: #8b5cf6;">
                                            {{ $pItem['is_matched'] ? number_format($pItem['avg_bln'], 0) : '-' }}
                                        </td>
                                        <td style="padding: 0.4rem; text-align: right; font-weight: 700; color: {{ $pItem['qty_saran'] > 0 ? '#0284c7' : '#9ca3af' }};">
                                            {{ $pItem['is_matched'] ? number_format($pItem['qty_saran'], 0) : '-' }}
                                        </td>
                                        <td style="padding: 0.4rem; text-align: center;">
                                            @if(!$pItem['is_matched'])
                                                <span style="font-size: 0.65rem; color: #dc2626; background: #fee2e2; padding: 1px 5px; border-radius: 3px;">Belum Terdaftar</span>
                                            @elseif($pItem['recommendation'] === 'need_order')
                                                <span style="font-size: 0.65rem; color: #15803d; background: #dcfce7; padding: 1px 5px; border-radius: 3px; font-weight: 700;">🟢 Butuh Order</span>
                                            @elseif($pItem['recommendation'] === 'slow_moving')
                                                <span style="font-size: 0.65rem; color: #b91c1c; background: #fee2e2; padding: 1px 5px; border-radius: 3px;">🔴 Slow Moving</span>
                                            @else
                                                <span style="font-size: 0.65rem; color: #b45309; background: #fef3c7; padding: 1px 5px; border-radius: 3px;">Stok Aman</span>
                                            @endif
                                        </td>
                                    </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    </div>
                @endif
            </div>

            {{-- Modal Footer --}}
            <div class="pos-modal-footer" style="display: flex; justify-content: space-between; align-items: center;">
                <div style="font-size: 0.85rem; color: #4b5563;" class="dark:text-gray-300">
                    @if(count($parsedPromoItems) > 0)
                        Terpilih: <b>{{ collect($parsedPromoItems)->where('selected', true)->count() }}</b> item promo
                    @endif
                </div>
                <div style="display: flex; gap: 0.5rem;">
                    <button type="button" wire:click="closePromoModal" class="pos-btn-cancel">
                        Tutup
                    </button>
                    @if(count($parsedPromoItems) > 0)
                    <button type="button" 
                            wire:click="applyPromoToCart" 
                            class="pos-btn-danger" 
                            style="background-color: #059669; display: flex; align-items: center; gap: 0.4rem;">
                        <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" fill="currentColor" viewBox="0 0 16 16"><path d="M12.736 3.97a.75.75 0 0 1 1.028 1.09l-6.5 7.5a.75.75 0 0 1-1.08.02L2.736 8.53a.75.75 0 0 1 1.028-1.09L7.25 10.45l5.486-6.48z"/></svg>
                        <span>Terapkan ke Keranjang PO</span>
                    </button>
                    @endif
                </div>
            </div>
        </div>
    </div>
    @endif

<style>
    .pos-dropdown-bg { background-color: #ffffff !important; }
    .dark .pos-dropdown-bg { background-color: #1f2937 !important; border-color: #374151 !important; }
    .dark .pos-dropdown-bg .dark\:text-gray-200 { color: #e5e7eb !important; }
    .dark .pos-dropdown-bg .dark\:text-gray-400 { color: #9ca3af !important; }

    /* Modal Theme Styles */
    .pos-modal-overlay {
        position: fixed;
        inset: 0;
        top: 0;
        right: 0;
        bottom: 0;
        left: 0;
        width: 100%;
        min-width: 100vw;
        height: 100%;
        min-height: 100vh;
        z-index: 9999999;
        display: flex;
        align-items: center;
        justify-content: center;
        background-color: rgba(15, 23, 42, 0.45) !important;
        padding: 1rem;
    }
    .pos-modal-card {
        background-color: #ffffff; border-radius: 0.75rem;
        box-shadow: 0 20px 25px -5px rgba(0, 0, 0, 0.3), 0 8px 10px -6px rgba(0, 0, 0, 0.3);
        border: 1px solid #e5e7eb; max-width: 32rem; width: 100%; max-height: 85vh; padding: 1.5rem; color: #1f2937;
        display: flex; flex-direction: column; gap: 1rem;
    }
    .dark .pos-modal-card {
        background-color: #1f2937 !important; border-color: #374151 !important; color: #f3f4f6 !important;
    }
    .pos-modal-icon-bg {
        padding: 0.75rem; background-color: #fef3c7; color: #d97706; border-radius: 9999px;
        flex-shrink: 0; display: flex; align-items: center; justify-content: center; width: 3rem; height: 3rem;
    }
    .dark .pos-modal-icon-bg {
        background-color: rgba(217, 119, 6, 0.2) !important; color: #fbbf24 !important;
    }
    .pos-modal-title { font-size: 1.125rem; font-weight: 700; color: #111827; margin: 0; }
    .dark .pos-modal-title { color: #ffffff !important; }
    .pos-modal-body { margin-top: 0.5rem; font-size: 0.875rem; color: #4b5563; line-height: 1.5; }
    .dark .pos-modal-body { color: #d1d5db !important; }
    .pos-modal-highlight { font-weight: 600; color: #111827; }
    .dark .pos-modal-highlight { color: #f9fafb !important; }

    .pos-modal-list-container {
        flex: 1 1 auto;
        min-height: 0;
        display: flex;
        flex-direction: column;
    }
    .pos-modal-list {
        max-height: 240px;
        overflow-y: auto;
        background-color: #f9fafb;
        border: 1px solid #e5e7eb;
        border-radius: 0.5rem;
        padding: 0.75rem 1rem;
        font-size: 0.875rem;
        color: #374151;
    }
    .dark .pos-modal-list {
        background-color: #111827 !important;
        border-color: #374151 !important;
        color: #d1d5db !important;
    }
    .pos-modal-footer {
        display: flex;
        justify-content: flex-end;
        gap: 0.75rem;
        padding-top: 0.75rem;
        border-top: 1px solid #e5e7eb;
        flex-shrink: 0;
    }
    .dark .pos-modal-footer {
        border-color: #374151 !important;
    }
    
    .pos-btn-cancel {
        padding: 0.5rem 1rem; font-size: 0.875rem; font-weight: 500; color: #374151;
        background-color: #f3f4f6; border-radius: 0.5rem; border: 1px solid #d1d5db; cursor: pointer;
        transition: background-color 0.15s, border-color 0.15s;
    }
    .dark .pos-btn-cancel {
        background-color: #374151 !important; color: #e5e7eb !important; border-color: #4b5563 !important;
    }
    .pos-btn-cancel:hover { background-color: #e5e7eb; }
    .dark .pos-btn-cancel:hover { background-color: #4b5563 !important; }

    .pos-btn-danger {
        padding: 0.5rem 1.25rem; font-size: 0.875rem; font-weight: 600; color: #ffffff;
        background-color: #4f46e5; border-radius: 0.5rem; border: none; cursor: pointer;
        transition: background-color 0.15s;
    }
    .pos-btn-danger:hover { background-color: #4338ca; }

    .po-stockcard-modal-box {
        width: 100%;
        max-width: 960px;
        max-height: 90vh;
        border-radius: 1rem;
        background-color: #ffffff;
        color: #111827;
        box-shadow: 0 25px 50px -12px rgba(0, 0, 0, 0.35);
        display: flex;
        flex-direction: column;
        overflow: hidden;
        border: 1px solid #e5e7eb;
    }
    .dark .po-stockcard-modal-box {
        background-color: #111827 !important;
        color: #f9fafb !important;
        border-color: #374151 !important;
    }
    .po-stockcard-modal-header {
        display: flex;
        align-items: center;
        justify-content: space-between;
        padding: 1rem 1.25rem;
        border-bottom: 1px solid #e5e7eb;
        background-color: #ffffff;
    }
    .dark .po-stockcard-modal-header {
        background-color: #111827 !important;
        border-color: #374151 !important;
    }
    .po-stockcard-modal-body {
        padding: 1rem 1.25rem;
        overflow-y: auto;
        flex: 1;
        background-color: #ffffff;
    }
    .dark .po-stockcard-modal-body {
        background-color: #111827 !important;
    }
</style>

{{-- Modal Shortcut Kartu Stok 1-Klik --}}
@if($showStockCardModal && $stockCardProductId)
    <div style="position: fixed; inset: 0; z-index: 99999; background: rgba(15, 23, 42, 0.6); backdrop-filter: blur(4px); display: flex; align-items: center; justify-content: center; padding: 1rem;"
         wire:click.self="closeStockCardModal">
        <div class="po-stockcard-modal-box">
            <div class="po-stockcard-modal-header">
                <h3 style="margin: 0; font-size: 1.05rem; font-weight: 800; color: inherit;">
                    Kartu Stok: {{ $stockCardProductName }}
                </h3>
                <button type="button"
                        wire:click="closeStockCardModal"
                        style="background: transparent; border: none; color: #64748b; cursor: pointer; padding: 0.25rem; border-radius: 0.5rem; display: flex; align-items: center; justify-content: center;"
                        title="Tutup">
                    <svg xmlns="http://www.w3.org/2000/svg" width="22" height="22" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.2"><path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12"/></svg>
                </button>
            </div>
            <div class="po-stockcard-modal-body">
                @php
                    $resolvedStockCardBranchId = auth()->user()?->branch_id ?: $this->branch_id;
                @endphp
                @livewire(\App\Livewire\StockCard::class, ['productId' => $stockCardProductId, 'branchId' => $resolvedStockCardBranchId], key('po-stock-card-' . $stockCardProductId . '-' . ($resolvedStockCardBranchId ?? 'all')))
            </div>
        </div>
    </div>
@endif
</div>



