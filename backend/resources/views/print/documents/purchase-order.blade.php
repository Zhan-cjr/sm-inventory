@extends('print.documents.layout')

@section('content')
    @foreach($documents as $doc)
    <div class="page-container">
        <div class="org-info">
            @php
                $orgName = \App\Models\Organization::first()->name ?? 'NAMA ORGANISASI';
                $branchName = $doc->branch ? $doc->branch->name : 'Pusat / Global';
                $branchAddress = $doc->branch ? $doc->branch->address : (\App\Models\Organization::first()->address ?? '');
                $effectiveExpiredDate = $doc->expired_date
                    ? \Carbon\Carbon::parse($doc->expired_date)
                    : ($doc->po_date ? \Carbon\Carbon::parse($doc->po_date)->addDays(30) : null);
                $formattedExpiredDate = $effectiveExpiredDate ? $effectiveExpiredDate->format('d-m-Y') : null;
            @endphp
            <h2>{{ $orgName }}</h2>
            <p>{{ $branchName }}<br>{{ $branchAddress }}</p>
        </div>
        <div class="document-title">
            <h1>Pesanan Pembelian (Purchase Order)</h1>
        </div>

        <table class="info-table">
            <tr>
                <td class="label">No. PO</td>
                <td class="separator">:</td>
                <td>{{ $doc->po_number }}</td>
                <td class="label" style="text-align: right; width: 100px;">Tanggal</td>
                <td class="separator">:</td>
                <td>{{ \Carbon\Carbon::parse($doc->po_date)->format('d-m-Y') }}</td>
            </tr>
            <tr>
                <td class="label">Supplier</td>
                <td class="separator">:</td>
                <td>{{ $doc->supplier ? $doc->supplier->name : '-' }}</td>
                <td class="label" style="text-align: right;">Status</td>
                <td class="separator">:</td>
                <td>{{ strtoupper($doc->status) }}</td>
            </tr>
            @if($doc->expected_delivery_date || $formattedExpiredDate)
            <tr>
                <td class="label">Tgl Pengiriman Est.</td>
                <td class="separator">:</td>
                <td>{{ $doc->expected_delivery_date ? \Carbon\Carbon::parse($doc->expected_delivery_date)->format('d-m-Y') : '-' }}</td>
                <td class="label" style="text-align: right;">Berlaku s/d (Expired)</td>
                <td class="separator">:</td>
                <td><strong>{{ $formattedExpiredDate ?? '-' }}</strong></td>
            </tr>
            @endif
        </table>

        <table class="items-table">
            <thead>
                <tr>
                    <th style="width: 25px;" class="text-center">No</th>
                    <th>Produk / Barang</th>
                    <th class="text-center" style="width: 40px;">Qty</th>
                    <th class="text-right" style="width: 80px;">Harga</th>
                    <th class="text-right" style="width: 80px;">Diskon(%)</th>
                    <th class="text-right" style="width: 100px;">Subtotal</th>
                </tr>
            </thead>
            <tbody>
                @foreach($doc->items as $index => $item)
                <tr>
                    <td class="text-center">{{ $index + 1 }}</td>
                    <td>
                        {{ $item->product ? $item->product->name : '-' }}
                        <span style="color: #666; font-size: 0.85em;"> | Barcode: {{ $item->product ? $item->product->barcode : '-' }}</span>
                        @if(!empty($item->promo_note))
                            <br><span style="color: #166534; background-color: #dcfce7; padding: 1px 4px; font-size: 0.8em; font-weight: bold; border-radius: 3px; display: inline-block; margin-top: 2px;">🏷️ Promo: {{ $item->promo_note }}</span>
                        @endif
                    </td>
                    <td class="text-center">{{ $item->quantity_ordered }}</td>
                    <td class="text-right">Rp {{ number_format($item->unit_cost ?? 0, 0, ',', '.') }}</td>
                    <td class="text-right">
                        {{ (float)($item->discount_1 ?? 0) }}
                        @if((float)($item->discount_2 ?? 0) > 0) +{{ (float)$item->discount_2 }} @endif
                        @if((float)($item->discount_3 ?? 0) > 0) +{{ (float)$item->discount_3 }} @endif
                    </td>
                    <td class="text-right">Rp {{ number_format($item->subtotal ?? 0, 0, ',', '.') }}</td>
                </tr>
                @endforeach
            </tbody>
        </table>

        <table class="summary-box">
            @if($doc->tax_amount > 0)
            <tr>
                <td class="label">Subtotal</td>
                <td class="value">Rp {{ number_format($doc->total_amount - $doc->tax_amount, 0, ',', '.') }}</td>
            </tr>
            <tr>
                <td class="label">Pajak (Tax)</td>
                <td class="value">Rp {{ number_format($doc->tax_amount, 0, ',', '.') }}</td>
            </tr>
            @endif
            <tr>
                <td class="label" style="font-size: 12pt;">TOTAL</td>
                <td class="value" style="font-size: 12pt; font-weight: bold;">Rp {{ number_format($doc->total_amount, 0, ',', '.') }}</td>
            </tr>
        </table>

        <div style="clear: both; margin-top: 20px;">
            <p><strong>Catatan:</strong><br>{{ $doc->notes ?: '-' }}</p>
            <div style="margin-top: 10px; padding: 8px 10px; border: 1px solid #333; background-color: #f9fafb; font-size: 9pt; line-height: 1.4;">
                <strong>Perhatian:</strong> Mohon pastikan pengiriman barang dilakukan <strong>sebelum / tidak melewati tanggal expired PO{{ $formattedExpiredDate ? ' (' . $formattedExpiredDate . ')' : '' }}</strong>. Jika sudah melewati tanggal tersebut, penerimaan tidak dapat diproses dan <strong>silakan menghubungi Buyer Toko untuk pembaruan PO</strong>.
            </div>
        </div>

        <table class="signature-table">
            <tr>
                <td>
                    <div class="signature-line"></div>
                    Dibuat Oleh<br>
                    ({{ $doc->creator ? $doc->creator->name : 'Admin' }})
                </td>
                <td>
                    <div class="signature-line"></div>
                    Disetujui Oleh<br>
                    (............................)
                </td>
                <td>
                    <div class="signature-line"></div>
                    Supplier<br>
                    (............................)
                </td>
            </tr>
        </table>
    </div>
    @endforeach
@endsection
