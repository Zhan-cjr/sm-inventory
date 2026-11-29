@php
    $stats = $record->getBucketCounts();

    $totalRows = (int) ($stats->total ?: $record->total_rows);
    $sameCount = (int) ($stats->same_count ?? 0);
    $similarityPendingCount = (int) ($stats->similarity_pending_count ?? 0);
    $collisionPendingCount = (int) ($stats->collision_pending_count ?? 0);
    $newOrDiffCount = (int) ($stats->new_or_diff_count ?? 0);
    $skippedCount = (int) ($stats->skipped_count ?? 0);
    $reviewedCount = (int) ($stats->reviewed_count ?? 0);
    $activeTotal = $sameCount + $similarityPendingCount + $collisionPendingCount + $newOrDiffCount;

    $total = max(1, (int) $record->total_rows);
    $processed = min((int) $record->processed_count, (int) $record->total_rows);
    $percent = $record->total_rows > 0 ? min(100, round(($processed / $total) * 100, 1)) : 0;
    if (in_array($record->status, ['READY_FOR_REVIEW', 'COMPLETED'], true)) {
        $percent = 100;
        $processed = $totalRows;
    }

    $isRunning = in_array($record->status, ['ANALYZING', 'EXECUTING'], true);
    $config = is_array($record->mapping_config) ? $record->mapping_config : [];
    $headerRowNum = max(1, (int) ($config['header_row'] ?? 1));
    $reader = app(\App\Services\BranchMigrationSpreadsheetReader::class);
    $colLabel = function ($key) use ($config, $reader) {
        if (!isset($config[$key]) || $config[$key] === null || $config[$key] === '') {
            return '-';
        }
        $idx = (int) $config[$key];
        $letter = $reader->columnLetterFromIndex($idx);
        $headerName = $config['header_labels'][$idx] ?? '';
        return $headerName !== '' ? "Kol {$letter} ({$headerName})" : "Kol {$letter}";
    };
@endphp

<div @if($isRunning) wire:poll.450ms="tickProgress" @endif style="display:flex;flex-direction:column;gap:0.9rem;">
    {{-- Live Progress Banner --}}
    <div style="border:1px solid {{ $isRunning ? '#38bdf8' : ($record->status === 'COMPLETED' ? '#34d399' : ($record->status === 'FAILED' ? '#f87171' : '#cbd5e1')) }};background:{{ $isRunning ? 'rgba(14,165,233,0.08)' : ($record->status === 'COMPLETED' ? 'rgba(16,185,129,0.08)' : ($record->status === 'FAILED' ? 'rgba(239,68,68,0.08)' : 'rgba(148,163,184,0.08)')) }};border-radius:0.85rem;padding:1rem 1.25rem;">
        <div style="display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:0.75rem;margin-bottom:0.55rem;">
            <div>
                <div style="font-weight:800;font-size:0.92rem;display:flex;align-items:center;gap:0.5rem;">
                    @if($record->status === 'ANALYZING')
                        <span>⚡ Sedang Menganalisis & Mencocokkan Data Barang ke Master Global...</span>
                    @elseif($record->status === 'EXECUTING')
                        <span>🚀 Sedang Menyimpan Stok Cabang, Multi-Barcode & Produk Baru...</span>
                    @elseif($record->status === 'READY_FOR_REVIEW')
                        <span>✅ Analisis Selesai — Siap Direview & Diterapkan ke Cabang {{ $record->branch?->name }}</span>
                    @elseif($record->status === 'COMPLETED')
                        <span>🎉 Migrasi Cabang {{ $record->branch?->name }} Telah Selesai Diterapkan</span>
                    @elseif($record->status === 'FAILED')
                        <span style="color:#dc2626;">❌ Gagal Memproses: {{ $record->error_message }}</span>
                    @else
                        <span>Status Sesi: {{ $record->status }}</span>
                    @endif
                </div>
                <div style="font-size:0.76rem;color:#64748b;margin-top:0.15rem;">
                    Cabang Target: <strong>{{ $record->branch?->name ?? '-' }}</strong> &bull;
                    Sesi: <strong>{{ $record->file_name }}</strong> &bull;
                    Aktif Diproses: <strong>{{ number_format($activeTotal, 0, ',', '.') }} produk</strong> &bull;
                    Sudah Direview Manual: <strong>{{ number_format($reviewedCount, 0, ',', '.') }} item</strong>
                </div>
            </div>
            <div style="text-align:right;">
                <span style="font-size:1.2rem;font-weight:800;color:{{ $isRunning ? '#0284c7' : '#059669' }};">
                    {{ $percent }}%
                </span>
                <div style="font-size:0.74rem;color:#64748b;font-weight:600;">
                    {{ number_format($processed, 0, ',', '.') }} / {{ number_format($totalRows, 0, ',', '.') }} baris
                </div>
            </div>
        </div>

        <div style="width:100%;height:0.55rem;background:rgba(148,163,184,0.25);border-radius:9999px;overflow:hidden;">
            <div style="height:100%;width:{{ $percent }}%;background:linear-gradient(90deg,#0284c7,#10b981);border-radius:9999px;transition:width 0.35s ease;"></div>
        </div>

        @if($record->status === 'COMPLETED')
            <div style="margin-top:0.65rem;padding:0.5rem 0.75rem;border-radius:0.5rem;background:rgba(15,23,42,0.05);font-size:0.76rem;color:#334155;">
                🔒 <strong>Sesi Terkunci (Immutable):</strong> Data sesi ini sudah diterapkan ke database sehingga pengeditan &amp; analisis ulang dikunci agar tidak menimbulkan duplikasi produk/barcode. Jika ingin mengubah pemetaan atau menganalisis ulang, klik tombol merah <strong>Rollback / Batalkan Hasil Eksekusi</strong> di pojok kanan atas terlebih dahulu.
            </div>
        @endif
    </div>

    {{-- 6 Summary Cards Matching the 6 Table Tabs --}}
    <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(135px,1fr));gap:0.65rem;">
        <div style="padding:0.75rem 0.9rem;border-radius:0.75rem;border:1px solid #86efac;background:rgba(22,163,74,0.06);">
            <div style="font-size:0.68rem;font-weight:700;color:#15803d;text-transform:uppercase;">1. Cocok / Dianggap Sama</div>
            <div style="font-size:1.35rem;font-weight:800;color:#16a34a;margin-top:0.15rem;">{{ number_format($sameCount, 0, ',', '.') }}</div>
            <div style="font-size:0.68rem;color:#15803d;">Cocok barcode + direview sama</div>
        </div>

        <div style="padding:0.75rem 0.9rem;border-radius:0.75rem;border:1px solid #7dd3fc;background:rgba(2,132,199,0.06);">
            <div style="font-size:0.68rem;font-weight:700;color:#0369a1;text-transform:uppercase;">2. Mirip Nama (Antrean)</div>
            <div style="font-size:1.35rem;font-weight:800;color:#0284c7;margin-top:0.15rem;">{{ number_format($similarityPendingCount, 0, ',', '.') }}</div>
            <div style="font-size:0.68rem;color:#0369a1;">Belum direview (Sama / Beda)</div>
        </div>

        <div style="padding:0.75rem 0.9rem;border-radius:0.75rem;border:1px solid #fda4af;background:rgba(225,29,72,0.06);">
            <div style="font-size:0.68rem;font-weight:700;color:#be123c;text-transform:uppercase;">3. Konflik Barcode (Antrean)</div>
            <div style="font-size:1.35rem;font-weight:800;color:#e11d48;margin-top:0.15rem;">{{ number_format($collisionPendingCount, 0, ',', '.') }}</div>
            <div style="font-size:0.68rem;color:#be123c;">Belum direview (Sama / Beda)</div>
        </div>

        <div style="padding:0.75rem 0.9rem;border-radius:0.75rem;border:1px solid #fcd34d;background:rgba(217,119,6,0.06);">
            <div style="font-size:0.68rem;font-weight:700;color:#b45309;text-transform:uppercase;">4. Produk Baru / Beda</div>
            <div style="font-size:1.35rem;font-weight:800;color:#d97706;margin-top:0.15rem;">{{ number_format($newOrDiffCount, 0, ',', '.') }}</div>
            <div style="font-size:0.68rem;color:#b45309;">Master baru + direview beda</div>
        </div>

        <div style="padding:0.75rem 0.9rem;border-radius:0.75rem;border:1px solid #94a3b8;background:rgba(100,116,139,0.08);">
            <div style="font-size:0.68rem;font-weight:700;color:#475569;text-transform:uppercase;">5. Skip Produk</div>
            <div style="font-size:1.35rem;font-weight:800;color:#334155;margin-top:0.15rem;">{{ number_format($skippedCount, 0, ',', '.') }}</div>
            <div style="font-size:0.68rem;color:#475569;">QOH&le;0 mati / di-skip manual</div>
        </div>

        <div style="padding:0.75rem 0.9rem;border-radius:0.75rem;border:1px solid #c4b5fd;background:rgba(124,58,237,0.06);">
            <div style="font-size:0.68rem;font-weight:700;color:#6d28d9;text-transform:uppercase;">Sudah Direview</div>
            <div style="font-size:1.35rem;font-weight:800;color:#7c3aed;margin-top:0.15rem;">{{ number_format($reviewedCount, 0, ',', '.') }}</div>
            <div style="font-size:0.68rem;color:#6d28d9;">Dari {{ number_format($totalRows, 0, ',', '.') }} total baris</div>
        </div>
    </div>

    {{-- Active Column Mapping Bar --}}
    <div style="padding:0.55rem 0.9rem;border-radius:0.6rem;border:1px solid #e2e8f0;background:rgba(248,250,252,0.7);font-size:0.74rem;color:#475569;display:flex;flex-wrap:wrap;gap:0.75rem;align-items:center;">
        <strong style="color:#0f172a;">📌 Pemetaan Kolom Aktif (Header Baris #{{ $headerRowNum }}):</strong>
        <span>Barcode: <strong>{{ $colLabel('barcode') }}</strong></span>
        <span>Kd Brg: <strong>{{ $colLabel('sku') }}</strong></span>
        <span>Nama Barang: <strong>{{ $colLabel('name') }}</strong></span>
        <span>Satuan: <strong>{{ $colLabel('uom') }}</strong></span>
        <span>HPP: <strong>{{ $colLabel('cost') }}</strong></span>
        <span>HPP+PPN: <strong>{{ $colLabel('cost_tax') }}</strong></span>
        <span>Stok: <strong>{{ $colLabel('stock') }}</strong></span>
        <span>Harga Jual: <strong>{{ $colLabel('price') }}</strong></span>
        <span>Supplier: <strong>{{ $colLabel('supplier') }}</strong></span>
        <span>Golongan: <strong>{{ $colLabel('category') }}</strong></span>
        <span>Sub Gol: <strong>{{ $colLabel('sub_category') }}</strong></span>
        @if(!empty($config['sales_sheets_loaded']))
            <span style="color:#0369a1;">📂 Histori Penjualan: <strong>{{ (int) ($config['sales_files_loaded'] ?? max(1, count((array) ($config['sales_files'] ?? [])))) }} File ({{ (int) $config['sales_sheets_loaded'] }} Sheet)</strong></span>
        @endif
    </div>
</div>
