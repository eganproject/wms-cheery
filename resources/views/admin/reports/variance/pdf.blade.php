{{-- Barang Sering Selisih versi PDF. Dirender dompdf: CSS sederhana, tanpa harga. --}}
@php
    $num = fn ($value) => number_format((int) $value, 0, ',', '.');
    $sources = \App\Services\StockVarianceService::SOURCES;
@endphp
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <title>Barang Sering Selisih</title>
    <style>
        @page { margin: 12mm 10mm; }
        body { font-family: "DejaVu Sans", sans-serif; font-size: 8pt; color: #111; }
        h1 { font-size: 15pt; margin: 0 0 2px; }
        h2 { font-size: 11pt; margin: 14px 0 4px; }
        .muted { color: #666; }
        .small { font-size: 7pt; }
        .summary { width: 100%; border-collapse: collapse; margin: 8px 0 10px; }
        .summary td { border: 1px solid #ccc; padding: 5px 7px; }
        .summary .value { font-size: 13pt; font-weight: bold; }
        table.list { width: 100%; border-collapse: collapse; }
        table.list th { background: #111; color: #fff; font-size: 7pt; text-align: left; padding: 4px; }
        table.list td { border-bottom: 1px solid #ddd; padding: 4px; vertical-align: top; }
        table.list tr { page-break-inside: avoid; }
        .right, table.list th.right { text-align: right; }
        .sku { font-family: "DejaVu Sans Mono", monospace; font-weight: bold; }
        .minus { color: #b42318; font-weight: bold; }
        .plus { color: #067647; font-weight: bold; }
        .rawan { color: #b42318; font-weight: bold; font-size: 7pt; }
        footer { position: fixed; bottom: -8mm; left: 0; right: 0; font-size: 7pt; color: #777; }
        footer .page:after { content: "Halaman " counter(page); }
    </style>
</head>
<body>
    <footer>
        <span>Barang Sering Selisih · dicetak {{ now()->translatedFormat('d F Y H:i') }}</span>
        <span class="page" style="float: right;"></span>
    </footer>

    <h1>Barang Sering Selisih</h1>
    <p class="muted small">Periode {{ $filters->label() }} · tampilan: {{ \App\Support\StockVarianceFilters::VIEWS[$filters->view] }}.
        Rawan = selisih {{ \App\Services\StockVarianceService::RAWAN }}× atau lebih. Barang rusak tidak dihitung sebagai selisih.</p>

    <table class="summary">
        <tr>
            <td><span class="muted small">SKU selisih</span><br><span class="value">{{ $num($summary['products']) }}</span> <span class="small muted">{{ $num($summary['rawan']) }} rawan</span></td>
            <td><span class="muted small">Unit kurang</span><br><span class="value" style="color:#b42318">{{ $num($summary['short']) }}</span></td>
            <td><span class="muted small">Unit lebih</span><br><span class="value" style="color:#067647">{{ $num($summary['surplus']) }}</span></td>
            <td><span class="muted small">Stok habis di QC</span><br><span class="value">{{ $num($summary['phantom']) }}×</span></td>
            <td><span class="muted small">Akurasi opname</span><br><span class="value">{{ $summary['accuracy'] !== null ? str_replace('.', ',', (string) $summary['accuracy']).'%' : '—' }}</span></td>
        </tr>
    </table>

    <table class="list">
        <thead>
            <tr>
                <th>No</th>
                <th>SKU</th>
                <th>Nama barang</th>
                <th>Rak</th>
                <th class="right">Kejadian</th>
                <th class="right">Kurang</th>
                <th class="right">Lebih</th>
                <th class="right">Rasio</th>
                <th>Sumber</th>
                <th>Terakhir</th>
            </tr>
        </thead>
        <tbody>
            @forelse ($rows as $row)
                <tr>
                    <td>{{ $loop->iteration }}</td>
                    <td class="sku">{{ $row->product->sku }} @if ($row->rawan)<br><span class="rawan">RAWAN</span>@endif</td>
                    <td>{{ $row->product->name }}</td>
                    <td>{{ $row->product->location ?: '—' }}</td>
                    <td class="right">{{ $num($row->events) }}×</td>
                    <td class="right minus">{{ $row->short > 0 ? '−'.$num($row->short) : '0' }}</td>
                    <td class="right plus">{{ $row->surplus > 0 ? '+'.$num($row->surplus) : '0' }}</td>
                    <td class="right">{{ $row->ratio !== null ? str_replace('.', ',', (string) $row->ratio).'%' : '—' }}</td>
                    <td class="small">{{ collect($row->sources)->map(fn ($c, $s) => ($sources[$s] ?? $s).' '.$c.'×')->implode(', ') }}</td>
                    <td class="small">{{ $row->last_at->translatedFormat('d M Y') }}<br>{{ $row->last_by ?? '' }}</td>
                </tr>
            @empty
                <tr><td colspan="10" class="muted">Tidak ada SKU yang selisih pada periode ini.</td></tr>
            @endforelse
        </tbody>
    </table>

    @if ($swaps->isNotEmpty())
        <h2>Varian tertukar</h2>
        <p class="muted small">Varian satu induk yang selisih berlawanan dengan jumlah mirip dalam opname yang sama: kemungkinan tertukar, bukan hilang.</p>
        <table class="list">
            <thead>
                <tr><th>Opname</th><th>Tanggal</th><th>Varian kurang</th><th class="right">Kurang</th><th>Varian lebih</th><th class="right">Lebih</th><th>Rak</th></tr>
            </thead>
            <tbody>
                @foreach ($swaps as $pair)
                    <tr>
                        <td>{{ $pair->opname }}</td>
                        <td>{{ $pair->at->translatedFormat('d M Y') }}</td>
                        <td class="sku">{{ $pair->short->sku }}</td>
                        <td class="right minus">−{{ $num($pair->short_qty) }}</td>
                        <td class="sku">{{ $pair->surplus->sku }}</td>
                        <td class="right plus">+{{ $num($pair->surplus_qty) }}</td>
                        <td>{{ collect([$pair->short->location, $pair->surplus->location])->filter()->unique()->implode(' / ') ?: '—' }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif
    @php($ext = $external['totals'])
    <h2>Kurang dari pihak luar</h2>
    <p class="muted small">Barang yang sudah kurang sejak datang dari luar gudang. Dalam unit, tanpa harga. Pengganti belum datang = keadaan saat ini.</p>
    <table class="list">
        <thead>
            <tr><th>Sumber</th><th class="right">Kurang</th><th>Keterangan</th></tr>
        </thead>
        <tbody>
            <tr><td>Pemasok (kurang dari surat jalan)</td><td class="right minus">{{ $num($ext['supplier']) }} pcs</td><td class="small">{{ $external['suppliers']->map(fn ($r) => $r->name.' '.$num($r->short))->implode(', ') ?: '—' }}</td></tr>
            <tr><td>Penjahit (batch ditutup tidak lengkap)</td><td class="right minus">{{ $num($ext['tailor']) }} pcs</td><td class="small">{{ $num($ext['tailor_waiting']) }} pcs masih ditunggu · {{ $external['tailors']->filter(fn ($r) => $r->closed_short > 0)->map(fn ($r) => $r->name.' '.$num($r->closed_short))->implode(', ') ?: '—' }}</td></tr>
            <tr><td>Retur marketplace tidak lengkap</td><td class="right minus">{{ $num($ext['return']) }} pcs</td><td class="small">{{ $num($ext['return_receipts']) }} paket retur</td></tr>
            <tr><td>Pengganti pemasok belum datang</td><td class="right">{{ $num($ext['replacement']) }} pcs</td><td class="small">{{ $external['replacements']->pluck('disposal.code')->unique()->count() }} dokumen barang rusak</td></tr>
            <tr><td>Kain reject &amp; hilang</td><td class="right">{{ $num($ext['fabric']) }} catatan</td><td class="small">{{ collect($ext['fabric_by_unit'])->map(fn ($q, $u) => \App\Models\Fabric::formatQuantity($q, $u))->implode(' + ') ?: '—' }}</td></tr>
        </tbody>
    </table>

    @if ($external['supplierLines']->isNotEmpty())
        <h2>Kiriman pemasok yang kurang</h2>
        <table class="list">
            <thead>
                <tr><th>Tanggal</th><th>Penerimaan</th><th>Pemasok</th><th>SKU</th><th>Barang</th><th class="right">Surat Jalan</th><th class="right">Diterima</th><th class="right">Kurang</th></tr>
            </thead>
            <tbody>
                @foreach ($external['supplierLines'] as $line)
                    <tr>
                        <td>{{ $line->inbound->date->translatedFormat('d M Y') }}</td>
                        <td>{{ $line->inbound->code }}</td>
                        <td>{{ $line->supplier }}</td>
                        <td class="sku">{{ $line->product?->sku }}</td>
                        <td>{{ $line->product?->name }}</td>
                        <td class="right">{{ $num($line->expected) }}</td>
                        <td class="right">{{ $num($line->received) }}</td>
                        <td class="right minus">−{{ $num($line->short) }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif
</body>
</html>
