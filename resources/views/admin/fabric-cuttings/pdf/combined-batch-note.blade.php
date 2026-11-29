{{--
    Surat jalan gabungan ke satu penjahit: beberapa batch WIP Jahit yang
    diambil sekaligus. Barang dikelompokkan per batch, karena nomor batch
    (JHT-) yang dicocokkan saat barang jadinya diterima.
--}}
@php
    $num = fn ($value) => number_format((int) $value, 0, ',', '.');
    $sentDate = fn ($batch) => $batch->sent_at ?? $batch->date;
    $firstSent = $batches->map($sentDate)->min();
    $lastSent = $batches->map($sentDate)->max();
    $sentRange = $firstSent->isSameDay($lastSent)
        ? $firstSent->translatedFormat('d F Y')
        : $firstSent->translatedFormat('d M Y').' – '.$lastSent->translatedFormat('d M Y');
    $grandTotal = $batches->sum(fn ($batch) => $batch->items->sum('quantity'));
    $lineCount = $batches->sum(fn ($batch) => $batch->items->count());
    $codes = $batches->pluck('code');
@endphp
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <title>Surat Jalan Jahit Gabungan · {{ $supplier->name }}</title>
    @include('admin.fabric-cuttings.pdf.style')
    <style>
        table.list tr.group td { background: #f2f2f2; border-top: 1px solid #bbb; border-bottom: 1px solid #ccc; padding: 6px 5px; font-size: 8.5pt; }
        table.list tr.group .code { font-family: "DejaVu Sans Mono", monospace; font-weight: bold; font-size: 9.5pt; }
        table.list tr.subtotal td { border-bottom: 1px solid #bbb; font-weight: bold; font-size: 8.5pt; color: #333; }
        table.list tr.grand td { border-top: 2px solid #111; border-bottom: none; font-weight: bold; font-size: 10pt; padding-top: 7px; }
        table.list td { padding: 4px 5px; }
        table.list tr { page-break-inside: avoid; }
        .stat { font-size: 13pt; font-weight: bold; }
        .codes { font-family: "DejaVu Sans Mono", monospace; font-size: 8pt; }
    </style>
</head>
<body>
    <table class="head">
        <tr>
            <td>
                <h1>Surat Jalan ke Penjahit</h1>
                <p class="muted">Gabungan <strong style="color:#111">{{ $batches->count() }} batch</strong> · dicetak {{ now()->translatedFormat('d F Y H:i') }}</p>
            </td>
            <td style="text-align:right; width: 110px;">
                <img src="{{ $qr }}" style="width: 90px; height: 90px;" alt="">
                <div class="small muted">Pindai untuk status</div>
            </td>
        </tr>
    </table>

    <table class="box">
        <tr>
            <td>
                <span class="muted small">Dikirim kepada (penjahit)</span><br>
                <strong>{{ $supplier->name }}</strong><br>
                @if ($supplier->contact_name) {{ $supplier->contact_name }}<br> @endif
                @if ($supplier->phone) {{ $supplier->phone }}<br> @endif
                @if ($supplier->address) <span class="small">{{ $supplier->address }}</span> @endif
            </td>
            <td>
                <span class="muted small">Ringkasan</span><br>
                <span class="stat">{{ $num($grandTotal) }}</span> pcs potongan<br>
                {{ $batches->count() }} batch · {{ $lineCount }} baris barang<br>
                Tanggal kirim: {{ $sentRange }}
            </td>
        </tr>
    </table>

    <table class="list">
        <thead>
            <tr>
                <th style="width: 28px;">No</th>
                <th>SKU</th>
                <th>Nama Barang</th>
                <th class="right">Jumlah</th>
                <th>Satuan</th>
                <th class="check">Cek</th>
            </tr>
        </thead>
        <tbody>
            @php $row = 0; @endphp
            @foreach ($batches as $batch)
                <tr class="group">
                    <td colspan="6">
                        <span class="code">{{ $batch->code }}</span>
                        &nbsp;·&nbsp; {{ $batch->productName() }}
                        <span class="muted">
                            &nbsp;·&nbsp;
                            @if ($batch->cutting)
                                Cutting {{ $batch->cutting->code }}@if ($batch->cutting->employee), pemotong {{ $batch->cutting->employee->name }}@endif
                            @else
                                Input manual
                            @endif
                            &nbsp;·&nbsp; kirim {{ $sentDate($batch)->format('d/m/Y') }}
                        </span>
                        @if ($batch->note)
                            <br><span class="small muted">Catatan: {{ $batch->note }}</span>
                        @endif
                    </td>
                </tr>
                @foreach ($batch->items as $item)
                    @php $row++; @endphp
                    <tr>
                        <td>{{ $row }}</td>
                        <td class="sku">{{ $item->product->sku }}</td>
                        <td>{{ $item->product->name }}</td>
                        <td class="right">{{ $num($item->quantity) }}</td>
                        <td>{{ $item->product->unit ?: 'pcs' }}</td>
                        <td class="check">☐</td>
                    </tr>
                @endforeach
                @if ($batches->count() > 1)
                    <tr class="subtotal">
                        <td colspan="3" class="right">Subtotal {{ $batch->code }}</td>
                        <td class="right">{{ $num($batch->items->sum('quantity')) }}</td>
                        <td colspan="2">pcs</td>
                    </tr>
                @endif
            @endforeach
            <tr class="grand">
                <td colspan="3">Total {{ $batches->count() }} batch</td>
                <td class="right">{{ $num($grandTotal) }}</td>
                <td colspan="2">pcs potongan</td>
            </tr>
        </tbody>
    </table>

    <p class="small muted" style="margin-top: 10px;">
        Mohon cantumkan nomor batch pada surat jalan saat barang jadi dikirim kembali:
        <span class="codes">{{ $codes->implode(', ') }}</span>.
    </p>

    <table class="sign">
        <tr>
            <td><span>Dibuat oleh<br>{{ $printedBy?->name }}</span></td>
            <td><span>Pengirim<br>&nbsp;</span></td>
            <td><span>Diterima penjahit<br>{{ $supplier->name }}</span></td>
        </tr>
    </table>
</body>
</html>
