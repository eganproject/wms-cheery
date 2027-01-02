{{--
    Rekap Cutting & Jahit per periode: hasil kerja pemotong (kain terpakai vs
    standar BOM, pcs per produk induk) dan penjahit (diserahkan, diterima, sisa,
    selisih batch ditutup).
--}}
@php
    $n = fn ($value, $decimals = 0) => number_format((float) $value, $decimals, ',', '.');
    $qty = fn ($value) => rtrim(rtrim(number_format((float) $value, 2, ',', '.'), '0'), ',');
@endphp
<x-app-layout title="Rekap Cutting & Jahit">
    @include('admin.fabric-cuttings.partials.header')

    <form method="GET" action="{{ route('admin.fabric-cuttings.index') }}" data-auto-submit
          class="mb-5 flex flex-col gap-3 rounded-2xl border border-ink-100 bg-white p-4 lg:flex-row lg:items-center">
        <input type="hidden" name="lihat" value="rekap">
        <div class="flex-1">
            <x-ui.date-filter label="Periode" :allow-all="false"
                              :range="new \App\Support\DateRange($from->toDateString(), $to->toDateString())" />
        </div>
        <x-ui.button type="submit" variant="secondary" icon="filter" class="lg:flex-none">Terapkan</x-ui.button>
        <x-ui.button :href="route('admin.fabric-cuttings.export', ['from' => $from->toDateString(), 'to' => $to->toDateString()])"
                     variant="secondary" icon="download" class="lg:flex-none">Export Excel</x-ui.button>
    </form>

    <div class="space-y-6">
        <x-ui.card title="Pemotong" padding="p-0"
                   subtitle="Roll diambil menurut tanggal scan keluar; pcs hasil potong menurut tanggal dicatat (termasuk yang disimpan di gudang). Pcs dijumlah per produk induk; klik jumlah varian untuk melihat rinciannya.">
            @if ($report->cutters->isEmpty())
                <p class="px-5 py-6 text-sm text-ink-400">Belum ada cutting pada periode ini.</p>
            @else
                <div class="overflow-x-auto">
                    <table class="erp-table">
                        <thead>
                            <tr>
                                <th>Pemotong / Produk</th>
                                <th class="text-right">Cutting Dimulai</th>
                                <th class="text-right">Roll Diambil</th>
                                <th class="text-right">Pcs Hasil Potong</th>
                            </tr>
                        </thead>
                        @foreach ($report->cutters as $row)
                            <tbody>
                                <tr class="bg-ink-50/70">
                                    <td>
                                        <span class="block text-sm font-semibold text-ink-950">{{ $row['name'] }}</span>
                                        <span class="block text-[11px] text-ink-500">
                                            {{ $row['position'] ? $row['position'].' · ' : '' }}{{ $n($row['groups']) }} produk
                                        </span>
                                    </td>
                                    <td class="text-right text-sm tabular-nums">{{ $n($row['cuttings']) }}</td>
                                    <td class="text-right text-sm tabular-nums">{{ $n($row['rolls']) }}</td>
                                    <td class="text-right text-sm font-bold tabular-nums text-ink-950">{{ $n($row['pieces']) }} pcs</td>
                                </tr>
                            </tbody>
                            @foreach ($report->cutterGroups->where('cutter', $row['name']) as $group)
                                <tbody x-data="{ open: false }">
                                    <tr>
                                        <td class="pl-8">
                                            @include('admin.fabric-cuttings.partials.report-group-name', ['group' => $group])
                                        </td>
                                        <td></td>
                                        <td></td>
                                        <td class="text-right text-sm font-semibold tabular-nums">{{ $n($group['pieces']) }} pcs</td>
                                    </tr>
                                    @if ($group['is_variant'])
                                        @foreach ($group['variants'] as $line)
                                            <tr x-show="open" x-cloak class="bg-ink-50/30">
                                                <td class="pl-14 text-xs">
                                                    <span class="text-ink-700">{{ $line['variant'] }}</span>
                                                    <x-ui.sku :value="$line['sku']" :label="false" class="ml-1" />
                                                </td>
                                                <td></td>
                                                <td></td>
                                                <td class="text-right text-xs tabular-nums text-ink-600">{{ $n($line['pieces']) }}</td>
                                            </tr>
                                        @endforeach
                                    @endif
                                </tbody>
                            @endforeach
                        @endforeach
                    </table>
                </div>
            @endif
        </x-ui.card>

        <x-ui.card title="Pemakaian Kain per Pemotong" padding="p-0"
                   subtitle="Standar BOM = pcs hasil potong × BOM kain. Selisih = terpakai − reject/hilang − standar; plus berarti kain terpakai lebih banyak dari standar, wajar selama cutting belum selesai diserahkan.">
            @if ($report->fabrics->isEmpty())
                <p class="px-5 py-6 text-sm text-ink-400">Belum ada kain keluar untuk cutting pada periode ini.</p>
            @else
                <div class="overflow-x-auto">
                    <table class="erp-table">
                        <thead>
                            <tr>
                                <th>Pemotong</th>
                                <th>Kain</th>
                                <th class="text-right">Terpakai</th>
                                <th class="text-right" title="Kain reject/hilang yang dicatat di cutting; tidak dihitung sebagai pemborosan pemotong">Reject/Hilang</th>
                                <th class="text-right">Standar BOM</th>
                                <th class="text-right">Selisih</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($report->fabrics as $row)
                                <tr>
                                    <td class="text-sm font-medium text-ink-950">{{ $row['cutter'] }}</td>
                                    <td class="text-sm">
                                        <span class="block font-mono text-[11px] text-ink-500">{{ $row['fabric']->sku }}</span>
                                        <span class="block text-ink-950">{{ $row['fabric']->displayName() }}</span>
                                    </td>
                                    <td class="text-right text-sm tabular-nums">{{ $qty($row['used']) }} {{ $row['fabric']->unit }}</td>
                                    <td class="text-right text-sm tabular-nums {{ $row['lost'] > 0 ? 'text-amber-700' : 'text-ink-400' }}">{{ $row['lost'] > 0 ? $qty($row['lost']).' '.$row['fabric']->unit : '—' }}</td>
                                    <td class="text-right text-sm tabular-nums">{{ $row['standard'] === null ? '—' : $qty($row['standard']).' '.$row['fabric']->unit }}</td>
                                    <td @class(['text-right text-sm font-semibold tabular-nums',
                                                'text-rose-600' => ($row['difference'] ?? 0) > 0,
                                                'text-emerald-600' => ($row['difference'] ?? 0) < 0])>
                                        {{ $row['difference'] === null ? '—' : ($row['difference'] > 0 ? '+' : '').$qty($row['difference']).' '.$row['fabric']->unit }}
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </x-ui.card>

        <x-ui.card title="Penjahit" padding="p-0"
                   subtitle="Batch yang dikirim ke penjahit pada periode ini. Diterima = penerimaan barang yang sudah disetujui. Jumlah per produk induk; klik jumlah varian untuk melihat rinciannya.">
            @if ($report->tailors->isEmpty())
                <p class="px-5 py-6 text-sm text-ink-400">Belum ada batch WIP Jahit pada periode ini.</p>
            @else
                <div class="overflow-x-auto">
                    <table class="erp-table">
                        <thead>
                            <tr>
                                <th>Penjahit / Produk</th>
                                <th class="text-right">Batch</th>
                                <th class="text-right">Diserahkan</th>
                                <th class="text-right">Diterima</th>
                                <th class="text-right">Sisa di Penjahit</th>
                                <th class="text-right">Selisih Ditutup</th>
                            </tr>
                        </thead>
                        @foreach ($report->tailors as $row)
                            <tbody>
                                <tr class="bg-ink-50/70">
                                    <td>
                                        <span class="block text-sm font-semibold text-ink-950">{{ $row['name'] }}</span>
                                        <span class="block text-[11px] text-ink-500">{{ $n($row['groups']) }} produk</span>
                                    </td>
                                    <td class="text-right text-sm tabular-nums">{{ $n($row['batches']) }}</td>
                                    <td class="text-right text-sm font-bold tabular-nums text-ink-950">{{ $n($row['handed']) }}</td>
                                    <td class="text-right text-sm font-bold tabular-nums text-ink-950">{{ $n($row['received']) }}</td>
                                    <td class="text-right text-sm font-bold tabular-nums text-ink-950">{{ $n($row['open']) }}</td>
                                    <td @class(['text-right text-sm font-bold tabular-nums', 'text-rose-600' => $row['closed_short'] > 0])>{{ $n($row['closed_short']) }}</td>
                                </tr>
                            </tbody>
                            @foreach ($report->tailorGroups->where('tailor', $row['name']) as $group)
                                <tbody x-data="{ open: false }">
                                    <tr>
                                        <td class="pl-8">
                                            @include('admin.fabric-cuttings.partials.report-group-name', ['group' => $group])
                                        </td>
                                        <td></td>
                                        <td class="text-right text-sm font-semibold tabular-nums">{{ $n($group['handed']) }}</td>
                                        <td class="text-right text-sm font-semibold tabular-nums">{{ $n($group['received']) }}</td>
                                        <td class="text-right text-sm font-semibold tabular-nums {{ $group['open'] ? '' : 'text-ink-300' }}">{{ $n($group['open']) }}</td>
                                        <td @class(['text-right text-sm font-semibold tabular-nums', 'text-rose-600' => $group['closed_short'] > 0, 'text-ink-300' => ! $group['closed_short']])>{{ $n($group['closed_short']) }}</td>
                                    </tr>
                                    @if ($group['is_variant'])
                                        @foreach ($group['variants'] as $line)
                                            <tr x-show="open" x-cloak class="bg-ink-50/30">
                                                <td class="pl-14 text-xs">
                                                    <span class="text-ink-700">{{ $line['variant'] }}</span>
                                                    <x-ui.sku :value="$line['sku']" :label="false" class="ml-1" />
                                                </td>
                                                <td></td>
                                                <td class="text-right text-xs tabular-nums text-ink-600">{{ $n($line['handed']) }}</td>
                                                <td class="text-right text-xs tabular-nums text-ink-600">{{ $n($line['received']) }}</td>
                                                <td class="text-right text-xs tabular-nums text-ink-600">{{ $n($line['open']) }}</td>
                                                <td class="text-right text-xs tabular-nums text-ink-600">{{ $n($line['closed_short']) }}</td>
                                            </tr>
                                        @endforeach
                                    @endif
                                </tbody>
                            @endforeach
                        @endforeach
                    </table>
                </div>
            @endif
        </x-ui.card>
    </div>
</x-app-layout>
