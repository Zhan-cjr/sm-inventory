<div class="h-full flex flex-col bg-white dark:bg-gray-900 rounded-xl shadow-sm border border-gray-200 dark:border-gray-800 overflow-hidden font-sans text-sm"
     x-data="{
        focusRowQty(index) {
            setTimeout(() => {
                let el = document.getElementById('qty-' + index);
                if (el) { el.focus(); el.select(); }
            }, 100);
        },
        calcOpen: false,
        calcValue: '',
        calcTop: 0,
        calcLeft: 0,
        openCalc(event) {
            this.calcTarget = event.target;
            this.calcValue = this.calcTarget.value || '';
            
            let rect = this.calcTarget.getBoundingClientRect();
            this.calcTop = rect.bottom + 4;
            
            let calcWidth = 232;
            let leftPos = rect.right - calcWidth;
            if (leftPos < 10) leftPos = 10;
            if (this.calcTop + 320 > window.innerHeight) {
                this.calcTop = rect.top - 320 - 4;
            }
            this.calcLeft = leftPos;
            
            this.calcOpen = true;
            setTimeout(() => { 
                let el = document.getElementById('mini-calc-input');
                if(el) { el.focus(); el.select(); }
            }, 50);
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
        },
        closeCalc() {
            this.calcOpen = false;
            if (this.calcTarget) {
                this.calcTarget.focus();
                // Select the input if possible
                if (typeof this.calcTarget.select === 'function') {
                    this.calcTarget.select();
                }
            }
        },
        applyCalc() {
            try {
                let sanitized = String(this.calcValue).replace(/[^-()\d/*+.]/g, '');
                if (sanitized) {
                    let result = new Function('return ' + sanitized)();
                    if (!isNaN(result)) {
                        this.calcTarget.value = result;
                        this.calcTarget.dispatchEvent(new Event('input', { bubbles: true }));
                        this.calcTarget.dispatchEvent(new Event('change', { bubbles: true }));
                    }
                }
            } catch(e) { console.error('Calc error:', e); }
            this.closeCalc();
        }
     }"
     @item-added.window="focusRowQty($event.detail.index)">

    <!-- Mini Calculator Popup -->
    <div x-show="calcOpen" @click.away="closeCalc()" 
         style="display: none; position: fixed; z-index: 9999; width: 232px; box-shadow: 0 10px 25px rgba(0,0,0,0.5); border-radius: 8px; overflow: hidden; font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif; background-color: #4a4a4a; border: 1px solid #333;" 
         :style="{ top: calcTop + 'px', left: calcLeft + 'px' }" x-transition>
        
        <div style="background-color: #4a4a4a; padding: 16px 16px 8px 16px; text-align: right; border-bottom: 1px solid #333;">
            <input type="text" id="mini-calc-input" x-model="calcValue" @keydown.enter.prevent="applyCalc()" @keydown.escape.prevent="closeCalc()" style="background: transparent; border: none; color: white; width: 100%; text-align: right; outline: none; font-size: 32px; font-weight: 300; padding: 0;" autocomplete="off">
        </div>
        
        <div style="display: grid; grid-template-columns: repeat(4, 1fr); gap: 1px; background-color: #333;">
            <button type="button" @click="calcValue = ''" style="background-color: #646464; color: white; padding: 12px 0; border: none; cursor: pointer; font-size: 14px;">AC</button>
            <button type="button" @click="calcValue = calcValue ? (String(calcValue).startsWith('-') ? String(calcValue).substring(1) : '-' + calcValue) : '-'" style="background-color: #646464; color: white; padding: 12px 0; border: none; cursor: pointer; font-size: 14px;">+/-</button>
            <button type="button" @click="calcValue = calcValue + '/100'" style="background-color: #646464; color: white; padding: 12px 0; border: none; cursor: pointer; font-size: 14px;">%</button>
            <button type="button" @click="calcValue = calcValue + '/'" style="background-color: #ff9f0a; color: white; padding: 12px 0; border: none; cursor: pointer; font-size: 18px;">÷</button>

            <button type="button" @click="calcValue = calcValue + '7'" style="background-color: #7a7a7a; color: white; padding: 12px 0; border: none; cursor: pointer; font-size: 18px; font-weight: 500;">7</button>
            <button type="button" @click="calcValue = calcValue + '8'" style="background-color: #7a7a7a; color: white; padding: 12px 0; border: none; cursor: pointer; font-size: 18px; font-weight: 500;">8</button>
            <button type="button" @click="calcValue = calcValue + '9'" style="background-color: #7a7a7a; color: white; padding: 12px 0; border: none; cursor: pointer; font-size: 18px; font-weight: 500;">9</button>
            <button type="button" @click="calcValue = calcValue + '*'" style="background-color: #ff9f0a; color: white; padding: 12px 0; border: none; cursor: pointer; font-size: 18px;">×</button>

            <button type="button" @click="calcValue = calcValue + '4'" style="background-color: #7a7a7a; color: white; padding: 12px 0; border: none; cursor: pointer; font-size: 18px; font-weight: 500;">4</button>
            <button type="button" @click="calcValue = calcValue + '5'" style="background-color: #7a7a7a; color: white; padding: 12px 0; border: none; cursor: pointer; font-size: 18px; font-weight: 500;">5</button>
            <button type="button" @click="calcValue = calcValue + '6'" style="background-color: #7a7a7a; color: white; padding: 12px 0; border: none; cursor: pointer; font-size: 18px; font-weight: 500;">6</button>
            <button type="button" @click="calcValue = calcValue + '-'" style="background-color: #ff9f0a; color: white; padding: 12px 0; border: none; cursor: pointer; font-size: 18px;">−</button>

            <button type="button" @click="calcValue = calcValue + '1'" style="background-color: #7a7a7a; color: white; padding: 12px 0; border: none; cursor: pointer; font-size: 18px; font-weight: 500;">1</button>
            <button type="button" @click="calcValue = calcValue + '2'" style="background-color: #7a7a7a; color: white; padding: 12px 0; border: none; cursor: pointer; font-size: 18px; font-weight: 500;">2</button>
            <button type="button" @click="calcValue = calcValue + '3'" style="background-color: #7a7a7a; color: white; padding: 12px 0; border: none; cursor: pointer; font-size: 18px; font-weight: 500;">3</button>
            <button type="button" @click="calcValue = calcValue + '+'" style="background-color: #ff9f0a; color: white; padding: 12px 0; border: none; cursor: pointer; font-size: 18px;">+</button>

            <button type="button" @click="calcValue = calcValue + '0'" style="background-color: #7a7a7a; color: white; padding: 12px 0; border: none; cursor: pointer; font-size: 18px; font-weight: 500; grid-column: span 2; text-align: left; padding-left: 20px;">0</button>
            <button type="button" @click="calcValue = calcValue + '.'" style="background-color: #7a7a7a; color: white; padding: 12px 0; border: none; cursor: pointer; font-size: 18px; font-weight: 500;">.</button>
            <button type="button" @click="applyCalc()" style="background-color: #ff9f0a; color: white; padding: 12px 0; border: none; cursor: pointer; font-size: 18px;">=</button>
        </div>
    </div>
    <style>
        .pos-input { padding: 0.375rem 0.5rem; border: 1px solid #d1d5db; width: 100%; border-radius: 0.375rem; background-color: #f9fafb; font-size: 0.875rem; }
        .pos-input:focus { outline: none; border-color: #3b82f6; box-shadow: 0 0 0 1px #3b82f6; }
        .pos-grid-input { padding: 0.25rem 0.35rem !important; font-size: 0.8125rem !important; }
        .pos-label { font-weight: 500; color: #4b5563; font-size: 0.875rem; padding-right: 0.5rem; }
        .pos-grid-th { background-color: #f3f4f6; border-bottom: 1px solid #e5e7eb; padding: 0.5rem 0.35rem; text-align: left; font-weight: 600; color: #374151; font-size: 0.75rem; text-transform: uppercase; letter-spacing: 0.03em;}
        .pos-grid-td { border-bottom: 1px solid #f3f4f6; padding: 0.35rem; background-color: white; font-size: 0.875rem; color: #1f2937; }
        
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
        <div style="padding: 0.65rem 1rem; background-color: #eff6ff; border-bottom: 1px solid #bfdbfe; color: #1e40af; font-size: 0.85rem; font-weight: 500; display: flex; align-items: center; justify-content: space-between;" class="dark:bg-blue-950/40 dark:border-blue-900 dark:text-blue-200"
             x-data x-init="$nextTick(() => { $el.parentElement.querySelectorAll('input, select, textarea').forEach(el => { el.disabled = true; }); })">
            <span>Mode Lihat (Read-Only) &mdash; Data tidak dapat diubah di halaman ini. Klik tombol <strong>Edit</strong> di kanan atas jika perlu melakukan perubahan.</span>
        </div>
    @endif

    <!-- Top Section (Receipt & Supplier) -->
    <div style="padding: 1rem; border-bottom: 1px solid #e5e7eb;" class="dark:border-gray-700 bg-gray-50 dark:bg-gray-800">
        <div class="grid-layout">
            
            <!-- Receipt Panel -->
            <div>
                <div style="font-weight: 600; font-size: 1rem; margin-bottom: 0.5rem;" class="text-gray-900 dark:text-gray-200">Detail Penerimaan</div>
                <table style="width: 100%; border-collapse: separate; border-spacing: 0 0.5rem;">
                    <tr>
                        <td style="width: 30%;" class="pos-label">No Terima</td>
                        <td><input type="text" class="pos-input" style="background-color: #e5e7eb; cursor: not-allowed;" readonly wire:model="receipt_number"></td>
                    </tr>
                    <tr>
                        <td class="pos-label">Tgl Terima</td>
                        <td><input onfocus="this.select()" type="date" class="pos-input" wire:model.live="receipt_date" @if($goodsReceipt) disabled style="background-color: #e5e7eb; cursor: not-allowed;" @endif></td>
                    </tr>
                    <tr>
                        <td class="pos-label">Metode Bayar</td>
                        <td>
                            <select class="pos-input font-semibold text-blue-600 dark:bg-gray-800" wire:model.live="payment_method">
                                <option value="tempo">Kontrabon (Hutang / Tempo)</option>
                                <option value="cash">Lunas Tunai (Cash Toko)</option>
                                <option value="transfer">Lunas Transfer (Bank)</option>
                            </select>
                        </td>
                    </tr>
                    <tr x-show="$wire.payment_method === 'tempo'">
                        <td class="pos-label">Jatuh Tempo</td>
                        <td><input onfocus="this.select()" type="date" class="pos-input" wire:model.blur="due_date" placeholder="Otomatis dari Supplier"></td>
                    </tr>
                    <tr>
                        <td class="pos-label">Pilih PO (Opsional)</td>
                        <td>
                            <div style="display: flex; align-items: center; gap: 0.5rem;">
                                <select class="pos-input" wire:model.live="purchase_order_id" style="border-color: #3b82f6; flex: 1;" @if($goodsReceipt) disabled style="background-color: #e5e7eb; cursor: not-allowed;" @elseif(!$supplier_id) disabled title="Pilih supplier terlebih dahulu" @endif>
                                    <option value="">-- Penerimaan Tanpa PO --</option>
                                    @foreach($purchaseOrders as $po)
                                        <option value="{{ $po->id }}">{{ $po->po_number }}</option>
                                    @endforeach
                                </select>
                                <label style="display: flex; align-items: center; gap: 0.25rem; font-size: 0.75rem; white-space: nowrap; cursor: pointer;" class="text-gray-600 dark:text-gray-300">
                                    <input type="checkbox" wire:model.live="only_latest_po" style="border-radius: 0.25rem; color: #2563eb;">
                                    PO Terbaru Saja
                                </label>
                            </div>
                        </td>
                    </tr>
                    <tr>
                        <td class="pos-label">No Faktur Supplier</td>
                        <td><input onfocus="this.select()" type="text" class="pos-input" wire:model.blur="faktur_supplier" placeholder="Masukkan No Surat Jalan / Faktur..."></td>
                    </tr>
                    <tr>
                        <td class="pos-label">Upload Bukti Faktur</td>
                        <td>
                            <input type="file" class="pos-input" wire:model="faktur_image" accept="image/jpeg, image/png, application/pdf" multiple style="padding-top: 0.25rem;">
                            <div style="font-size: 0.7rem; color: #6b7280; margin-top: 0.25rem;">Bisa pilih >1 file. Maks 10MB/file. Gambar dikompres otomatis.</div>
                            @error('faktur_image.*') <span class="text-red-500 text-xs">{{ $message }}</span> @enderror
                            <div wire:loading wire:target="faktur_image" class="text-xs text-blue-500 mt-1">Mengupload...</div>

                            <!-- Daftar Foto Lama (Jika sedang Edit) -->
                            @if(count($existing_faktur_image) > 0)
                                <div class="mt-2 text-sm text-gray-700 dark:text-gray-300 font-medium border-t border-gray-200 dark:border-gray-700 pt-2">
                                    File Tersimpan:
                                    <ul class="mt-1 space-y-1">
                                        @foreach($existing_faktur_image as $index => $path)
                                            <li class="flex items-center justify-between bg-blue-50 dark:bg-gray-800 p-1 px-2 rounded border border-blue-100 dark:border-gray-700">
                                                <span class="text-xs truncate" style="max-width: 200px;" title="{{ $path }}">File {{ $index + 1 }}</span>
                                                <button type="button" wire:click="removeExistingImage({{ $index }})" class="text-red-500 hover:text-red-700" title="Hapus file ini">
                                                    <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" fill="currentColor" viewBox="0 0 16 16"><path d="M4.646 4.646a.5.5 0 0 1 .708 0L8 7.293l2.646-2.647a.5.5 0 0 1 .708.708L8.707 8l2.647 2.646a.5.5 0 0 1-.708.708L8 8.707l-2.646 2.647a.5.5 0 0 1-.708-.708L7.293 8 4.646 5.354a.5.5 0 0 1 0-.708z"/></svg>
                                                </button>
                                            </li>
                                        @endforeach
                                    </ul>
                                </div>
                            @endif

                            <!-- Daftar Foto Baru -->
                            @if($faktur_image && is_array($faktur_image) && count($faktur_image) > 0)
                                <div class="mt-2 text-sm text-gray-700 dark:text-gray-300 font-medium border-t border-gray-200 dark:border-gray-700 pt-2">
                                    Pilihan Baru:
                                    <ul class="mt-1 space-y-1">
                                        @foreach($faktur_image as $index => $file)
                                            <li class="flex items-center justify-between bg-green-50 dark:bg-gray-800 p-1 px-2 rounded border border-green-100 dark:border-gray-700">
                                                <span class="text-xs truncate text-green-700 dark:text-green-400" style="max-width: 200px;">{{ is_string($file) ? $file : $file->getClientOriginalName() }}</span>
                                                <button type="button" wire:click="removeNewImage({{ $index }})" class="text-red-500 hover:text-red-700" title="Batal upload file ini">
                                                    <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" fill="currentColor" viewBox="0 0 16 16"><path d="M4.646 4.646a.5.5 0 0 1 .708 0L8 7.293l2.646-2.647a.5.5 0 0 1 .708.708L8.707 8l2.647 2.646a.5.5 0 0 1-.708.708L8 8.707l-2.646 2.647a.5.5 0 0 1-.708-.708L7.293 8 4.646 5.354a.5.5 0 0 1 0-.708z"/></svg>
                                                </button>
                                            </li>
                                        @endforeach
                                    </ul>
                                </div>
                            @endif
                        </td>
                    </tr>
                    <tr>
                        <td class="pos-label">Lokasi Cabang</td>
                        <td>
                            <select class="pos-input" wire:model="branch_id" @if(auth()->user()->branch_id) disabled @endif>
                                <option value="">Pusat / Global (Master Produk)</option>
                                @foreach($branches as $branch)
                                    <option value="{{ $branch->id }}">{{ $branch->name }}</option>
                                @endforeach
                            </select>
                        </td>
                    </tr>
                </table>
            </div>

            <!-- Supplier Panel -->
            <div>
                <div style="font-weight: 600; font-size: 1rem; margin-bottom: 0.5rem;" class="text-gray-900 dark:text-gray-200">Detail Supplier</div>
                <table style="width: 100%; border-collapse: separate; border-spacing: 0 0.5rem;">
                    <tr>
                        <td style="width: 30%;" class="pos-label">Supplier</td>
                        <td>
                            <div x-data="{ 
                                open: false, 
                                search: '', 
                                disabled: @js($purchase_order_id ? true : false),
                                suppliers: @js($suppliers),
                                get filteredSuppliers() {
                                    if (this.search === '') return this.suppliers;
                                    return this.suppliers.filter(s => 
                                        (s.name || '').toLowerCase().includes(this.search.toLowerCase()) || 
                                        (s.code || '').toLowerCase().includes(this.search.toLowerCase())
                                    );
                                },
                                selectSupplier(id) {
                                    if (this.disabled) return;
                                    @this.set('supplier_id', id);
                                    this.open = false;
                                    this.search = '';
                                }
                            }" style="position: relative;">
                                <button type="button" @click="!disabled && (open = !open)" 
                                        class="pos-input flex-between dark:text-gray-200"
                                        :class="disabled ? 'bg-gray-100 dark:bg-gray-700 cursor-not-allowed opacity-75' : 'bg-white dark:bg-gray-800 cursor-pointer'"
                                        style="display: flex; justify-content: space-between; align-items: center; width: 100%;">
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
                            <select wire:model.live="supplier_division_id" class="pos-input dark:bg-gray-800 dark:text-gray-200 dark:border-gray-700" style="width: 100%;" :disabled="!!purchase_order_id">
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
                        <td><div class="pos-input dark:text-gray-200" style="background-color: transparent; border-color: transparent; padding-left: 0; line-height: 1.2;">{{ $selectedSupplier ? $selectedSupplier->address : '-' }}</div></td>
                    </tr>
                    <tr>
                        <td class="pos-label">Catatan</td>
                        <td><input onfocus="this.select()" type="text" class="pos-input" wire:model.blur="notes" placeholder="Catatan tambahan..."></td>
                    </tr>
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
                $isSearchDisabled = false;
                $searchDisabledReason = '';
                if (empty($branch_id)) {
                    $isSearchDisabled = true;
                    $searchDisabledReason = 'Pilih Lokasi Cabang terlebih dahulu.';
                } elseif (empty($supplier_id)) {
                    $isSearchDisabled = true;
                    $searchDisabledReason = 'Pilih Supplier terlebih dahulu.';
                } else {
                    $currentUser = auth()->user() ?? \Filament\Facades\Filament::auth()->user();
                    $canBypassPo = $currentUser ? $currentUser->hasCustomAuthorization('BYPASS_GR_PO_REQUIRED') : false;
                    if ($gr_requires_po && empty($purchase_order_id)) {
                        if (!$canBypassPo) {
                            $isSearchDisabled = true;
                            $searchDisabledReason = 'Penerimaan barang wajib dengan PO untuk Supplier ini.';
                        }
                    }
                }
                
                $currentUser = auth()->user() ?? \Filament\Facades\Filament::auth()->user();
                $canBypassPo = $currentUser ? $currentUser->hasCustomAuthorization('BYPASS_GR_PO_REQUIRED') : false;
                if (!empty($purchase_order_id)) {
                    if (!$canBypassPo) {
                        $isSearchDisabled = true;
                        $searchDisabledReason = 'Item dikunci sesuai PO yang dipilih.';
                    }
                } elseif (!empty($goodsReceipt) && !empty($goodsReceipt->warehouse_check_id)) {
                    if (!$canBypassPo) {
                        $isSearchDisabled = true;
                        $searchDisabledReason = 'Item dikunci dari Pengecekan Gudang.';
                    }
                }
            @endphp
            <input onfocus="this.select()" type="text" id="search-input" class="pos-input" style="font-size: 1rem; padding: 0.5rem 1rem; {{ $isSearchDisabled ? 'background-color: #f3f4f6; cursor: not-allowed;' : '' }}"
                   placeholder="{{ $isSearchDisabled ? $searchDisabledReason : 'Scan barcode atau ketik nama produk... tekan Enter' }}"
                   {{ $isSearchDisabled ? 'disabled' : '' }}
                   wire:model.live.debounce.300ms="searchQuery"
                   @input="highlightedIndex = -1; $nextTick(() => updateHighlight())"
                   @keydown.arrow-down.prevent="moveDown()"
                   @keydown.arrow-up.prevent="moveUp()"
                   @keydown.enter.prevent="selectCurrent()"
                   @keydown.escape="$wire.set('searchQuery', '')"
                   autofocus>

            <!-- Interactive Search Dropdown -->
            @if(count($searchResults) > 0)
            <div style="position: absolute; left: 0; right: 0; top: 100%; z-index: 100; border-radius: 0.375rem; box-shadow: 0 10px 15px -3px rgba(0, 0, 0, 0.1); margin-top: 0.25rem; max-height: 300px; overflow-y: auto;" class="pos-dropdown-bg border border-gray-200 dark:border-gray-700">
                @foreach($searchResults as $index => $result)
                <div wire:click="selectProduct('{{ $result->id }}')" 
                     class="search-result-item hover:bg-blue-50 dark:hover:bg-gray-700 dark:border-gray-700"
                     style="padding: 0.75rem; cursor: pointer; border-bottom: 1px solid #f9fafb; display: flex; justify-content: space-between; align-items: center;">
                    <div>
                        <div class="font-bold text-gray-800 dark:text-gray-200">{{ $result->sku }}</div>
                        <div class="text-xs text-gray-500 dark:text-gray-400">{{ $result->name }}</div>
                    </div>
                    <div style="font-weight: 600; color: #3b82f6;">Rp {{ number_format($result->cost_price, 0) }}</div>
                </div>
                @endforeach
            </div>
            @endif
        </div>
        <div style="display: flex; gap: 1rem; align-items: center;">
            <label class="flex items-center gap-2 text-sm text-gray-700 dark:text-gray-300 cursor-pointer whitespace-nowrap bg-blue-50 dark:bg-blue-900/30 px-3 py-1.5 rounded-md border border-blue-200 dark:border-blue-800">
                <input type="checkbox" wire:model.live="enable_edit_total" class="rounded text-blue-600">
                <span class="font-medium">Aktifkan Edit Total</span>
            </label>
            <div x-data="{ open: false }" style="position: relative;">
                <button @click="open = !open" class="pos-input dark:text-gray-200 dark:bg-gray-800" style="display: flex; align-items: center; gap: 0.5rem; cursor: pointer; background: transparent;">
                    <svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" fill="currentColor" viewBox="0 0 16 16"><path d="M1 2a1 1 0 0 1 1-1h2a1 1 0 0 1 1 1v2a1 1 0 0 1-1 1H2a1 1 0 0 1-1-1V2zm5 0a1 1 0 0 1 1-1h2a1 1 0 0 1 1 1v2a1 1 0 0 1-1 1H7a1 1 0 0 1-1-1V2zm5 0a1 1 0 0 1 1-1h2a1 1 0 0 1 1 1v2a1 1 0 0 1-1 1h-2a1 1 0 0 1-1-1V2zM1 7a1 1 0 0 1 1-1h2a1 1 0 0 1 1 1v2a1 1 0 0 1-1 1H2a1 1 0 0 1-1-1V7zm5 0a1 1 0 0 1 1-1h2a1 1 0 0 1 1 1v2a1 1 0 0 1-1 1H7a1 1 0 0 1-1-1V7zm5 0a1 1 0 0 1 1-1h2a1 1 0 0 1 1 1v2a1 1 0 0 1-1 1h-2a1 1 0 0 1-1-1V7zM1 12a1 1 0 0 1 1-1h2a1 1 0 0 1 1 1v2a1 1 0 0 1-1 1H2a1 1 0 0 1-1-1v-2zm5 0a1 1 0 0 1 1-1h2a1 1 0 0 1 1 1v2a1 1 0 0 1-1 1H7a1 1 0 0 1-1-1v-2zm5 0a1 1 0 0 1 1-1h2a1 1 0 0 1 1 1v2a1 1 0 0 1-1 1h-2a1 1 0 0 1-1-1v-2z"/></svg>
                    Pilih Kolom
                </button>
                <div x-show="open" @click.away="open = false" style="position: absolute; right: 0; top: 100%; z-index: 50; border-radius: 0.5rem; padding: 0.5rem; width: 14rem; box-shadow: 0 10px 15px -3px rgba(0, 0, 0, 0.1);" class="pos-dropdown-bg border border-gray-200 dark:border-gray-700">
                    @php
                        $availableCols = [
                            'sku' => 'SKU',
                            'barcode' => 'Barcode',
                            'name' => 'Nama Produk',
                            'qty_ordered' => 'Qty PO',
                            'qty_received' => 'Qty Terima',
                            'unit_price' => ($tax_type === 'include' ? 'Harga (+PPN)' : ($tax_type === 'exclude' ? 'Harga (DPP)' : 'Harga Satuan')),
                            'unit_price_tax' => 'Harga (+PPN) Khusus',
                            'unit_price_net_tax' => 'Harga Net (+PPN)',
                            'harga_jual_1' => 'Harga Jual 1',
                            'margin_gol_1' => 'Margin 1',
                            'harga_jual_2' => 'Harga Jual 2',
                            'margin_gol_2' => 'Margin 2',
                            'harga_jual_3' => 'Harga Jual 3',
                            'margin_gol_3' => 'Margin 3',
                            'discount_1' => 'Diskon 1',
                            'discount_2' => 'Diskon 2',
                            'discount_3' => 'Diskon 3',
                        ];
                    @endphp
                    @foreach($availableCols as $key => $label)
                        <label class="flex items-center gap-2 p-1 hover:bg-gray-50 dark:hover:bg-gray-700 cursor-pointer rounded">
                            <input type="checkbox" wire:model.live="visibleColumns" value="{{ $key }}" class="rounded text-blue-600">
                            <span class="text-xs text-gray-800 dark:text-gray-200">{{ $label }}</span>
                        </label>
                    @endforeach
                </div>
            </div>
        </div>
    </div>

    <!-- Data Grid -->
    <div style="flex: 1; overflow-y: auto;" class="bg-white dark:bg-gray-900">
        <table style="width: 100%; border-collapse: collapse; text-align: left;">
            <thead style="position: sticky; top: 0; z-index: 10; box-shadow: 0 1px 2px 0 rgba(0, 0, 0, 0.05);">
                <tr>
                    <th class="pos-grid-th" style="width: 2.5rem; text-align: center;">No</th>
                    @if(in_array('sku', $visibleColumns)) <th class="pos-grid-th" style="width: 10%;">SKU</th> @endif
                    @if(in_array('barcode', $visibleColumns)) <th class="pos-grid-th" style="width: 10%;">Barcode</th> @endif
                    @if(in_array('name', $visibleColumns)) <th class="pos-grid-th" style="min-width: 16rem; width: 25%;">Nama Produk</th> @endif
                    @if(in_array('qty_ordered', $visibleColumns)) <th class="pos-grid-th" style="width: 4rem; text-align: right;">Qty PO</th> @endif
                    @if(in_array('qty_received', $visibleColumns)) <th class="pos-grid-th" style="width: 4.5rem; text-align: right;">Qty Terima</th> @endif
                    @if(in_array('unit_price', $visibleColumns)) 
                        <th class="pos-grid-th" style="width: 9.5rem; text-align: right;">
                            {{ $tax_type === 'include' ? 'Harga (+PPN)' : ($tax_type === 'exclude' ? 'Harga (DPP)' : 'Harga Satuan') }}
                        </th> 
                    @endif
                    @if(in_array('unit_price_tax', $visibleColumns)) <th class="pos-grid-th" style="width: 9.5rem; text-align: right; background-color: #f0fdf4;" class="dark:bg-emerald-950/30 text-emerald-700 dark:text-emerald-400">Harga (+PPN)</th> @endif
                    @if(in_array('unit_price_net_tax', $visibleColumns)) <th class="pos-grid-th" style="width: 9.5rem; text-align: right; background-color: #ecfdf5;" class="dark:bg-emerald-950/40 text-emerald-800 dark:text-emerald-300" title="Harga modal bersih per unit setelah diskon (include PPN)">Harga Net (+PPN)</th> @endif

                    @if(in_array('harga_jual_1', $visibleColumns)) <th class="pos-grid-th" style="width: 9rem; text-align: right;">Harga Jual 1</th> @endif
                    @if(in_array('margin_gol_1', $visibleColumns)) <th class="pos-grid-th" style="width: 4.25rem; text-align: right;">Margin 1 (%)</th> @endif
                    @if(in_array('harga_jual_2', $visibleColumns)) <th class="pos-grid-th" style="width: 9rem; text-align: right;">Harga Jual 2</th> @endif
                    @if(in_array('margin_gol_2', $visibleColumns)) <th class="pos-grid-th" style="width: 4.25rem; text-align: right;">Margin 2 (%)</th> @endif
                    @if(in_array('harga_jual_3', $visibleColumns)) <th class="pos-grid-th" style="width: 9rem; text-align: right;">Harga Jual 3</th> @endif
                    @if(in_array('margin_gol_3', $visibleColumns)) <th class="pos-grid-th" style="width: 4.25rem; text-align: right;">Margin 3 (%)</th> @endif
                    @if(in_array('discount_1', $visibleColumns)) <th class="pos-grid-th" style="width: 6.25rem; text-align: right;">Dis1</th> @endif
                    @if(in_array('discount_2', $visibleColumns)) <th class="pos-grid-th" style="width: 6.25rem; text-align: right;">Dis2</th> @endif
                    @if(in_array('discount_3', $visibleColumns)) <th class="pos-grid-th" style="width: 6.25rem; text-align: right;">Dis3</th> @endif
                    <th class="pos-grid-th" style="width: 9.5rem; text-align: right;">Total {{ $tax_type === 'include' ? '(+PPN)' : ($tax_type === 'exclude' ? '(DPP)' : '') }}</th>
                    <th class="pos-grid-th" style="width: 2.5rem; text-align: center;"></th>
                </tr>
            </thead>
            <tbody @keydown="handleGridNav($event)">
                @forelse($cart as $index => $item)
                    <tr wire:key="cart-row-{{ $index }}-{{ $item['product_id'] }}">
                        <td class="pos-grid-td" style="text-align: center;">{{ $loop->iteration }}</td>
                        @if(in_array('sku', $visibleColumns)) <td class="pos-grid-td">{{ $item['sku'] }}</td> @endif
                        @if(in_array('barcode', $visibleColumns)) <td class="pos-grid-td">{{ $item['barcode'] }}</td> @endif
                        @if(in_array('name', $visibleColumns)) 
                            <td class="pos-grid-td" style="font-weight: 500;">
                                 <div style="white-space: normal; word-break: break-word; line-height: 1.35; min-width: 220px; font-weight: 600;" class="text-gray-900 dark:text-gray-100">
                                     <div style="display: flex; align-items: center; gap: 6px; flex-wrap: wrap;">
                                         <span>{{ $item['name'] }}</span>
                                         @php
                                             $isTaxable = $item['is_taxable'] ?? (!empty($item['product_id']) ? (\App\Models\Product::find($item['product_id'])?->is_taxable ?? true) : true);
                                         @endphp
                                         @if(!$readOnly)
                                             <button
                                                 type="button"
                                                 x-on:click="$dispatch('open-tax-confirm', { index: {{ $index }}, name: @js($item['name'] ?? ''), isTaxable: {{ $isTaxable ? 'true' : 'false' }} })"
                                                 style="display: inline-block; font-size: 0.65rem; font-weight: 800; padding: 1px 6px; border-radius: 4px; cursor: pointer; letter-spacing: 0.02em; {{ $isTaxable ? 'background-color: #dcfce7; color: #166534; border: 1px solid #bbf7d0;' : 'background-color: #f1f5f9; color: #475569; border: 1px solid #cbd5e1;' }}"
                                                 title="Klik untuk mengubah status {{ $isTaxable ? 'PPN ke Non-PPN' : 'Non-PPN ke PPN' }}"
                                             >
                                                 {{ $isTaxable ? 'PPN' : 'NonPPN' }}
                                             </button>
                                         @else
                                             @if($isTaxable)
                                                 <span style="display: inline-block; font-size: 0.65rem; font-weight: 800; padding: 1px 6px; border-radius: 4px; background-color: #dcfce7; color: #166534; border: 1px solid #bbf7d0; letter-spacing: 0.02em;" title="Produk Kena PPN ({{ (float)($taxRate ?? 11) }}%)">PPN</span>
                                             @else
                                                 <span style="display: inline-block; font-size: 0.65rem; font-weight: 800; padding: 1px 6px; border-radius: 4px; background-color: #f1f5f9; color: #475569; border: 1px solid #cbd5e1; letter-spacing: 0.02em;" title="Produk Non-PPN (Bebas Pajak)">NonPPN</span>
                                             @endif
                                         @endif
                                         @if(!empty($item['promo_note']))
                                             <div style="margin-top: 0.25rem;">
                                                 <span style="display: inline-flex; align-items: center; gap: 0.25rem; font-size: 0.72rem; font-weight: 700; padding: 1px 6px; border-radius: 4px; background-color: #fef08a; color: #854d0e; border: 1px solid #fde047;"
                                                       title="Periksa Faktur Supplier: Ada catatan promo pada PO ini">
                                                     ⚠️ Promo PO: {{ $item['promo_note'] }}
                                                 </span>
                                             </div>
                                         @endif
                                     </div>
                                 </div>
                            </td> 
                        @endif
                        @if(in_array('qty_ordered', $visibleColumns)) <td class="pos-grid-td dark:text-gray-400" style="text-align: right; color: #6b7280;">{{ $item['qty_ordered'] > 0 ? number_format($item['qty_ordered'], 0) : '-' }}</td> @endif
                        @if(in_array('qty_received', $visibleColumns))
                        @php
                            $currentUser = auth()->user() ?? \Filament\Facades\Filament::auth()->user();
                            $isPoBound = (!empty($purchase_order_id) || (!empty($goodsReceipt) && !empty($goodsReceipt->warehouse_check_id)));
                            $canBypassPo = $currentUser ? $currentUser->hasCustomAuthorization('BYPASS_GR_PO_REQUIRED') : false;
                            $isQtyDisabled = $isPoBound && !$canBypassPo;
                        @endphp
                        <td class="pos-grid-td" style="padding: 0.25rem; {{ ($item['qty_ordered'] > 0 && $item['qty_received'] != $item['qty_ordered']) ? 'background-color: #fee2e2; border-left: 3px solid #ef4444;' : '' }}">
                            <input onfocus="this.select()" type="number" step="any" id="qty-{{ $index }}" class="pos-input pos-grid-input {{ $isQtyDisabled ? 'bg-gray-100 dark:bg-gray-700 cursor-not-allowed opacity-80' : '' }}" style="text-align: right; font-weight: 700; color: {{ ($item['qty_ordered'] > 0 && $item['qty_received'] != $item['qty_ordered']) ? '#ef4444' : '#2563eb' }};" 
                                   x-data="{ val: @entangle('cart.' . $index . '.qty_received') }"
                                   x-init="$el.value = val ?? 0"
                                   x-effect="let v = val ?? 0; if (document.activeElement !== $el) $el.value = v"
                                   @change="$wire.updateRow({{ $index }}, 'qty_received', $el.value)"
                                   x-on:keydown.space.prevent="openCalc($event)"
                                   title="{{ $isPoBound ? ($canBypassPo ? 'Otorisasi Bypass PO Aktif: Anda dapat mengubah Qty Terima' : 'Qty dikunci dari Cek Gudang / PO. Memerlukan izin Bypass Wajib PO.') : '' }}"
                                   {{ $isQtyDisabled ? 'disabled' : '' }}>
                        </td>
                        @endif
                        @if(in_array('unit_price', $visibleColumns))
                        <td class="pos-grid-td" style="padding: 0.25rem;">
                            @if($tax_type === 'include')
                                <div x-data="{ raw: @entangle('cart.' . $index . '.unit_price_tax'), focused: false, get display() { if (this.focused) return this.raw; let rawStr = (this.raw || 0).toString(); let num = parseFloat(rawStr.replace(/,/g, '')); return isNaN(num) ? '' : num.toLocaleString('en-US', {minimumFractionDigits: 2, maximumFractionDigits: 2}); }, set display(val) { this.raw = (val || '').toString().replace(/,/g, ''); $wire.updateRow({{ $index }}, 'unit_price_tax', this.raw); } }">
                                    <input type="text" x-model.lazy="display" @focus="focused = true; $nextTick(() => $el.select())" @blur="focused = false" id="price-{{ $index }}" class="pos-input pos-grid-input font-semibold text-emerald-700 dark:text-emerald-400" style="text-align: right;" 
                                           x-on:keydown.space.prevent="openCalc($event)"
                                           title="Harga satuan include PPN (sesuai faktur fisik)">
                                </div>
                            @else
                                <div x-data="{ raw: @entangle('cart.' . $index . '.unit_price'), focused: false, get display() { if (this.focused) return this.raw; let rawStr = (this.raw || 0).toString(); let num = parseFloat(rawStr.replace(/,/g, '')); return isNaN(num) ? '' : num.toLocaleString('en-US', {minimumFractionDigits: 2, maximumFractionDigits: 2}); }, set display(val) { this.raw = (val || '').toString().replace(/,/g, ''); $wire.updateRow({{ $index }}, 'unit_price', this.raw); } }">
                                    <input type="text" x-model.lazy="display" @focus="focused = true; $nextTick(() => $el.select())" @blur="focused = false" id="price-{{ $index }}" class="pos-input pos-grid-input" style="text-align: right;" 
                                           x-on:keydown.space.prevent="openCalc($event)"
                                           title="{{ $tax_type === 'exclude' ? 'Harga satuan sebelum PPN (DPP)' : 'Harga satuan' }}">
                                </div>
                            @endif
                        </td>
                        @endif

                        @if(in_array('unit_price_tax', $visibleColumns))
                        <td class="pos-grid-td" style="padding: 0.25rem; background-color: #f0fdf4;" class="dark:bg-emerald-950/20">
                            <div x-data="{ raw: @entangle('cart.' . $index . '.unit_price_tax'), focused: false, get display() { if (this.focused) return this.raw; let rawStr = (this.raw || 0).toString(); let num = parseFloat(rawStr.replace(/,/g, '')); return isNaN(num) ? '' : num.toLocaleString('en-US', {minimumFractionDigits: 2, maximumFractionDigits: 2}); }, set display(val) { this.raw = (val || '').toString().replace(/,/g, ''); $wire.updateRow({{ $index }}, 'unit_price_tax', this.raw); } }">
                                <input type="text" x-model.lazy="display" @focus="focused = true; $nextTick(() => $el.select())" @blur="focused = false" id="price-tax-{{ $index }}" class="pos-input pos-grid-input font-semibold text-emerald-700 dark:text-emerald-400" style="text-align: right;" 
                                       x-on:keydown.space.prevent="openCalc($event)"
                                       title="Harga satuan sudah include PPN (sesuai faktur fisik)">
                            </div>
                        </td>
                        @endif

                        @if(in_array('unit_price_net_tax', $visibleColumns))
                        <td class="pos-grid-td" style="padding: 0.25rem; text-align: right; background-color: #ecfdf5; font-weight: 600;" class="dark:bg-emerald-950/20 text-emerald-700 dark:text-emerald-400" title="Harga modal bersih per unit setelah diskon (include PPN)">
                            {{ number_format($item['unit_price_net_tax'] ?? 0, 2) }}
                        </td>
                        @endif

                        @if(in_array('harga_jual_1', $visibleColumns))
                        <td class="pos-grid-td" style="padding: 0.25rem;">
                            @if(auth()->user()->hasCustomAuthorization('UPDATE_SELLING_PRICE'))
                                <div x-data="{ raw: @entangle('cart.' . $index . '.harga_jual_1'), focused: false, get display() { if (this.focused) return this.raw; let rawStr = (this.raw || 0).toString(); let num = parseFloat(rawStr.replace(/,/g, '')); return isNaN(num) ? '' : num.toLocaleString('en-US', {minimumFractionDigits: 2, maximumFractionDigits: 2}); }, set display(val) { this.raw = (val || '').toString().replace(/,/g, ''); $wire.updateRow({{ $index }}, 'harga_jual_1', this.raw); } }">
                                    <input type="text" x-model.lazy="display" @focus="focused = true; $nextTick(() => $el.select())" @blur="focused = false" class="pos-input pos-grid-input" style="text-align: right;" 
                                           x-on:keydown.space.prevent="openCalc($event)">
                                </div>
                            @else
                                <div style="text-align: right; padding: 0.375rem 0.5rem; color: #6b7280;" class="dark:text-gray-400">{{ number_format($item['harga_jual_1'], 2) }}</div>
                            @endif
                        </td>
                        @endif
                        @if(in_array('margin_gol_1', $visibleColumns))
                        <td class="pos-grid-td dark:bg-gray-800" style="padding: 0.25rem; background-color: #f9fafb;">
                            @if(auth()->user()->hasCustomAuthorization('UPDATE_SELLING_PRICE'))
                                <input type="number" step="any" class="pos-input pos-grid-input {{ $item['margin_gol_1'] < 0 ? 'text-red-500' : 'text-green-600' }} font-medium" style="text-align: right; width: 100%;" 
                                       x-data="{ val: @entangle('cart.' . $index . '.margin_gol_1') }"
                                       x-init="$el.value = val ?? 0"
                                       x-effect="let v = val ?? 0; if (document.activeElement !== $el) $el.value = v"
                                       @change="$wire.updateRow({{ $index }}, 'margin_gol_1', $el.value)"
                                       x-on:keydown.space.prevent="openCalc($event)">
                            @else
                                <div style="text-align: right; padding: 0.375rem 0.5rem;" class="{{ $item['margin_gol_1'] < 0 ? 'text-red-500' : 'text-green-600' }} font-medium">{{ number_format($item['margin_gol_1'], 2) }}</div>
                            @endif
                        </td>
                        @endif
                        
                        @if(in_array('harga_jual_2', $visibleColumns))
                        <td class="pos-grid-td" style="padding: 0.25rem;">
                            @if(auth()->user()->hasCustomAuthorization('UPDATE_SELLING_PRICE'))
                                <div x-data="{ raw: @entangle('cart.' . $index . '.harga_jual_2'), focused: false, get display() { if (this.focused) return this.raw; let rawStr = (this.raw || 0).toString(); let num = parseFloat(rawStr.replace(/,/g, '')); return isNaN(num) ? '' : num.toLocaleString('en-US', {minimumFractionDigits: 2, maximumFractionDigits: 2}); }, set display(val) { this.raw = (val || '').toString().replace(/,/g, ''); $wire.updateRow({{ $index }}, 'harga_jual_2', this.raw); } }">
                                    <input type="text" x-model.lazy="display" @focus="focused = true; $nextTick(() => $el.select())" @blur="focused = false" class="pos-input pos-grid-input" style="text-align: right;" 
                                           x-on:keydown.space.prevent="openCalc($event)">
                                </div>
                            @else
                                <div style="text-align: right; padding: 0.375rem 0.5rem; color: #6b7280;" class="dark:text-gray-400">{{ number_format($item['harga_jual_2'] ?? 0, 2) }}</div>
                            @endif
                        </td>
                        @endif
                        @if(in_array('margin_gol_2', $visibleColumns))
                        <td class="pos-grid-td dark:bg-gray-800" style="padding: 0.25rem; background-color: #f9fafb;">
                            @if(auth()->user()->hasCustomAuthorization('UPDATE_SELLING_PRICE'))
                                <input type="number" step="any" class="pos-input pos-grid-input {{ ($item['margin_gol_2'] ?? 0) < 0 ? 'text-red-500' : 'text-green-600' }} font-medium" style="text-align: right; width: 100%;" 
                                       x-data="{ val: @entangle('cart.' . $index . '.margin_gol_2') }"
                                       x-init="$el.value = val ?? 0"
                                       x-effect="let v = val ?? 0; if (document.activeElement !== $el) $el.value = v"
                                       @change="$wire.updateRow({{ $index }}, 'margin_gol_2', $el.value)"
                                       x-on:keydown.space.prevent="openCalc($event)">
                            @else
                                <div style="text-align: right; padding: 0.375rem 0.5rem;" class="{{ ($item['margin_gol_2'] ?? 0) < 0 ? 'text-red-500' : 'text-green-600' }} font-medium">{{ number_format($item['margin_gol_2'] ?? 0, 2) }}</div>
                            @endif
                        </td>
                        @endif
                        
                        @if(in_array('harga_jual_3', $visibleColumns))
                        <td class="pos-grid-td" style="padding: 0.25rem;">
                            @if(auth()->user()->hasCustomAuthorization('UPDATE_SELLING_PRICE'))
                                <div x-data="{ raw: @entangle('cart.' . $index . '.harga_jual_3'), focused: false, get display() { if (this.focused) return this.raw; let rawStr = (this.raw || 0).toString(); let num = parseFloat(rawStr.replace(/,/g, '')); return isNaN(num) ? '' : num.toLocaleString('en-US', {minimumFractionDigits: 2, maximumFractionDigits: 2}); }, set display(val) { this.raw = (val || '').toString().replace(/,/g, ''); $wire.updateRow({{ $index }}, 'harga_jual_3', this.raw); } }">
                                    <input type="text" x-model.lazy="display" @focus="focused = true; $nextTick(() => $el.select())" @blur="focused = false" class="pos-input pos-grid-input" style="text-align: right;" 
                                           x-on:keydown.space.prevent="openCalc($event)">
                                </div>
                            @else
                                <div style="text-align: right; padding: 0.375rem 0.5rem; color: #6b7280;" class="dark:text-gray-400">{{ number_format($item['harga_jual_3'] ?? 0, 2) }}</div>
                            @endif
                        </td>
                        @endif
                        @if(in_array('margin_gol_3', $visibleColumns))
                        <td class="pos-grid-td dark:bg-gray-800" style="padding: 0.25rem; background-color: #f9fafb;">
                            @if(auth()->user()->hasCustomAuthorization('UPDATE_SELLING_PRICE'))
                                <input type="number" step="any" class="pos-input pos-grid-input {{ ($item['margin_gol_3'] ?? 0) < 0 ? 'text-red-500' : 'text-green-600' }} font-medium" style="text-align: right; width: 100%;" 
                                       x-data="{ val: @entangle('cart.' . $index . '.margin_gol_3') }"
                                       x-init="$el.value = val ?? 0"
                                       x-effect="let v = val ?? 0; if (document.activeElement !== $el) $el.value = v"
                                       @change="$wire.updateRow({{ $index }}, 'margin_gol_3', $el.value)"
                                       x-on:keydown.space.prevent="openCalc($event)">
                            @else
                                <div style="text-align: right; padding: 0.375rem 0.5rem;" class="{{ ($item['margin_gol_3'] ?? 0) < 0 ? 'text-red-500' : 'text-green-600' }} font-medium">{{ number_format($item['margin_gol_3'] ?? 0, 2) }}</div>
                            @endif
                        </td>
                        @endif
                        @foreach([1, 2, 3] as $tier)
                            @if(in_array('discount_' . $tier, $visibleColumns))
                            <td class="pos-grid-td" style="padding: 0.25rem;">
                                <div style="display: flex; align-items: center; gap: 2px;"
                                     x-data="{ 
                                         raw: @entangle('cart.' . $index . '.discount_' . $tier),
                                         type: @entangle('cart.' . $index . '.discount_' . $tier . '_type'),
                                         focused: false,
                                         get display() {
                                             if (this.focused) return this.raw;
                                             let val = parseFloat((this.raw || 0).toString().replace(/,/g, ''));
                                             if (isNaN(val) || val === 0) return (this.focused ? '' : '0');
                                             if (this.type === 'nominal') {
                                                 return val.toLocaleString('en-US', {minimumFractionDigits: 0, maximumFractionDigits: 2});
                                             }
                                             return val.toString();
                                         },
                                         set display(val) {
                                             let clean = (val || '').toString().replace(/,/g, '');
                                             this.raw = clean;
                                             $wire.updateRow({{ $index }}, 'discount_{{ $tier }}', clean);
                                         }
                                     }">
                                    <input type="text" x-model.lazy="display"
                                           @focus="focused = true; $nextTick(() => $el.select())"
                                           @blur="focused = false"
                                           id="dis{{ $tier }}-{{ $index }}" 
                                           class="pos-input pos-grid-input" 
                                           style="text-align: right; width: 100%; min-width: 44px;" 
                                           x-on:keydown.space.prevent="openCalc($event)">
                                    <button type="button" 
                                            wire:click="toggleDiscountType({{ $index }}, {{ $tier }})" 
                                            style="padding: 2px 4px; font-size: 0.7rem; font-weight: 700; border-radius: 4px; border: 1px solid #cbd5e1; cursor: pointer; flex-shrink: 0;"
                                            :class="type === 'nominal' ? 'bg-amber-100 text-amber-800 border-amber-300 dark:bg-amber-900/40 dark:text-amber-300' : 'bg-blue-100 text-blue-800 border-blue-300 dark:bg-blue-900/40 dark:text-blue-300'"
                                            title="Klik untuk ubah jenis diskon (% atau Rp)">
                                        <span x-text="type === 'nominal' ? 'Rp' : '%'"></span>
                                    </button>
                                </div>
                            </td>
                            @endif
                        @endforeach
                        <td class="pos-grid-td" style="text-align: right; font-weight: 600; color: #111827;" class="dark:text-gray-100">
                            @if($enable_edit_total)
                                <input type="number" step="any" id="subtotal-input-{{ $index }}" 
                                       class="pos-input font-bold" style="text-align: right; width: 100%;" 
                                       x-data="{ val: @entangle('cart.' . $index . '.subtotal') }"
                                       x-init="$el.value = val ?? 0"
                                       x-effect="let v = val ?? 0; if (document.activeElement !== $el) $el.value = v"
                                       @change="$wire.updateRow({{ $index }}, 'subtotal', $el.value)"
                                       onfocus="this.select()"
                                       x-on:keydown.space.prevent="openCalc($event)"
                                       @keydown.arrow-down.prevent="let next = document.getElementById('subtotal-input-{{ $index + 1 }}'); if (next) { next.focus(); $nextTick(() => next.select()); }"
                                       @keydown.arrow-up.prevent="let prev = document.getElementById('subtotal-input-{{ $index - 1 }}'); if (prev) { prev.focus(); $nextTick(() => prev.select()); }">
                            @else
                                {{ number_format($item['subtotal'], 2) }}
                            @endif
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
                        <td colspan="10" style="text-align: center; padding: 3rem; color: #6b7280; font-style: italic;" class="dark:text-gray-400">
                            Belum ada barang. Silakan pilih PO atau scan produk untuk penerimaan langsung.
                        </td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>

    <!-- Footer Summary & Actions -->
    <div style="padding: 1rem; padding-right: 4.5rem; border-top: 1px solid #e5e7eb; display: flex; flex-wrap: wrap; justify-content: space-between; align-items: center; gap: 1rem;" class="bg-gray-50 dark:bg-gray-800 dark:border-gray-700">
        
        <!-- Actions Button -->
        <div style="display: flex; gap: 0.5rem; align-items: center; flex-wrap: wrap;">
            @if(!$readOnly)
                <button wire:click="save" wire:loading.attr="disabled" wire:target="save" style="background-color: #10b981; color: white; padding: 0.5rem 1rem; border-radius: 0.375rem; font-weight: 600; font-size: 0.875rem; border: none; cursor: pointer; display: flex; align-items: center; gap: 0.5rem;" class="hover:bg-emerald-600 transition-colors disabled:opacity-50 disabled:cursor-not-allowed">
                    <svg wire:loading.remove wire:target="save" xmlns="http://www.w3.org/2000/svg" width="16" height="16" fill="currentColor" viewBox="0 0 16 16"><path d="M2 1a2 2 0 0 0-2 2v10a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V4.207a1 1 0 0 0-.293-.707l-2.5-2.5A1 1 0 0 0 10.5 1H2zm1 2h7.086L12 4.914V13H3V3z"/><path d="M4 4h5v2H4V4zm0 5h8v4H4V9z"/></svg>
                    <span wire:loading.remove wire:target="save">SIMPAN</span>
                    <span wire:loading wire:target="save">Menyimpan...</span>
                </button>
            @endif
            <a href="{{ route('filament.admin.resources.goods-receipts.index') }}" style="background-color: #fff; color: #374151; padding: 0.5rem 1rem; border-radius: 0.375rem; font-weight: 500; font-size: 0.875rem; border: 1px solid #d1d5db; text-decoration: none; display: flex; align-items: center; gap: 0.5rem;" class="hover:bg-gray-50 dark:bg-gray-700 dark:text-gray-200 dark:border-gray-600 dark:hover:bg-gray-600 transition-colors">
                {{ $readOnly ? 'Kembali' : 'Batal' }}
            </a>
            @if(!$readOnly)
                <label class="flex items-center gap-2 text-sm text-gray-700 dark:text-gray-300 ml-2 cursor-pointer whitespace-nowrap">
                    <input type="checkbox" wire:model="cetak_nota" class="rounded text-blue-600">
                    Cetak Nota setelah simpan
                </label>
            @endif
        </div>
        
        <!-- Totals -->
        <div style="display: flex; align-items: center; gap: 1.25rem; flex-wrap: wrap; margin-left: auto;">
            <div style="display: flex; flex-direction: column; align-items: flex-start; gap: 0.25rem;">
                <label style="font-size: 0.7rem; font-weight: 700; text-transform: uppercase; color: #4b5563;" class="dark:text-gray-400">Model Pajak Faktur</label>
                <select wire:model.live="tax_type" class="pos-input font-bold" style="padding: 0.25rem 0.5rem; font-size: 0.825rem; border-color: #3b82f6; min-width: 14rem;">
                    <option value="include">Include PPN (Harga Sudah Termasuk PPN)</option>
                    <option value="exclude">Exclude PPN (Harga Belum PPN / Tambah PPN)</option>
                    <option value="non_tax">Non-PPN (Bebas PPN / Supplier Non-PKP)</option>
                </select>
            </div>

            <div style="text-align: right; min-width: max-content;">
                <div style="color: #6b7280; font-size: 0.7rem; text-transform: uppercase; font-weight: 600; letter-spacing: 0.05em;" class="dark:text-gray-400">Total Baris / Qty</div>
                <div style="font-weight: 600; font-size: 0.95rem; color: #374151;" class="dark:text-gray-200">{{ $totalLines }} Items / {{ number_format($totalQty, 0) }} Pcs</div>
            </div>

            <div style="text-align: right; min-width: max-content;">
                <div style="color: #6b7280; font-size: 0.7rem; text-transform: uppercase; font-weight: 600; letter-spacing: 0.05em;" class="dark:text-gray-400">
                    {{ $tax_type === 'include' ? 'Subtotal (+PPN)' : ($tax_type === 'exclude' ? 'Subtotal DPP' : 'Subtotal') }}
                </div>
                <div style="font-weight: 600; font-size: 0.95rem; color: #374151;" class="dark:text-gray-200">Rp {{ number_format($subtotal, 2) }}</div>
            </div>

            @if($totalItemDiscount > 0)
                <div style="text-align: right; min-width: max-content; background: #eff6ff; padding: 0.25rem 0.5rem; border-radius: 4px; border: 1px solid #bfdbfe;" class="dark:bg-blue-950/30 dark:border-blue-900" title="Total potongan harga dari diskon baris barang">
                    <div style="color: #2563eb; font-size: 0.65rem; text-transform: uppercase; font-weight: 700;" class="dark:text-blue-400">Total Diskon Item</div>
                    <div style="font-weight: 700; font-size: 0.85rem; color: #1d4ed8;" class="dark:text-blue-300">- Rp {{ number_format($totalItemDiscount, 2) }}</div>
                </div>
            @endif

            <div style="text-align: right; min-width: max-content;">
                <div style="color: #6b7280; font-size: 0.7rem; text-transform: uppercase; font-weight: 600; letter-spacing: 0.05em;" class="dark:text-gray-400" title="Diskon tambahan nota/faktur (misal KAMIS PROMO MTI)">Diskon Faktur</div>
                <div class="flex items-center justify-end gap-1">
                    <select wire:model.live="discount_subtotal_type" class="pos-input" style="width: 3.5rem; padding: 0.125rem 0.25rem;">
                        <option value="nominal">Rp</option>
                        <option value="percent">%</option>
                    </select>
                    <input onfocus="this.select()" type="number" wire:model.live="discount_subtotal" class="pos-input" style="width: 5.5rem; padding: 0.125rem 0.25rem; text-align: right;">
                </div>
            </div>

            @if($tax_type === 'include')
                <div style="text-align: right; min-width: max-content; background: #f8fafc; padding: 0.25rem 0.5rem; border-radius: 4px; border: 1px dashed #cbd5e1;" class="dark:bg-gray-800 dark:border-gray-700">
                    <div style="color: #6b7280; font-size: 0.65rem; text-transform: uppercase; font-weight: 600;" class="dark:text-gray-400">DPP Netto</div>
                    <div style="font-weight: 600; font-size: 0.85rem; color: #475569;" class="dark:text-gray-300">Rp {{ number_format($dpp_amount, 2) }}</div>
                </div>
                <div style="text-align: right; min-width: max-content; background: #f8fafc; padding: 0.25rem 0.5rem; border-radius: 4px; border: 1px dashed #cbd5e1;" class="dark:bg-gray-800 dark:border-gray-700">
                    <div style="color: #6b7280; font-size: 0.65rem; text-transform: uppercase; font-weight: 600;" class="dark:text-gray-400">PPN ({{ (float)($taxRate ?? 11) }}%)</div>
                    <div style="font-weight: 600; font-size: 0.85rem; color: #166534;" class="dark:text-emerald-400">Rp {{ number_format($tax_amount, 2) }}</div>
                </div>
            @elseif($tax_type === 'exclude')
                <div style="text-align: right; min-width: max-content;">
                    <div style="color: #6b7280; font-size: 0.7rem; text-transform: uppercase; font-weight: 600; letter-spacing: 0.05em;" class="dark:text-gray-400">DPP Netto</div>
                    <div style="font-weight: 600; font-size: 0.95rem; color: #374151;" class="dark:text-gray-200">Rp {{ number_format($dpp_amount, 2) }}</div>
                </div>
                <div style="text-align: right; min-width: max-content;">
                    <div style="color: #6b7280; font-size: 0.7rem; text-transform: uppercase; font-weight: 600; letter-spacing: 0.05em;" class="dark:text-gray-400">PPN ({{ (float)($taxRate ?? 11) }}%)</div>
                    <div class="flex items-center justify-end gap-1">
                        <span style="font-size: 0.75rem; color: #6b7280;">Rp</span>
                        <input onfocus="this.select()" type="number" wire:model.live="tax_amount" class="pos-input" style="width: 6rem; padding: 0.125rem 0.25rem; text-align: right; border-style: dashed; background: transparent;">
                    </div>
                </div>
            @endif

            <div style="text-align: right; min-width: max-content; background-color: rgba(37, 99, 235, 0.08); padding: 0.35rem 0.75rem; border-radius: 0.5rem; border: 1px solid rgba(37, 99, 235, 0.25);" class="dark:bg-blue-950/40 dark:border-blue-800/50">
                <div style="color: #4b5563; font-size: 0.7rem; text-transform: uppercase; font-weight: 700; letter-spacing: 0.05em;" class="dark:text-blue-300">Grand Total</div>
                <div style="font-weight: 800; font-size: 1.4rem; color: #1d4ed8; white-space: nowrap;" class="dark:text-blue-400">Rp {{ number_format($grandTotal, 2) }}</div>
            </div>
        </div>
    </div>

<style>
    .pos-dropdown-bg { background-color: #ffffff !important; }
    .dark .pos-dropdown-bg { background-color: #1f2937 !important; border-color: #374151 !important; }
    .dark .pos-dropdown-bg .dark\:text-gray-200 { color: #e5e7eb !important; }
    .dark .pos-dropdown-bg .dark\:text-gray-400 { color: #9ca3af !important; }
    .tax-confirm-card { background-color: #ffffff; color: #111827; border: 1px solid #e5e7eb; }
    .tax-confirm-footer { background-color: #f9fafb; border-top: 1px solid #e5e7eb; }
    .tax-confirm-box { background-color: #f8fafc; border: 1px dashed #cbd5e1; }
    .tax-confirm-cancel { background-color: #ffffff; color: #374151; border: 1px solid #d1d5db; }
    .tax-confirm-subtext { color: #4b5563; }
    .tax-confirm-note { color: #6b7280; }
    .dark .tax-confirm-card { background-color: #1f2937; color: #f9fafb; border-color: #374151; }
    .dark .tax-confirm-footer { background-color: #111827; border-top-color: #374151; }
    .dark .tax-confirm-box { background-color: #111827; border-color: #4b5563; }
    .dark .tax-confirm-cancel { background-color: #374151; color: #e5e7eb; border-color: #4b5563; }
    .dark .tax-confirm-subtext { color: #d1d5db; }
    .dark .tax-confirm-note { color: #9ca3af; }
</style>

<!-- Modal Konfirmasi Ubah Status PPN -->
<div
    x-data="{
        open: false,
        index: null,
        name: '',
        isTaxable: true,
        submitting: false,
        async confirmChange() {
            if (this.index === null || this.submitting) return;
            this.submitting = true;
            try {
                await $wire.toggleItemTaxable(this.index);
            } finally {
                this.submitting = false;
                this.open = false;
            }
        }
    }"
    x-on:open-tax-confirm.window="index = $event.detail.index; name = $event.detail.name; isTaxable = $event.detail.isTaxable; submitting = false; open = true;"
    x-on:keydown.escape.window="if (open && !submitting) open = false"
>
    <template x-teleport="body">
        <div
            x-show="open"
            x-cloak
            style="position: fixed; top: 0; right: 0; bottom: 0; left: 0; z-index: 99999; background-color: rgba(15, 23, 42, 0.55); backdrop-filter: blur(4px);"
        >
            <div style="min-height: 100vh; width: 100%; display: flex; align-items: center; justify-content: center; padding: 1rem; box-sizing: border-box;">
                <div
                    x-show="open"
                    x-transition.opacity.duration.150ms
                    x-on:click.outside="if (!submitting) open = false"
                    class="tax-confirm-card"
                    style="width: 100%; max-width: 420px; border-radius: 14px; box-shadow: 0 25px 50px -12px rgba(0,0,0,0.35); overflow: hidden;"
                >
                    <div style="padding: 1.25rem 1.25rem 1rem 1.25rem;">
                        <div style="display: flex; align-items: flex-start; gap: 0.875rem;">
                            <div style="flex-shrink: 0; width: 40px; height: 40px; border-radius: 10px; display: flex; align-items: center; justify-content: center; background-color: #eff6ff; color: #2563eb; border: 1px solid #bfdbfe;">
                                <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" style="width: 22px; height: 22px;">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M7.5 21 3 16.5m0 0L7.5 12M3 16.5h13.5m0-13.5L21 7.5m0 0L16.5 12M21 7.5H7.5" />
                                </svg>
                            </div>
                            <div style="flex: 1; min-width: 0;">
                                <h3 style="margin: 0; font-size: 1rem; font-weight: 700; line-height: 1.4;">
                                    Ubah Status PPN Produk
                                </h3>
                                <p class="tax-confirm-subtext" style="margin: 0.25rem 0 0 0; font-size: 0.825rem; line-height: 1.4; word-break: break-word;" x-text="name"></p>
                            </div>
                        </div>

                        <div class="tax-confirm-box" style="margin-top: 1rem; padding: 0.75rem; border-radius: 10px; display: flex; align-items: center; justify-content: center; gap: 0.75rem;">
                            <span
                                style="font-size: 0.75rem; font-weight: 800; padding: 3px 10px; border-radius: 6px; letter-spacing: 0.03em;"
                                x-bind:style="isTaxable ? 'background-color: #dcfce7; color: #166534; border: 1px solid #bbf7d0;' : 'background-color: #f1f5f9; color: #475569; border: 1px solid #cbd5e1;'"
                                x-text="isTaxable ? 'PPN' : 'NonPPN'"
                            ></span>
                            <span style="font-size: 0.9rem; font-weight: 700; color: #9ca3af;">→</span>
                            <span
                                style="font-size: 0.75rem; font-weight: 800; padding: 3px 10px; border-radius: 6px; letter-spacing: 0.03em;"
                                x-bind:style="!isTaxable ? 'background-color: #dcfce7; color: #166534; border: 1px solid #bbf7d0;' : 'background-color: #f1f5f9; color: #475569; border: 1px solid #cbd5e1;'"
                                x-text="!isTaxable ? 'PPN' : 'NonPPN'"
                            ></span>
                        </div>

                        <p class="tax-confirm-note" style="margin: 0.75rem 0 0 0; font-size: 0.75rem; line-height: 1.45;">
                            Hanya status aktif PPN pada master produk &amp; keranjang yang diubah. Harga beli, harga jual, diskon, margin, dan subtotal tidak akan berubah.
                        </p>
                    </div>

                    <div class="tax-confirm-footer" style="padding: 0.75rem 1.25rem; display: flex; justify-content: flex-end; gap: 0.5rem;">
                        <button
                            type="button"
                            x-on:click="open = false"
                            x-bind:disabled="submitting"
                            class="tax-confirm-cancel"
                            style="padding: 0.45rem 0.95rem; font-size: 0.825rem; font-weight: 600; border-radius: 8px; cursor: pointer;"
                        >
                            Batal
                        </button>
                        <button
                            type="button"
                            x-on:click="confirmChange()"
                            x-bind:disabled="submitting"
                            style="padding: 0.45rem 1rem; font-size: 0.825rem; font-weight: 700; border-radius: 8px; cursor: pointer; border: none; background-color: #059669; color: #ffffff;"
                        >
                            <span x-show="!submitting">Ya, Ubah Status</span>
                            <span x-show="submitting">Menyimpan...</span>
                        </button>
                    </div>
                </div>
            </div>
        </div>
    </template>
</div>
</div>



