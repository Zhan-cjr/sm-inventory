@extends('warehouse.layout')

@section('title', 'Pengecekan Penerimaan Gudang')

@section('content')
<style>
    .wh-card {
        background: var(--card-bg);
        border: 1px solid var(--border-color);
        border-radius: 24px;
        padding: 24px;
        margin-bottom: 20px;
        box-shadow: var(--card-shadow);
    }
    .wh-hero-icon {
        width: 56px;
        height: 56px;
        background: linear-gradient(135deg, rgba(16, 185, 129, 0.2) 0%, rgba(5, 150, 105, 0.1) 100%);
        border: 1px solid rgba(16, 185, 129, 0.3);
        border-radius: 18px;
        display: flex;
        align-items: center;
        justify-content: center;
        color: #10b981;
        margin-bottom: 16px;
    }
    .wh-hero-title {
        font-size: 1.4rem;
        font-weight: 800;
        margin: 0 0 6px 0;
        letter-spacing: -0.5px;
    }
    .wh-hero-sub {
        color: var(--text-muted);
        font-size: 0.88rem;
        margin: 0;
        line-height: 1.5;
    }
    .form-group {
        margin-bottom: 18px;
    }
    .form-label {
        display: block;
        margin-bottom: 8px;
        font-weight: 700;
        font-size: 0.85rem;
        color: var(--text-color);
        letter-spacing: 0.2px;
    }

    /* Locked Branch Card Styling */
    .wh-branch-locked-card {
        display: flex;
        align-items: center;
        gap: 12px;
        padding: 14px 18px;
        background: rgba(16, 185, 129, 0.08);
        border: 1px solid rgba(16, 185, 129, 0.25);
        border-radius: 16px;
        color: var(--text-color);
    }

    .wh-checkbox-card {
        display: flex;
        align-items: center;
        gap: 12px;
        padding: 14px 18px;
        background: rgba(16, 185, 129, 0.06);
        border: 1px solid rgba(16, 185, 129, 0.2);
        border-radius: 16px;
        margin-bottom: 20px;
        cursor: pointer;
    }
    .wh-checkbox-card input[type="checkbox"] {
        width: 20px;
        height: 20px;
        accent-color: #10b981;
        cursor: pointer;
    }
    .wh-checkbox-label {
        font-size: 0.88rem;
        font-weight: 600;
        color: var(--text-color);
        cursor: pointer;
    }
    .btn-action-submit {
        width: 100%;
        padding: 16px;
        background: linear-gradient(135deg, #10b981 0%, #059669 100%);
        color: #ffffff;
        border: none;
        border-radius: 18px;
        font-size: 1rem;
        font-weight: 800;
        cursor: pointer;
        transition: all 0.2s ease;
        box-shadow: 0 8px 20px rgba(16, 185, 129, 0.3);
        display: flex;
        align-items: center;
        justify-content: center;
        gap: 8px;
    }
    .btn-action-submit:hover {
        opacity: 0.95;
        transform: translateY(-1px);
        box-shadow: 0 12px 25px rgba(16, 185, 129, 0.4);
    }
    .btn-action-submit:active {
        transform: scale(0.98);
    }
    .alert-banner {
        padding: 14px 18px;
        border-radius: 16px;
        margin-bottom: 20px;
        font-size: 0.88rem;
        font-weight: 600;
    }
    .alert-danger {
        background-color: rgba(239, 68, 68, 0.15);
        color: #ef4444;
        border: 1px solid rgba(239, 68, 68, 0.3);
    }
    .alert-success {
        background-color: rgba(16, 185, 129, 0.15);
        color: #10b981;
        border: 1px solid rgba(16, 185, 129, 0.3);
    }
    .alert-warning {
        background-color: rgba(245, 158, 11, 0.15);
        color: #f59e0b;
        border: 1px solid rgba(245, 158, 11, 0.3);
    }

    /* Custom Modern Native Select Box */
    .wh-select {
        width: 100%;
        padding: 14px 18px;
        border-radius: 14px;
        border: 1px solid var(--border-color);
        background-color: var(--card-bg);
        color: var(--text-color);
        font-family: inherit;
        font-size: 0.95rem;
        font-weight: 600;
        outline: none;
        transition: border-color 0.2s, box-shadow 0.2s;
        appearance: none;
        -webkit-appearance: none;
        -moz-appearance: none;
        background-image: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='16' height='16' fill='%2310b981' viewBox='0 0 16 16'%3E%3Cpath d='M7.247 11.14 2.451 5.658C1.885 5.013 2.345 4 3.204 4h9.592a1 1 0 0 1 .753 1.659l-4.796 5.48a1 1 0 0 1-1.506 0z'/%3E%3C/svg%3E");
        background-repeat: no-repeat;
        background-position: right 16px center;
        background-size: 14px;
        cursor: pointer;
    }
    .wh-select:focus {
        border-color: #10b981;
        box-shadow: 0 0 0 3px rgba(16, 185, 129, 0.2);
    }
    .wh-select option {
        background-color: var(--card-bg);
        color: var(--text-color);
        padding: 10px;
    }
</style>

<div>
    <!-- Hero Card Header -->
    <div class="wh-card">
        <div class="wh-hero-icon">
            <svg xmlns="http://www.w3.org/2000/svg" width="28" height="28" fill="none" viewBox="0 0 24 24" stroke="currentColor">
              <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M20 7l-8-4-8 4m16 0l-8 4m8-4v10l-8 4m0-10L4 7m8 4v10M4 7v10l8 4" />
            </svg>
        </div>
        <h1 class="wh-hero-title">Cek Penerimaan Barang (PO)</h1>
        <p class="wh-hero-sub">Pilih lokasi cabang, supplier, dan nomor PO untuk melakukan pengecekan fisik barang di gudang secara akurat.</p>
    </div>

    <!-- Alert Notifications -->
    @if(session('error'))
        <div class="alert-banner alert-danger">⚠️ {{ session('error') }}</div>
    @endif
    @if(session('success'))
        <div class="alert-banner alert-success">✅ {{ session('success') }}</div>
    @endif
    @if(session('warning'))
        <div class="alert-banner alert-warning">🔔 {{ session('warning') }}</div>
    @endif

    <!-- Form Container -->
    <div class="wh-card">
        <form action="{{ route('warehouse.receive.search') }}" method="POST" id="search-form">
            @csrf

            <!-- User Assigned Branch vs Superadmin Branch Selector -->
            @if(auth()->user() && auth()->user()->branch_id)
                <div class="form-group">
                    <label class="form-label">CABANG GUDANG (TERSETEL)</label>
                    <div class="wh-branch-locked-card">
                        <svg xmlns="http://www.w3.org/2000/svg" width="22" height="22" fill="none" viewBox="0 0 24 24" stroke="#10b981">
                          <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 21V5a2 2 0 00-2-2H7a2 2 0 00-2 2v16m14 0h2m-2 0h-5m-9 0H3m2 0h5m3 0v-4a1 1 0 011-1h2a1 1 0 011 1v4m-4 0h4" />
                        </svg>
                        <span style="font-weight: 800; font-size: 1rem;">{{ auth()->user()->branch->name ?? 'Cabang Terdaftar' }}</span>
                        <span style="margin-left: auto; background: rgba(16, 185, 129, 0.15); color: #10b981; font-size: 0.72rem; font-weight: 800; padding: 4px 10px; border-radius: 99px;">OTOMATIS</span>
                    </div>
                </div>
            @elseif(isset($branches) && count($branches) > 0)
                <div class="form-group">
                    <label for="branch_id" class="form-label">CABANG GUDANG</label>
                    <select id="branch_id" name="branch_id" class="wh-select" onchange="if(this.value){ window.location.href='?branch_id='+this.value; } else { window.location.href='?'; }">
                        <option value="">-- Semua Cabang --</option>
                        @foreach($branches as $branch)
                            <option value="{{ $branch->id }}" {{ request('branch_id') == $branch->id ? 'selected' : '' }}>{{ $branch->name }}</option>
                        @endforeach
                    </select>
                </div>
            @endif

            <div class="form-group">
                <label for="supplier_search" class="form-label">SUPPLIER / VENDOR</label>
                <input
                    type="text"
                    id="supplier_search"
                    placeholder="Ketik nama supplier untuk mencari..."
                    oninput="filterSupplierOptions(this.value)"
                    style="width: 100%; padding: 12px 16px; border-radius: 14px; border: 1px solid var(--border-color); background-color: var(--bg-color); color: var(--text-color); font-family: inherit; font-size: 0.9rem; font-weight: 600; outline: none; margin-bottom: 8px;"
                >
                <select id="supplier_id" name="supplier_id" class="wh-select" onchange="filterPOsBySupplier(this.value)">
                    <option value="">-- Pilih Supplier --</option>
                    @foreach($suppliers as $supplier)
                        <option value="{{ $supplier->id }}">{{ $supplier->name }}</option>
                    @endforeach
                </select>
            </div>

            <!-- Quick Auto-Select Checkbox -->
            <label class="wh-checkbox-card">
                <input type="checkbox" id="last_po_check" onchange="handleLastPOCheck()">
                <span class="wh-checkbox-label">Otomatis Pilih PO Terakhir dari Supplier Ini</span>
            </label>

            <div class="form-group">
                <label for="po_number" class="form-label">NOMOR PURCHASE ORDER (PO)</label>
                <select id="po_number" name="po_number" class="wh-select" required>
                    <option value="">-- Pilih Supplier Terlebih Dahulu --</option>
                </select>
            </div>

            <button type="submit" class="btn-action-submit">
                <span>LANJUT PENGECEKAN FISIK</span>
                <svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                  <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M14 5l7 7m0 0l-7 7m7-7H3" />
                </svg>
            </button>
        </form>
    </div>

    @if(isset($recentChecks) && $recentChecks->count() > 0)
    <div class="wh-card">
        <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 16px;">
            <div style="font-weight: 800; font-size: 1.1rem; color: var(--text-color); display: flex; align-items: center; gap: 8px;">
                <svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" fill="none" viewBox="0 0 24 24" stroke="#10b981">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z" />
                </svg>
                <span>Pengecekan Terbaru</span>
            </div>
            <a href="{{ url('/admin/warehouse-checks') }}" style="font-size: 0.8rem; font-weight: 700; color: #10b981; text-decoration: none;">Lihat Semua &rarr;</a>
        </div>
        <div style="display: flex; flex-direction: column; gap: 10px;">
            @foreach($recentChecks as $rc)
                <div style="background: var(--bg-color); border: 1px solid var(--border-color); border-radius: 16px; padding: 14px 16px; display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 10px;">
                    <div>
                        <div style="display: flex; align-items: center; gap: 8px; margin-bottom: 4px;">
                            <span style="font-weight: 800; font-size: 0.95rem; color: var(--text-color);">{{ $rc->purchaseOrder->po_number ?? '-' }}</span>
                            @php
                                $statusBadge = match($rc->status) {
                                    'pending' => ['bg' => 'rgba(245, 158, 11, 0.15)', 'color' => '#f59e0b', 'label' => 'Pending'],
                                    'pending_approval' => ['bg' => 'rgba(245, 158, 11, 0.15)', 'color' => '#f59e0b', 'label' => 'Menunggu Otorisasi'],
                                    'approved' => ['bg' => 'rgba(16, 185, 129, 0.15)', 'color' => '#10b981', 'label' => 'Disetujui'],
                                    'partially_processed' => ['bg' => 'rgba(59, 130, 246, 0.15)', 'color' => '#3b82f6', 'label' => 'GR Sebagian'],
                                    'processed' => ['bg' => 'rgba(99, 102, 241, 0.15)', 'color' => '#6366f1', 'label' => 'Sudah Dibuat GR'],
                                    'rejected' => ['bg' => 'rgba(239, 68, 68, 0.15)', 'color' => '#ef4444', 'label' => 'Ditolak'],
                                    default => ['bg' => 'rgba(156, 163, 175, 0.15)', 'color' => '#9ca3af', 'label' => $rc->status]
                                };
                            @endphp
                            <span style="background: {{ $statusBadge['bg'] }}; color: {{ $statusBadge['color'] }}; font-size: 0.72rem; font-weight: 800; padding: 3px 8px; border-radius: 99px;">
                                {{ $statusBadge['label'] }}
                            </span>
                        </div>
                        <div style="font-size: 0.8rem; color: var(--text-muted); font-weight: 600;">
                            {{ $rc->purchaseOrder->supplier->name ?? 'Supplier Umum' }} &bull; {{ $rc->created_at->format('d/m H:i') }} &bull; Oleh: {{ $rc->checker->name ?? '-' }}
                        </div>
                    </div>
                    <div>
                        @if($rc->isEditable())
                            <a href="{{ route('warehouse.receive.scan', ['po_id' => $rc->purchase_order_id, 'check_id' => $rc->id]) }}" 
                               style="display: inline-flex; align-items: center; gap: 6px; padding: 8px 14px; background: rgba(245, 158, 11, 0.15); border: 1px solid rgba(245, 158, 11, 0.3); color: #f59e0b; border-radius: 12px; font-size: 0.82rem; font-weight: 800; text-decoration: none; transition: all 0.2s;">
                                <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M11 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-5m-1.414-9.414a2 2 0 112.828 2.828L11.828 15H9v-2.828l8.586-8.586z" />
                                </svg>
                                <span>Edit Qty</span>
                            </a>
                        @endif
                    </div>
                </div>
            @endforeach
        </div>
    </div>
    @endif
</div>

<script>
const purchaseOrders = @json($purchaseOrders);
const allSuppliers = @json($suppliers->map(fn ($s) => ['id' => $s->id, 'name' => $s->name])->values());

function filterSupplierOptions(query) {
    const supplierSelect = document.getElementById('supplier_id');
    const q = String(query || '').trim().toLowerCase();
    const prevValue = supplierSelect.value;

    const matched = q
        ? allSuppliers.filter(s => String(s.name || '').toLowerCase().includes(q))
        : allSuppliers;

    supplierSelect.innerHTML = '';
    const defaultOpt = document.createElement('option');
    defaultOpt.value = '';
    defaultOpt.textContent = matched.length === 0 ? '-- Supplier Tidak Ditemukan --' : `-- Pilih Supplier (${matched.length}) --`;
    supplierSelect.appendChild(defaultOpt);

    matched.forEach(s => {
        const opt = document.createElement('option');
        opt.value = s.id;
        opt.textContent = s.name;
        supplierSelect.appendChild(opt);
    });

    if (matched.length === 1) {
        supplierSelect.value = matched[0].id;
        filterPOsBySupplier(matched[0].id);
    } else if (prevValue && matched.some(s => String(s.id) === String(prevValue))) {
        supplierSelect.value = prevValue;
    } else {
        filterPOsBySupplier('');
    }
}

function filterPOsBySupplier(supplierId) {
    const poSelect = document.getElementById('po_number');
    const lastPoCheck = document.getElementById('last_po_check');

    poSelect.innerHTML = '';

    if (!supplierId) {
        if (lastPoCheck) lastPoCheck.checked = false;
        poSelect.innerHTML = '<option value="">-- Pilih Supplier Terlebih Dahulu --</option>';
        return;
    }

    const filteredPOs = purchaseOrders.filter(po => String(po.supplier_id).trim() === String(supplierId).trim());

    if (filteredPOs.length === 0) {
        poSelect.innerHTML = '<option value="">-- Tidak Ada PO Aktif untuk Supplier Ini --</option>';
        return;
    }

    const defaultOpt = document.createElement('option');
    defaultOpt.value = '';
    defaultOpt.textContent = '-- Pilih PO --';
    poSelect.appendChild(defaultOpt);

    filteredPOs.forEach(po => {
        const opt = document.createElement('option');
        opt.value = po.po_number;
        opt.textContent = po.po_number;
        poSelect.appendChild(opt);
    });

    if (filteredPOs.length === 1) {
        poSelect.value = filteredPOs[0].po_number;
    } else if (lastPoCheck && lastPoCheck.checked) {
        handleLastPOCheck();
    }
}

function handleLastPOCheck() {
    const supplierSelect = document.getElementById('supplier_id');
    const lastPoCheck = document.getElementById('last_po_check');
    const poSelect = document.getElementById('po_number');

    if (lastPoCheck && lastPoCheck.checked) {
        const supplierId = supplierSelect.value;
        if (!supplierId) {
            alert('Pilih supplier terlebih dahulu!');
            lastPoCheck.checked = false;
            return;
        }

        const filteredPOs = purchaseOrders.filter(po => String(po.supplier_id).trim() === String(supplierId).trim());
        if (filteredPOs.length > 0) {
            poSelect.value = filteredPOs[0].po_number;
        }
    }
}

@if(session('clear_wh_draft_keys'))
(function() {
    try {
        const keys = @json(session('clear_wh_draft_keys'));
        if (Array.isArray(keys)) {
            keys.forEach(function(k) {
                if (k) localStorage.removeItem(k);
            });
        }
    } catch (e) {}
})();
@endif
</script>
@endsection
