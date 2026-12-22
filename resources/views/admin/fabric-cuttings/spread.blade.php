{{--
    Sebaran Hasil Jahit: hasil potong tiap batch tersebar ke mana (gudang /
    penjahit mana), berapa yang sudah masuk Penerimaan Barang, berapa yang
    belum, dan batch mana yang angkanya tidak cocok dengan penerimaan.
--}}
@php
    $fmt = fn ($value) => number_format((int) $value, 0, ',', '.');
    $keep = request()->only('supplier_id', 'search', 'kondisi', 'from', 'to', 'range');
    $t = $spread->totals;
@endphp
<x-app-layout title="Sebaran Hasil Jahit">
    @include('admin.fabric-cuttings.partials.header')

    <form method="GET" action="{{ route('admin.fabric-cuttings.index') }}" data-auto-submit
          class="mb-5 flex flex-col gap-3 rounded-2xl border border-ink-100 bg-white p-4">
        <input type="hidden" name="lihat" value="sebaran">
        @if ($display === 'batch')
            <input type="hidden" name="tampil" value="batch">
        @endif
        <div class="flex flex-1 flex-col gap-3 lg:flex-row lg:items-center">
            <div class="relative flex-1">
                <span class="pointer-events-none absolute inset-y-0 left-0 flex w-8 items-center justify-center text-ink-500">
                    <x-icon name="search" class="h-4 w-4" />
                </span>
                <x-text-input type="search" name="search" :value="request('search')" placeholder="Cari SKU, no. batch (JHT-), cutting (CT-), atau penerimaan..." class="pl-8" />
            </div>
            <x-ui.select name="supplier_id" class="lg:w-52">
                <option value="">Semua penjahit</option>
                @foreach ($tailors as $tailor)
                    <option value="{{ $tailor->id }}" @selected((int) request('supplier_id') === $tailor->id)>{{ $tailor->name }}</option>
                @endforeach
            </x-ui.select>
            <x-ui.select name="kondisi" class="lg:w-52">
                @foreach (\App\Support\SewingSpread::CONDITIONS as $key => $label)
                    <option value="{{ $key }}" @selected($condition === $key)>{{ $label }}</option>
                @endforeach
            </x-ui.select>
        </div>
        <div class="flex flex-col gap-3 lg:flex-row lg:items-center">
            <div class="flex-1">
                <x-ui.date-filter label="Tanggal potong" :range="$range" />
            </div>
            <x-ui.button type="submit" variant="secondary" icon="filter" class="lg:flex-none">Terapkan</x-ui.button>
            <x-ui.button :href="route('admin.fabric-cuttings.spread-export', $keep)" variant="secondary" icon="download" class="lg:flex-none" data-no-ajax>Excel</x-ui.button>
        </div>
    </form>

    <div class="mb-4 grid grid-cols-2 gap-3 lg:grid-cols-3 xl:grid-cols-6">
        <div class="rounded-xl border border-ink-100 bg-white px-4 py-3">
            <p class="text-xs text-ink-500">Hasil potong</p>
            <p class="mt-1 text-lg font-semibold tabular-nums text-ink-950">{{ $fmt($t['cut']) }} pcs</p>
            <p class="text-[11px] text-ink-400">{{ $fmt($t['batches']) }} batch</p>
        </div>
        <div class="rounded-xl border border-ink-100 bg-white px-4 py-3">
            <p class="text-xs text-ink-500">Masuk penerimaan</p>
            <p class="mt-1 text-lg font-semibold tabular-nums text-emerald-700">{{ $fmt($t['received']) }} pcs</p>
            <p class="text-[11px] text-ink-400">Penerimaan Barang disetujui</p>
        </div>
        <div class="rounded-xl border border-ink-100 bg-white px-4 py-3">
            <p class="text-xs text-ink-500">Belum diterima</p>
            <p class="mt-1 text-lg font-semibold tabular-nums text-ink-950">{{ $fmt($t['warehouse'] + $t['tailor']) }} pcs</p>
            <p class="text-[11px] text-ink-400">Gudang {{ $fmt($t['warehouse']) }} · penjahit {{ $fmt($t['tailor']) }}</p>
        </div>
        <div class="rounded-xl border border-ink-100 bg-white px-4 py-3">
            <p class="flex items-center gap-1 text-xs text-ink-500">Ditutup tanpa diterima
                <x-ui.hint text="Sisa batch yang ditutup manual lewat Tutup Batch. Pcs ini tidak pernah masuk Penerimaan Barang." /></p>
            <p class="mt-1 text-lg font-semibold tabular-nums {{ $t['closed_short'] > 0 ? 'text-rose-700' : 'text-ink-950' }}">{{ $fmt($t['closed_short']) }} pcs</p>
            <p class="text-[11px] text-ink-400">Tidak ada di penerimaan</p>
        </div>
        <div class="rounded-xl border border-ink-100 bg-white px-4 py-3">
            <p class="flex items-center gap-1 text-xs text-ink-500">Lebih / di luar batch
                <x-ui.hint text="Diterima melebihi yang dikirim di batch itu, atau SKU yang tidak ada di isi batch. Biasanya penerimaan memilih batch yang salah." /></p>
            <p class="mt-1 text-lg font-semibold tabular-nums {{ $t['over'] + $t['outside'] > 0 ? 'text-amber-700' : 'text-ink-950' }}">{{ $fmt($t['over'] + $t['outside']) }} pcs</p>
            <p class="text-[11px] text-ink-400">Belum disetujui {{ $fmt($t['pending']) }} pcs</p>
        </div>
        <a href="{{ route('admin.fabric-cuttings.index', ['lihat' => 'sebaran', 'tampil' => 'batch', 'kondisi' => 'cek'] + request()->only('supplier_id', 'search', 'from', 'to', 'range')) }}"
           class="rounded-xl border px-4 py-3 transition hover:bg-ink-50 {{ $t['flagged'] > 0 ? 'border-rose-200 bg-rose-50/40' : 'border-ink-100 bg-white' }}">
            <p class="text-xs text-ink-500">Perlu dicek</p>
            <p class="mt-1 text-lg font-semibold tabular-nums {{ $t['flagged'] > 0 ? 'text-rose-700' : 'text-ink-950' }}">{{ $fmt($t['flagged']) }} batch</p>
            <p class="text-[11px] text-ink-400">Tidak cocok dengan penerimaan</p>
        </a>
    </div>

    <div class="mb-4 inline-flex rounded-lg bg-control p-1">
        <a href="{{ route('admin.fabric-cuttings.index', ['lihat' => 'sebaran'] + $keep) }}"
           class="rounded-md px-3 py-1.5 text-sm font-semibold {{ $display === 'barang' ? 'bg-white text-ink-950 shadow-sm' : 'text-ink-500' }}">Per Barang</a>
        <a href="{{ route('admin.fabric-cuttings.index', ['lihat' => 'sebaran', 'tampil' => 'batch'] + $keep) }}"
           class="rounded-md px-3 py-1.5 text-sm font-semibold {{ $display === 'batch' ? 'bg-white text-ink-950 shadow-sm' : 'text-ink-500' }}">Per Batch</a>
    </div>

    @if ($display === 'barang')
        <div class="space-y-6">
            <div class="overflow-hidden rounded-2xl border border-ink-100 bg-white">
                @if ($spread->products->isEmpty())
                    <x-ui.empty-state icon="layers" title="Belum ada hasil jahit" description="Tidak ada batch hasil potong yang cocok dengan saringan ini." />
                @else
                    <div class="overflow-x-auto">
                        <table class="erp-table">
                            <thead>
                                <tr>
                                    <th>Barang / SKU</th>
                                    <th class="text-right">Hasil Potong</th>
                                    <th class="text-right">Diterima</th>
                                    <th class="text-right">Di Gudang</th>
                                    <th class="text-right">Di Penjahit</th>
                                    <th class="text-right">Ditutup<br>Tanpa Diterima</th>
                                    <th>Tersebar ke</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($spread->products as $row)
                                    <tr>
                                        <td>
                                            <div class="flex items-center gap-2">
                                                <x-ui.product-image :product="$row['product']" size="xs" />
                                                <span class="min-w-0">
                                                    <span class="block font-mono text-sm font-semibold text-ink-950">{{ $row['product']->sku }}</span>
                                                    <span class="block truncate text-[11px] text-ink-500">{{ $row['product']->name }} · {{ $row['batches'] }} batch</span>
                                                </span>
                                            </div>
                                        </td>
                                        <td class="text-right text-sm font-semibold tabular-nums">{{ $fmt($row['cut']) }}</td>
                                        <td class="text-right text-sm tabular-nums text-emerald-700">{{ $fmt($row['received']) }}</td>
                                        <td class="text-right text-sm tabular-nums {{ $row['warehouse'] ? 'text-amber-700' : 'text-ink-300' }}">{{ $fmt($row['warehouse']) }}</td>
                                        <td class="text-right text-sm tabular-nums {{ $row['tailor'] ? '' : 'text-ink-300' }}">{{ $fmt($row['tailor']) }}</td>
                                        <td class="text-right text-sm tabular-nums {{ $row['closed_short'] ? 'font-semibold text-rose-700' : 'text-ink-300' }}">{{ $fmt($row['closed_short']) }}</td>
                                        <td class="text-xs text-ink-600">
                                            @php
                                                // Yang masih ada sisanya / ditutup ditampilkan duluan; sisanya dilipat.
                                                $places = collect($row['spread'])->sortByDesc(fn ($info) => [$info['open'] + $info['closed_short'], $info['sent']]);
                                                $placeLine = fn ($place, $info) => '<span class="font-medium text-ink-950">'.e($place).'</span>: '.$fmt($info['sent']).' pcs, diterima '.$fmt($info['received'])
                                                    .($info['open'] ? '<span class="font-medium">, sisa '.$fmt($info['open']).'</span>' : '')
                                                    .($info['closed_short'] ? '<span class="text-rose-700">, ditutup tanpa diterima '.$fmt($info['closed_short']).'</span>' : '');
                                            @endphp
                                            @foreach ($places->take(2) as $place => $info)
                                                <span class="block">{!! $placeLine($place, $info) !!}</span>
                                            @endforeach
                                            @if ($places->count() > 2)
                                                <details class="group">
                                                    <summary class="cursor-pointer list-none font-medium text-sky-700 hover:underline">
                                                        <span class="group-open:hidden">… +{{ $places->count() - 2 }} lainnya</span>
                                                        <span class="hidden group-open:inline">Sembunyikan</span>
                                                    </summary>
                                                    @foreach ($places->skip(2) as $place => $info)
                                                        <span class="block">{!! $placeLine($place, $info) !!}</span>
                                                    @endforeach
                                                </details>
                                            @endif
                                            @if ($row['over'] || $row['pending'])
                                                <span class="block text-amber-700">
                                                    {{ $row['over'] ? 'Lebih terima '.$fmt($row['over']).' pcs' : '' }}{{ $row['over'] && $row['pending'] ? ' · ' : '' }}{{ $row['pending'] ? 'belum disetujui '.$fmt($row['pending']).' pcs' : '' }}
                                                </span>
                                            @endif
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif
            </div>

            @if ($spread->tailors->isNotEmpty())
                <x-ui.card title="Per Penjahit" padding="p-0" subtitle="Hasil potong yang dikirim ke tiap penjahit dan yang masih disimpan di gudang.">
                    <div class="overflow-x-auto">
                        <table class="erp-table">
                            <thead>
                                <tr>
                                    <th>Penjahit</th>
                                    <th class="text-right">Batch</th>
                                    <th class="text-right">Hasil Potong</th>
                                    <th class="text-right">Diterima</th>
                                    <th class="text-right">Belum Diterima</th>
                                    <th class="text-right">Ditutup Tanpa Diterima</th>
                                    <th class="text-right">Lebih Terima</th>
                                    <th class="text-right">Perlu Dicek</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($spread->tailors as $row)
                                    <tr>
                                        <td class="text-sm font-semibold text-ink-950">{{ $row['name'] }}</td>
                                        <td class="text-right text-sm tabular-nums">{{ $fmt($row['batches']) }}</td>
                                        <td class="text-right text-sm tabular-nums">{{ $fmt($row['cut']) }}</td>
                                        <td class="text-right text-sm tabular-nums text-emerald-700">{{ $fmt($row['received']) }}</td>
                                        <td class="text-right text-sm font-semibold tabular-nums">{{ $fmt($row['open']) }}</td>
                                        <td class="text-right text-sm tabular-nums {{ $row['closed_short'] ? 'text-rose-700' : 'text-ink-300' }}">{{ $fmt($row['closed_short']) }}</td>
                                        <td class="text-right text-sm tabular-nums {{ $row['over'] ? 'text-amber-700' : 'text-ink-300' }}">{{ $fmt($row['over']) }}</td>
                                        <td class="text-right text-sm tabular-nums {{ $row['flagged'] ? 'font-semibold text-rose-700' : 'text-ink-300' }}">{{ $fmt($row['flagged']) }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </x-ui.card>
            @endif
        </div>
    @else
        <div class="overflow-hidden rounded-2xl border border-ink-100 bg-white">
            @if ($batchRows->isEmpty())
                <x-ui.empty-state icon="layers" title="Tidak ada batch" description="Tidak ada batch yang cocok dengan saringan ini." />
            @else
                <div class="overflow-x-auto">
                    <table class="erp-table">
                        <thead>
                            <tr>
                                <th><x-ui.sort key="tanggal" first="desc">No. Batch</x-ui.sort></th>
                                <th>Posisi</th>
                                <th>Barang (pcs dikirim → diterima)</th>
                                <th class="text-right"><x-ui.sort key="pcs" first="desc">Pcs</x-ui.sort></th>
                                <th class="text-right"><x-ui.sort key="diterima" first="desc">Diterima</x-ui.sort></th>
                                <th class="text-right"><x-ui.sort key="sisa" first="desc">Belum</x-ui.sort></th>
                                <th>Penerimaan Barang</th>
                                <th>Status</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($batchRows as $row)
                                @php($batch = $row['batch'])
                                <tr class="{{ $row['flags'] ? 'bg-rose-50/40' : '' }}">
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
                                    <td class="align-top text-xs text-ink-600">
                                        <span class="block text-sm font-medium text-ink-950">{{ $batch->productName() }}</span>
                                        @foreach ($row['lines'] as $line)
                                            <span class="block">
                                                <span class="font-mono">{{ $line['product']?->sku ?? '?' }}</span>
                                                {{ $fmt($line['cut']) }} → <span class="{{ $line['received'] + $line['over'] < $line['cut'] ? 'font-semibold text-ink-950' : 'text-emerald-700' }}">{{ $fmt($line['received'] + $line['over']) }}</span>
                                            </span>
                                        @endforeach
                                        @foreach ($row['outside_lines'] as $line)
                                            <span class="block text-amber-700"><span class="font-mono">{{ $line['product']?->sku ?? '?' }}</span> diterima {{ $fmt($line['quantity']) }} (di luar batch)</span>
                                        @endforeach
                                    </td>
                                    <td class="align-top text-right text-sm tabular-nums">{{ $fmt($row['cut']) }}</td>
                                    <td class="align-top text-right text-sm tabular-nums text-emerald-700">{{ $fmt($row['received']) }}</td>
                                    <td class="align-top text-right text-sm font-semibold tabular-nums">
                                        @if ($row['closed_short'])
                                            <span class="text-rose-700" title="Ditutup tanpa diterima">{{ $fmt($row['closed_short']) }}</span>
                                        @else
                                            {{ $fmt($row['open']) }}
                                        @endif
                                    </td>
                                    <td class="align-top text-xs">
                                        @forelse ($row['inbounds'] as $in)
                                            <span class="block">
                                                <a href="{{ route('admin.inbounds.show', $in['id']) }}" class="font-mono font-semibold text-ink-950 underline underline-offset-2">{{ $in['code'] }}</a>
                                                <span class="text-ink-500">{{ $in['date']->format('d/m') }} · {{ $fmt($in['quantity']) }} pcs</span>
                                                @unless ($in['posted'])
                                                    <span class="text-amber-700">(belum disetujui)</span>
                                                @endunless
                                            </span>
                                        @empty
                                            <span class="text-ink-400">Belum ada</span>
                                        @endforelse
                                    </td>
                                    <td class="align-top">
                                        @php($variant = ['Ditutup' => 'gray', 'Selesai' => 'success', 'Di Gudang' => 'warning', 'Di Penjahit' => 'info'][$row['status']])
                                        <x-ui.badge :variant="$variant" :title="$batch->close_reason">{{ $row['status'] }}</x-ui.badge>
                                        @if ($batch->closed_at && $batch->close_reason)
                                            <p class="mt-1 max-w-[14rem] text-[11px] text-ink-500">Alasan: {{ $batch->close_reason }}</p>
                                        @endif
                                        @foreach ($row['flags'] as $flag)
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
                <x-ui.pagination :paginator="$batchRows" unit="batch" />
            @endif
        </div>
    @endif
</x-app-layout>
