{{--
    Detail Sebaran Hasil Jahit satu barang (SKU): semua tempat hasil
    potongnya tersebar, dan semua batch beserta penerimaan barangnya.
--}}
@php
    $fmt = fn ($value) => number_format((int) $value, 0, ',', '.');
    $back = route('admin.fabric-cuttings.index', ['lihat' => 'sebaran'] + request()->only('supplier_id', 'from', 'to', 'range'));
    $places = collect($row['spread'] ?? [])->sortByDesc(fn ($info) => [$info['open'] + $info['closed_short'], $info['sent']]);
@endphp
<x-app-layout :title="'Sebaran '.$product->sku">
    <x-ui.page-header :title="'Sebaran '.$product->sku" :back="$back"
                      :subtitle="$product->name.($product->group ? ' · '.$product->group->name : '').'. Hasil potong barang ini tersebar ke mana, dan berapa yang sudah masuk Penerimaan Barang.'" />

    <form method="GET" action="{{ route('admin.fabric-cuttings.spread-show', $product) }}" data-auto-submit
          class="mb-5 flex flex-col gap-3 rounded-2xl border border-ink-100 bg-white p-4 lg:flex-row lg:items-center">
        <x-ui.select name="supplier_id" class="lg:w-56">
            <option value="">Semua penjahit</option>
            @foreach ($tailors as $tailor)
                <option value="{{ $tailor->id }}" @selected((int) request('supplier_id') === $tailor->id)>{{ $tailor->name }}</option>
            @endforeach
        </x-ui.select>
        <div class="flex-1">
            <x-ui.date-filter label="Tanggal potong" :range="$range" />
        </div>
        <x-ui.button type="submit" variant="secondary" icon="filter" class="lg:flex-none">Terapkan</x-ui.button>
    </form>

    @if (! $row)
        <div class="rounded-2xl border border-ink-100 bg-white">
            <x-ui.empty-state icon="layers" title="Belum ada hasil jahit" description="Barang ini belum ada di batch hasil potong untuk saringan ini." />
        </div>
    @else
        <div class="mb-5 grid grid-cols-2 gap-3 lg:grid-cols-3 xl:grid-cols-6">
            @foreach ([
                ['Hasil potong', $row['cut'], 'text-ink-950', $row['batches'].' batch'],
                ['Masuk penerimaan', $row['received'], 'text-emerald-700', 'Penerimaan disetujui'],
                ['Di gudang', $row['warehouse'], $row['warehouse'] ? 'text-amber-700' : 'text-ink-950', 'Belum ke penjahit'],
                ['Di penjahit', $row['tailor'], 'text-ink-950', 'Belum diterima'],
                ['Ditutup tanpa diterima', $row['closed_short'], $row['closed_short'] ? 'text-rose-700' : 'text-ink-950', 'Tidak ada di penerimaan'],
                ['Lebih terima', $row['over'], $row['over'] ? 'text-amber-700' : 'text-ink-950', 'Belum disetujui '.$fmt($row['pending']).' pcs'],
            ] as [$label, $value, $color, $hint])
                <div class="rounded-xl border border-ink-100 bg-white px-4 py-3">
                    <p class="text-xs text-ink-500">{{ $label }}</p>
                    <p class="mt-1 text-lg font-semibold tabular-nums {{ $color }}">{{ $fmt($value) }} pcs</p>
                    <p class="text-[11px] text-ink-400">{{ $hint }}</p>
                </div>
            @endforeach
        </div>

        <div class="space-y-6">
            <x-ui.card title="Tersebar ke" padding="p-0" subtitle="Semua tempat hasil potong barang ini berada: gudang dan tiap penjahit.">
                <div class="overflow-x-auto">
                    <table class="erp-table">
                        <thead>
                            <tr>
                                <th>Tempat</th>
                                <th class="text-right">Dikirim / Dipotong</th>
                                <th class="text-right">Diterima</th>
                                <th class="text-right">Masih di Sana</th>
                                <th class="text-right">Ditutup Tanpa Diterima</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($places as $place => $info)
                                <tr>
                                    <td class="text-sm font-semibold text-ink-950">{{ $place }}</td>
                                    <td class="text-right text-sm tabular-nums">{{ $fmt($info['sent']) }}</td>
                                    <td class="text-right text-sm tabular-nums text-emerald-700">{{ $fmt($info['received']) }}</td>
                                    <td class="text-right text-sm font-semibold tabular-nums {{ $info['open'] ? '' : 'text-ink-300' }}">{{ $fmt($info['open']) }}</td>
                                    <td class="text-right text-sm tabular-nums {{ $info['closed_short'] ? 'font-semibold text-rose-700' : 'text-ink-300' }}">{{ $fmt($info['closed_short']) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </x-ui.card>

            <x-ui.card title="Batch" padding="p-0" subtitle="Setiap batch yang berisi barang ini, jumlah barang ini saja, dan penerimaan barang yang merujuknya.">
                <div class="flex flex-wrap items-center gap-3 border-b border-ink-100 px-5 py-2.5 text-xs text-ink-500">
                    <span>Diterima dibanding hasil potong:</span>
                    <span class="indicator-pill bg-emerald-50 text-emerald-700">Pas</span>
                    <span class="indicator-pill bg-amber-50 text-amber-700">Kurang</span>
                    <span class="indicator-pill bg-rose-50 text-rose-700">Lebih</span>
                    <span class="text-ink-400">Belum ada penerimaan = abu-abu</span>
                </div>
                <div class="overflow-x-auto">
                    <table class="erp-table">
                        <thead>
                            <tr>
                                <th>No. Batch</th>
                                <th>Posisi</th>
                                <th class="text-right">Pcs</th>
                                <th class="text-right">Diterima</th>
                                <th class="text-right">Belum</th>
                                <th>Penerimaan Barang</th>
                                <th>Status</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($batches as $batchRow)
                                @php
                                    $batch = $batchRow['batch'];
                                    $line = $batchRow['lines']->firstWhere('product_id', $product->id);
                                    $inbounds = $batchRow['inbounds']->filter(fn ($in) => ($in['by_product'][$product->id] ?? 0) > 0);
                                @endphp
                                @continue(! $line)
                                @php
                                    // Penanda jumlah diterima dibanding hasil potong: pas, kurang, atau lebih.
                                    $got = $line['received'] + $line['over'];
                                    $diff = $got - $line['cut'];
                                    $mark = match (true) {
                                        $diff > 0 => ['Lebih '.$fmt($diff), 'bg-rose-50 text-rose-700', 'text-rose-700', 'border-l-4 border-l-rose-400 bg-rose-50/40'],
                                        $diff === 0 => ['Pas', 'bg-emerald-50 text-emerald-700', 'text-emerald-700', ''],
                                        $got > 0 || $batch->closed_at => ['Kurang '.$fmt(-$diff), 'bg-amber-50 text-amber-700', 'text-amber-700', 'border-l-4 border-l-amber-400 bg-amber-50/40'],
                                        default => [null, '', 'text-ink-400', ''],
                                    };
                                @endphp
                                <tr class="{{ $mark[3] }}">
                                    <td class="align-top">
                                        <a href="{{ $batch->url() }}" class="whitespace-nowrap font-mono text-sm font-semibold text-ink-950 hover:underline">{{ $batch->code }}</a>
                                        <p class="text-[11px] text-ink-400">{{ $batch->date->format('d/m/Y') }} · {{ $batch->cutting?->code ?? 'input manual' }}</p>
                                    </td>
                                    <td class="align-top text-sm">
                                        @if ($batch->inWarehouse())
                                            <span class="font-medium text-amber-700">Gudang</span>
                                        @else
                                            <span class="font-medium text-ink-950">{{ $batch->supplier->name }}</span>
                                            <p class="text-[11px] text-ink-400">dikirim {{ ($batch->sent_at ?? $batch->date)->format('d/m/Y') }}</p>
                                        @endif
                                    </td>
                                    <td class="align-top text-right text-sm tabular-nums">{{ $fmt($line['cut']) }}</td>
                                    <td class="align-top text-right text-sm tabular-nums">
                                        <span class="font-semibold {{ $mark[2] }}">{{ $fmt($got) }}</span>
                                        @if ($mark[0])
                                            <span class="mt-1 block"><span class="indicator-pill {{ $mark[1] }}">{{ $mark[0] }}</span></span>
                                        @endif
                                    </td>
                                    <td class="align-top text-right text-sm font-semibold tabular-nums">
                                        @if ($line['closed_short'])
                                            <span class="text-rose-700" title="Ditutup tanpa diterima">{{ $fmt($line['closed_short']) }}</span>
                                        @else
                                            {{ $fmt($line['warehouse'] + $line['tailor']) }}
                                        @endif
                                    </td>
                                    <td class="align-top text-xs">
                                        @forelse ($inbounds as $in)
                                            <span class="block">
                                                <a href="{{ route('admin.inbounds.show', $in['id']) }}" class="font-mono font-semibold text-ink-950 underline underline-offset-2">{{ $in['code'] }}</a>
                                                <span class="text-ink-500">{{ $in['date']->format('d/m') }} · {{ $fmt($in['by_product'][$product->id]) }} pcs</span>
                                                @unless ($in['posted'])
                                                    <span class="text-amber-700">(belum disetujui)</span>
                                                @endunless
                                            </span>
                                        @empty
                                            <span class="text-ink-400">Belum ada</span>
                                        @endforelse
                                    </td>
                                    <td class="align-top">
                                        @php($variant = ['Ditutup' => 'gray', 'Selesai' => 'success', 'Di Gudang' => 'warning', 'Di Penjahit' => 'info'][$batchRow['status']])
                                        <x-ui.badge :variant="$variant">{{ $batchRow['status'] }}</x-ui.badge>
                                        @if ($batch->closed_at && $batch->close_reason)
                                            <p class="mt-1 max-w-[14rem] text-[11px] text-ink-500">Alasan: {{ $batch->close_reason }}</p>
                                        @endif
                                        @foreach ($batchRow['flags'] as $flag)
                                            <p class="mt-1 flex max-w-[16rem] items-start gap-1 text-[11px] font-medium text-rose-700">
                                                <x-icon name="warning" class="mt-0.5 h-3 w-3 shrink-0" />{{ $flag }}
                                            </p>
                                        @endforeach
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </x-ui.card>
        </div>
    @endif
</x-app-layout>
