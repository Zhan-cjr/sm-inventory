@extends('print.documents.layout')

@section('content')
    @foreach($documents as $doc)
    <div class="page-container">
        <div class="org-info">
            @php
                $orgName = \App\Models\Organization::first()->name ?? 'NAMA ORGANISASI';
                $branchName = $doc->fromBranch ? $doc->fromBranch->name : 'Pusat / Global';
                $branchAddress = $doc->fromBranch ? $doc->fromBranch->address : (\App\Models\Organization::first()->address ?? '');
            @endphp
            <h2>{{ $orgName }}</h2>
            <p>{{ $branchName }}<br>{{ $branchAddress }}</p>
        </div>
        <div class="document-title">
            @php
                $docMode = request('doc_mode', 'auto');
                $isReceiptView = ($docMode === 'penerimaan') || ($docMode === 'auto' && $doc->status === 'received');
                $docTitle = $isReceiptView
                    ? 'Bukti Penerimaan Transfer Stok'
                    : 'Surat Jalan Transfer Stok';
            @endphp
            <h1>{{ $docTitle }}</h1>
        </div>

        <table class="info-table">
            <tr>
                <td class="label">No. Referensi</td>
                <td class="separator">:</td>
                <td>{{ $doc->reference_number }}</td>
                <td class="label" style="text-align: right; width: 100px;">Tgl Transfer</td>
                <td class="separator">:</td>
                <td>{{ \Carbon\Carbon::parse($doc->transfer_date)->format('d-m-Y') }}</td>
            </tr>
            <tr>
                <td class="label">Cabang Asal</td>
                <td class="separator">:</td>
                <td>{{ $doc->fromBranch ? $doc->fromBranch->name : '-' }}</td>
                <td class="label" style="text-align: right;">Status</td>
                <td class="separator">:</td>
                <td>{{ $isReceiptView ? strtoupper($doc->status) : ($doc->status === 'received' ? 'IN_TRANSIT (SALINAN SURAT JALAN)' : strtoupper($doc->status)) }}</td>
            </tr>
            <tr>
                <td class="label">Cabang Tujuan</td>
                <td class="separator">:</td>
                <td>{{ $doc->toBranch ? $doc->toBranch->name : '-' }}@if($doc->toBranch?->is_legacy_system) (Aplikasi Lama)@endif</td>
                <td class="label" style="text-align: right;">Tgl Terima</td>
                <td class="separator">:</td>
                <td>{{ $isReceiptView && $doc->received_date ? \Carbon\Carbon::parse($doc->received_date)->format('d-m-Y') : '-' }}</td>
            </tr>
        </table>

        <table class="items-table">
            <thead>
                <tr>
                    <th style="width: 25px;" class="text-center">No</th>
                    <th>Produk / Barang</th>
                    <th class="text-center" style="width: 55px;">Qty Kirim</th>
                    <th class="text-right" style="width: 90px;">Harga Transfer</th>
                    <th class="text-center" style="width: 55px;">Qty Terima</th>
                    <th class="text-right" style="width: 95px;">Total Nilai</th>
                </tr>
            </thead>
            <tbody>
                @php
                    $totalQtyKirim = 0;
                    $totalQtyTerima = 0;
                @endphp
                @foreach($doc->items as $index => $item)
                @php
                    $unitCost = (float) ($item->unit_price ?: ($item->product?->cost_price_tax ?: $item->product?->cost_price ?: 0));
                    $qtyTerima = $isReceiptView ? ($item->quantity_received !== null ? (float) $item->quantity_received : ($doc->status === 'received' ? (float) $item->quantity : null)) : null;
                    $shortage = ($isReceiptView && $qtyTerima !== null) ? max(0.0, round((float) $item->quantity - $qtyTerima, 3)) : 0.0;
                    $totalQtyKirim += (float) $item->quantity;
                    if ($qtyTerima !== null) {
                        $totalQtyTerima += $qtyTerima;
                    }
                @endphp
                <tr>
                    <td class="text-center">{{ $index + 1 }}</td>
                    <td>
                        {{ $item->product ? $item->product->name : '-' }}
                        <span style="color: #666; font-size: 0.85em;"> | Barcode: {{ $item->product ? $item->product->barcode : '-' }}</span>
                        @if($shortage > 0)
                            <div style="color: #b91c1c; font-size: 0.82em; margin-top: 2px;">
                                Selisih -{{ rtrim(rtrim(number_format($shortage, 2, ',', '.'), '0'), ',') }}
                                ({{ $item->shortage_action === 'return_to_origin' ? 'Ketinggalan di Pengirim / Kembali' : 'Rusak / Hilang di Jalan' }})@if($item->shortage_notes) — {{ $item->shortage_notes }}@endif
                            </div>
                        @endif
                    </td>
                    <td class="text-center" style="font-weight: 600;">{{ $item->quantity }}</td>
                    <td class="text-right">Rp {{ number_format($unitCost, 0, ',', '.') }}</td>
                    <td class="text-center">{{ $qtyTerima !== null ? $qtyTerima : '-' }}</td>
                    <td class="text-right" style="font-weight: 600;">Rp {{ number_format($item->subtotal, 0, ',', '.') }}</td>
                </tr>
                @endforeach
            </tbody>
        </table>

        <table class="summary-box">
            <tr>
                <td class="label">TOTAL QTY KIRIM</td>
                <td class="value" style="font-weight: 600;">{{ rtrim(rtrim(number_format($totalQtyKirim, 2, ',', '.'), '0'), ',') }}</td>
            </tr>
            @if($isReceiptView && $doc->status === 'received')
            <tr>
                <td class="label">TOTAL QTY TERIMA</td>
                <td class="value" style="font-weight: 600;">{{ rtrim(rtrim(number_format($totalQtyTerima, 2, ',', '.'), '0'), ',') }}</td>
            </tr>
            @endif
            <tr>
                <td class="label" style="font-size: 12pt;">TOTAL NILAI</td>
                <td class="value" style="font-size: 12pt; font-weight: bold;">Rp {{ number_format($doc->total_amount, 0, ',', '.') }}</td>
            </tr>
        </table>

        <div style="clear: both; margin-top: 20px;">
            <p><strong>Catatan:</strong><br>{{ $doc->notes ?: '-' }}</p>
        </div>

        <table class="signature-table">
            <tr>
                <td>
                    <div class="signature-line"></div>
                    Pengirim<br>
                    ({{ $doc->creator ? $doc->creator->name : '............................' }})
                </td>
                <td>
                    <div class="signature-line"></div>
                    Sopir / Kurir<br>
                    (............................)
                </td>
                <td>
                    <div class="signature-line"></div>
                    Penerima<br>
                    ({{ $isReceiptView && $doc->receiver ? $doc->receiver->name : '............................' }})
                </td>
            </tr>
        </table>
    </div>
    @endforeach
@endsection
