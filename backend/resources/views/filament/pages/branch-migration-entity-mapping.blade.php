<x-filament-panels::page>
    @php
        $stats = $this->summaryStats;
        $supplierOpts = $this->supplierOptions;
        $categoryOpts = $this->categoryOptions;
        $subCategoryOpts = $this->subCategoryOptions;
        $supPaginated = $this->paginatedSuppliers;
        $catPaginated = $this->paginatedCategories;
    @endphp

    <div style="display:flex;flex-direction:column;gap:1rem;">
        {{-- Crash-Safe Auto-Save Info Banner --}}
        <div style="border:1px solid #38bdf8;background:rgba(14,165,233,0.07);border-radius:0.75rem;padding:0.9rem 1.15rem;display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:0.75rem;">
            <div>
                <div style="font-weight:800;font-size:0.9rem;color:#0369a1;">
                    ⚡ Mode Pemetaan Bertahap &amp; Auto-Save Instan (Aman dari Mati Lampu / Putus Koneksi)
                </div>
                <div style="font-size:0.78rem;color:#475569;margin-top:0.2rem;">
                    Sesi: <strong>{{ $record->file_name }}</strong> ({{ $record->branch?->name }}) &bull;
                    Setiap kali Anda memilih Supplier Master, Kategori, atau klik <strong>Simpan Baris / Simpan Halaman Ini</strong>, data langsung tersimpan permanen ke database.
                </div>
            </div>
            @if($lastSavedMessage)
                <div style="padding:0.35rem 0.75rem;border-radius:9999px;background:#dcfce7;border:1px solid #86efac;color:#15803d;font-size:0.76rem;font-weight:700;">
                    ✓ {{ $lastSavedMessage }}
                </div>
            @endif
        </div>

        {{-- Summary Stat Cards & Tab Switcher --}}
        <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:0.75rem;">
            <button type="button" wire:click="$set('activeTab', 'suppliers')"
                style="text-align:left;padding:0.85rem 1rem;border-radius:0.75rem;cursor:pointer;border:2px solid {{ $activeTab === 'suppliers' ? '#0284c7' : '#cbd5e1' }};background:{{ $activeTab === 'suppliers' ? 'rgba(2,132,199,0.08)' : '#ffffff' }};">
                <div style="font-size:0.75rem;font-weight:800;color:#0369a1;text-transform:uppercase;">1. Pemetaan Supplier &amp; Sub-Divisi</div>
                <div style="font-size:1.35rem;font-weight:800;color:#0f172a;margin-top:0.2rem;">
                    {{ $stats['saved_suppliers'] }} / {{ $stats['total_suppliers'] }} <span style="font-size:0.8rem;font-weight:600;color:#16a34a;">Tersimpan</span>
                </div>
                <div style="font-size:0.74rem;color:#64748b;margin-top:0.15rem;">
                    Belum disimpan: <strong style="color:#d97706;">{{ $stats['unsaved_suppliers'] }}</strong> &bull;
                    Akan buat baru: <strong style="color:#dc2626;">{{ $stats['create_new_suppliers'] }}</strong>
                </div>
            </button>

            <button type="button" wire:click="$set('activeTab', 'categories')"
                style="text-align:left;padding:0.85rem 1rem;border-radius:0.75rem;cursor:pointer;border:2px solid {{ $activeTab === 'categories' ? '#7c3aed' : '#cbd5e1' }};background:{{ $activeTab === 'categories' ? 'rgba(124,58,237,0.08)' : '#ffffff' }};">
                <div style="font-size:0.75rem;font-weight:800;color:#6d28d9;text-transform:uppercase;">2. Pemetaan Kategori &amp; Sub-Kategori</div>
                <div style="font-size:1.35rem;font-weight:800;color:#0f172a;margin-top:0.2rem;">
                    {{ $stats['saved_categories'] }} / {{ $stats['total_categories'] }} <span style="font-size:0.8rem;font-weight:600;color:#16a34a;">Tersimpan</span>
                </div>
                <div style="font-size:0.74rem;color:#64748b;margin-top:0.15rem;">
                    Belum disimpan: <strong style="color:#d97706;">{{ $stats['unsaved_categories'] }}</strong>
                </div>
            </button>
        </div>

        {{-- Search, Filter & Per-Page Bar --}}
        <div style="display:flex;flex-wrap:wrap;gap:0.75rem;align-items:center;justify-content:space-between;padding:0.85rem 1rem;background:#ffffff;border:1px solid #e2e8f0;border-radius:0.75rem;">
            <div style="display:flex;flex-wrap:wrap;gap:0.65rem;align-items:center;flex:1;">
                <input type="text" wire:model.live.debounce.300ms="search"
                    placeholder="🔍 Cari nama supplier / kategori lama atau target master..."
                    style="min-width:280px;flex:1;padding:0.45rem 0.75rem;border:1px solid #cbd5e1;border-radius:0.5rem;font-size:0.84rem;color:#0f172a;background:#f8fafc;" />

                <select wire:model.live="statusFilter"
                    style="padding:0.45rem 0.75rem;border:1px solid #cbd5e1;border-radius:0.5rem;font-size:0.84rem;color:#0f172a;background:#f8fafc;">
                    <option value="all">Semua Status</option>
                    <option value="unmapped">⚠️ Belum Disimpan ke DB</option>
                    @if($activeTab === 'suppliers')
                        <option value="create_new">🆕 Terdeteksi Supplier Baru</option>
                    @endif
                    <option value="mapped">✓ Sudah Tersimpan</option>
                </select>

                <select wire:model.live="perPage"
                    style="padding:0.45rem 0.75rem;border:1px solid #cbd5e1;border-radius:0.5rem;font-size:0.84rem;color:#0f172a;background:#f8fafc;">
                    <option value="10">10 / halaman</option>
                    <option value="15">15 / halaman</option>
                    <option value="25">25 / halaman</option>
                    <option value="50">50 / halaman</option>
                </select>
            </div>

            @if($activeTab === 'suppliers')
                <div style="display:flex;gap:0.5rem;flex-wrap:wrap;">
                    <button type="button" wire:click="saveCurrentSupplierPage(false)"
                        style="padding:0.48rem 0.9rem;border-radius:0.5rem;background:#0284c7;color:#fff;font-size:0.82rem;font-weight:700;border:none;cursor:pointer;">
                        💾 Simpan Halaman Ini
                    </button>
                    @if($supPaginated['page'] < $supPaginated['total_pages'])
                        <button type="button" wire:click="saveCurrentSupplierPage(true)"
                            style="padding:0.48rem 0.9rem;border-radius:0.5rem;background:#16a34a;color:#fff;font-size:0.82rem;font-weight:700;border:none;cursor:pointer;">
                            💾 Simpan &amp; Lanjut Hal. {{ $supPaginated['page'] + 1 }} →
                        </button>
                    @endif
                </div>
            @else
                <div style="display:flex;gap:0.5rem;flex-wrap:wrap;">
                    <button type="button" wire:click="saveCurrentCategoryPage(false)"
                        style="padding:0.48rem 0.9rem;border-radius:0.5rem;background:#7c3aed;color:#fff;font-size:0.82rem;font-weight:700;border:none;cursor:pointer;">
                        💾 Simpan Halaman Ini
                    </button>
                    @if($catPaginated['page'] < $catPaginated['total_pages'])
                        <button type="button" wire:click="saveCurrentCategoryPage(true)"
                            style="padding:0.48rem 0.9rem;border-radius:0.5rem;background:#16a34a;color:#fff;font-size:0.82rem;font-weight:700;border:none;cursor:pointer;">
                            💾 Simpan &amp; Lanjut Hal. {{ $catPaginated['page'] + 1 }} →
                        </button>
                    @endif
                </div>
            @endif
        </div>

        {{-- TAB 1: SUPPLIER MAPPING TABLE --}}
        @if($activeTab === 'suppliers')
            <div style="background:#ffffff;border:1px solid #cbd5e1;border-radius:0.75rem;overflow-x:auto;">
                <table style="width:100%;border-collapse:collapse;font-size:0.83rem;">
                    <thead>
                        <tr style="background:#0f172a;color:#ffffff;text-align:left;">
                            <th style="padding:10px 12px;width:26%;">Supplier Cabang Lama (Excel)</th>
                            <th style="padding:10px 12px;width:16%;">Tindakan</th>
                            <th style="padding:10px 12px;width:30%;">Supplier Master / Nama Baru Standar</th>
                            <th style="padding:10px 12px;width:16%;">Sub-Divisi (Opsional)</th>
                            <th style="padding:10px 12px;width:12%;text-align:center;">Status / Simpan</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse($supPaginated['items'] as $key => $row)
                            <tr wire:key="sup-{{ $key }}" style="border-top:1px solid #e2e8f0;background:{{ !empty($row['is_saved']) ? 'rgba(22,163,74,0.03)' : 'rgba(245,158,11,0.04)' }};">
                                <td style="padding:10px 12px;vertical-align:top;">
                                    <div style="font-weight:700;color:#0f172a;">{{ $row['raw_supplier'] }}</div>
                                    <div style="font-size:0.74rem;color:#64748b;margin-top:2px;">
                                        <strong>{{ $row['item_count'] }}</strong> produk baru
                                        @if(!empty($row['is_consignment']))
                                            &bull; <span style="color:#b45309;font-weight:700;">Konsinyasi (Non-PO)</span>
                                        @endif
                                    </div>
                                </td>

                                <td style="padding:10px 12px;vertical-align:top;">
                                    <select wire:model.live="supplierDrafts.{{ $key }}.mode"
                                        wire:change="saveSingleSupplier('{{ $key }}')"
                                        style="width:100%;padding:0.4rem 0.55rem;border:1px solid #cbd5e1;border-radius:0.45rem;font-size:0.8rem;background:#fff;color:#0f172a;">
                                        <option value="EXISTING">Gunakan Master</option>
                                        <option value="CREATE_CLEAN">+ Buat Supplier Baru</option>
                                    </select>
                                </td>

                                <td style="padding:10px 12px;vertical-align:top;">
                                    @if(($row['mode'] ?? 'EXISTING') !== 'CREATE_CLEAN')
                                        <select wire:model="supplierDrafts.{{ $key }}.target_supplier_id"
                                            wire:change="saveSingleSupplier('{{ $key }}')"
                                            style="width:100%;padding:0.4rem 0.55rem;border:1px solid #94a3b8;border-radius:0.45rem;font-size:0.8rem;background:#fff;color:#0f172a;">
                                            <option value="">-- Pilih Supplier Master Global --</option>
                                            @foreach($supplierOpts as $sId => $sName)
                                                <option value="{{ $sId }}">{{ $sName }}</option>
                                            @endforeach
                                        </select>
                                    @else
                                        <input type="text"
                                            wire:model.blur="supplierDrafts.{{ $key }}.clean_new_name"
                                            wire:change="saveSingleSupplier('{{ $key }}')"
                                            placeholder="Nama supplier baru yang bersih..."
                                            style="width:100%;padding:0.4rem 0.55rem;border:1px solid #f59e0b;border-radius:0.45rem;font-size:0.8rem;background:#fffbeb;color:#0f172a;" />
                                        <div style="font-size:0.7rem;color:#b45309;margin-top:2px;">
                                            Pastikan belum ada di Master sebelum buat baru (bisa ganti ke "Gunakan Master").
                                        </div>
                                    @endif
                                </td>

                                <td style="padding:10px 12px;vertical-align:top;">
                                    <input type="text"
                                        wire:model.blur="supplierDrafts.{{ $key }}.division_name"
                                        wire:change="saveSingleSupplier('{{ $key }}')"
                                        placeholder="Tanpa Sub-Divisi"
                                        style="width:100%;padding:0.4rem 0.55rem;border:1px solid #cbd5e1;border-radius:0.45rem;font-size:0.8rem;background:#fff;color:#0f172a;" />
                                </td>

                                <td style="padding:10px 12px;vertical-align:top;text-align:center;">
                                    @if(!empty($row['is_saved']))
                                        <span style="display:inline-block;padding:3px 8px;border-radius:9999px;background:#dcfce7;color:#15803d;font-size:0.73rem;font-weight:700;">
                                            ✓ Tersimpan
                                        </span>
                                    @else
                                        <button type="button" wire:click="saveSingleSupplier('{{ $key }}')"
                                            style="padding:4px 10px;border-radius:0.4rem;background:#f59e0b;color:#fff;font-size:0.74rem;font-weight:700;border:none;cursor:pointer;">
                                            Simpan
                                        </button>
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="5" style="padding:1.5rem;text-align:center;color:#64748b;">
                                    Tidak ada grup supplier produk baru yang cocok dengan filter saat ini.
                                </td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>

            {{-- Supplier Pagination Footer --}}
            <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:0.75rem;padding:0.65rem 1rem;background:#ffffff;border:1px solid #e2e8f0;border-radius:0.75rem;font-size:0.82rem;color:#475569;">
                <div>
                    Menampilkan <strong>{{ $supPaginated['from'] }}–{{ $supPaginated['to'] }}</strong> dari <strong>{{ $supPaginated['total'] }}</strong> grup supplier unik
                    (Halaman <strong>{{ $supPaginated['page'] }}</strong> dari <strong>{{ $supPaginated['total_pages'] }}</strong>)
                </div>
                <div style="display:flex;gap:0.4rem;align-items:center;">
                    <button type="button" wire:click="setSupplierPage({{ max(1, $supPaginated['page'] - 1) }})"
                        @disabled($supPaginated['page'] <= 1)
                        style="padding:0.35rem 0.75rem;border:1px solid #cbd5e1;border-radius:0.45rem;background:{{ $supPaginated['page'] <= 1 ? '#f1f5f9' : '#fff' }};cursor:{{ $supPaginated['page'] <= 1 ? 'not-allowed' : 'pointer' }};">
                        « Sebelumnya
                    </button>
                    @for($p = max(1, $supPaginated['page'] - 2); $p <= min($supPaginated['total_pages'], $supPaginated['page'] + 2); $p++)
                        <button type="button" wire:click="setSupplierPage({{ $p }})"
                            style="padding:0.35rem 0.65rem;border:1px solid {{ $p === $supPaginated['page'] ? '#0284c7' : '#cbd5e1' }};border-radius:0.45rem;background:{{ $p === $supPaginated['page'] ? '#0284c7' : '#fff' }};color:{{ $p === $supPaginated['page'] ? '#fff' : '#0f172a' }};font-weight:700;cursor:pointer;">
                            {{ $p }}
                        </button>
                    @endfor
                    <button type="button" wire:click="setSupplierPage({{ min($supPaginated['total_pages'], $supPaginated['page'] + 1) }})"
                        @disabled($supPaginated['page'] >= $supPaginated['total_pages'])
                        style="padding:0.35rem 0.75rem;border:1px solid #cbd5e1;border-radius:0.45rem;background:{{ $supPaginated['page'] >= $supPaginated['total_pages'] ? '#f1f5f9' : '#fff' }};cursor:{{ $supPaginated['page'] >= $supPaginated['total_pages'] ? 'not-allowed' : 'pointer' }};">
                        Berikutnya »
                    </button>
                </div>
            </div>
        @endif

        {{-- TAB 2: CATEGORY MAPPING TABLE --}}
        @if($activeTab === 'categories')
            <datalist id="standard-subcategories-list">
                @foreach($subCategoryOpts as $subOpt)
                    <option value="{{ $subOpt }}"></option>
                @endforeach
            </datalist>

            <div style="background:#ffffff;border:1px solid #cbd5e1;border-radius:0.75rem;overflow-x:auto;">
                <table style="width:100%;border-collapse:collapse;font-size:0.83rem;">
                    <thead>
                        <tr style="background:#0f172a;color:#ffffff;text-align:left;">
                            <th style="padding:10px 12px;width:34%;">Golongan › Sub-Golongan Lama (Excel)</th>
                            <th style="padding:10px 12px;width:28%;">Kategori Master Global</th>
                            <th style="padding:10px 12px;width:26%;">Sub-Kategori Standar</th>
                            <th style="padding:10px 12px;width:12%;text-align:center;">Status / Simpan</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse($catPaginated['items'] as $key => $crow)
                            <tr wire:key="cat-{{ $key }}" style="border-top:1px solid #e2e8f0;background:{{ !empty($crow['is_saved']) ? 'rgba(22,163,74,0.03)' : 'rgba(245,158,11,0.04)' }};">
                                <td style="padding:10px 12px;vertical-align:top;">
                                    <div style="font-weight:700;color:#0f172a;">
                                        {{ $crow['raw_category'] ?: '(Tanpa Golongan)' }}
                                        @if(!empty($crow['raw_sub_category']))
                                            <span style="color:#64748b;">› {{ $crow['raw_sub_category'] }}</span>
                                        @endif
                                    </div>
                                    <div style="font-size:0.74rem;color:#64748b;margin-top:2px;">
                                        <strong>{{ $crow['item_count'] }}</strong> produk baru
                                    </div>
                                </td>

                                <td style="padding:10px 12px;vertical-align:top;">
                                    <select wire:model="categoryDrafts.{{ $key }}.target_category_id"
                                        wire:change="saveSingleCategory('{{ $key }}')"
                                        style="width:100%;padding:0.4rem 0.55rem;border:1px solid #94a3b8;border-radius:0.45rem;font-size:0.8rem;background:#fff;color:#0f172a;">
                                        <option value="">-- Pilih Kategori Master --</option>
                                        @foreach($categoryOpts as $cId => $cName)
                                            <option value="{{ $cId }}">{{ $cName }}</option>
                                        @endforeach
                                    </select>
                                </td>

                                <td style="padding:10px 12px;vertical-align:top;">
                                    <input type="text" list="standard-subcategories-list"
                                        wire:model.blur="categoryDrafts.{{ $key }}.target_sub_category"
                                        wire:change="saveSingleCategory('{{ $key }}')"
                                        placeholder="Ketik / pilih Sub-Kategori..."
                                        style="width:100%;padding:0.4rem 0.55rem;border:1px solid #cbd5e1;border-radius:0.45rem;font-size:0.8rem;background:#fff;color:#0f172a;" />
                                </td>

                                <td style="padding:10px 12px;vertical-align:top;text-align:center;">
                                    @if(!empty($crow['is_saved']))
                                        <span style="display:inline-block;padding:3px 8px;border-radius:9999px;background:#dcfce7;color:#15803d;font-size:0.73rem;font-weight:700;">
                                            ✓ Tersimpan
                                        </span>
                                    @else
                                        <button type="button" wire:click="saveSingleCategory('{{ $key }}')"
                                            style="padding:4px 10px;border-radius:0.4rem;background:#7c3aed;color:#fff;font-size:0.74rem;font-weight:700;border:none;cursor:pointer;">
                                            Simpan
                                        </button>
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="4" style="padding:1.5rem;text-align:center;color:#64748b;">
                                    Tidak ada grup kategori produk baru yang cocok dengan filter saat ini.
                                </td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>

            {{-- Category Pagination Footer --}}
            <div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:0.75rem;padding:0.65rem 1rem;background:#ffffff;border:1px solid #e2e8f0;border-radius:0.75rem;font-size:0.82rem;color:#475569;">
                <div>
                    Menampilkan <strong>{{ $catPaginated['from'] }}–{{ $catPaginated['to'] }}</strong> dari <strong>{{ $catPaginated['total'] }}</strong> grup kategori unik
                    (Halaman <strong>{{ $catPaginated['page'] }}</strong> dari <strong>{{ $catPaginated['total_pages'] }}</strong>)
                </div>
                <div style="display:flex;gap:0.4rem;align-items:center;">
                    <button type="button" wire:click="setCategoryPage({{ max(1, $catPaginated['page'] - 1) }})"
                        @disabled($catPaginated['page'] <= 1)
                        style="padding:0.35rem 0.75rem;border:1px solid #cbd5e1;border-radius:0.45rem;background:{{ $catPaginated['page'] <= 1 ? '#f1f5f9' : '#fff' }};cursor:{{ $catPaginated['page'] <= 1 ? 'not-allowed' : 'pointer' }};">
                        « Sebelumnya
                    </button>
                    @for($p = max(1, $catPaginated['page'] - 2); $p <= min($catPaginated['total_pages'], $catPaginated['page'] + 2); $p++)
                        <button type="button" wire:click="setCategoryPage({{ $p }})"
                            style="padding:0.35rem 0.65rem;border:1px solid {{ $p === $catPaginated['page'] ? '#7c3aed' : '#cbd5e1' }};border-radius:0.45rem;background:{{ $p === $catPaginated['page'] ? '#7c3aed' : '#fff' }};color:{{ $p === $catPaginated['page'] ? '#fff' : '#0f172a' }};font-weight:700;cursor:pointer;">
                            {{ $p }}
                        </button>
                    @endfor
                    <button type="button" wire:click="setCategoryPage({{ min($catPaginated['total_pages'], $catPaginated['page'] + 1) }})"
                        @disabled($catPaginated['page'] >= $catPaginated['total_pages'])
                        style="padding:0.35rem 0.75rem;border:1px solid #cbd5e1;border-radius:0.45rem;background:{{ $catPaginated['page'] >= $catPaginated['total_pages'] ? '#f1f5f9' : '#fff' }};cursor:{{ $catPaginated['page'] >= $catPaginated['total_pages'] ? 'not-allowed' : 'pointer' }};">
                        Berikutnya »
                    </button>
                </div>
            </div>
        @endif
    </div>
</x-filament-panels::page>
