@php
    $num = fn ($value) => number_format((int) $value, 0, ',', '.');
    $sources = \App\Services\StockVarianceService::SOURCES;
@endphp
<x-app-layout :title="'Selisih '.$product->sku">
    <x-ui.page-header :title="$product->sku" icon="warning"
                      :subtitle="$product->name.' · rak '.($product->location ?: 'belum diisi').' · '.$filters->label().($filters->internalSource() ? ' · sumber: '.\App\Support\StockVarianceFilters::internalSources()[$filters->internalSource()] : '')">
        <x-slot name="actions">
            <x-ui.button :href="route('admin.reports.variance', $filters->periodQuery() + array_filter(['sumber' => $filters->internalSource()]))" variant="secondary" icon="arrow-left">Kembali</x-ui.button>
            @can('movements.view')
                <x-ui.button :href="route('admin.movements.index', ['product_id' => $product->id] + $filters->periodQuery())" variant="secondary" icon="chart">Mutasi Stok</x-ui.button>
            @endcan
            @can('opnames.create')
                <form method="POST" action="{{ route('admin.reports.variance.opname') }}">
                    @csrf
                    <input type="hidden" name="product_ids[]" value="{{ $product->id }}">
                    <x-ui.button type="submit" icon="opname">Hitung ulang (opname)</x-ui.button>
                </form>
            @endcan
        </x-slot>
    </x-ui.page-header>

    <div class="grid grid-cols-2 gap-4 xl:grid-cols-5">
        <x-ui.stat-card label="Kejadian" :value="$num($detail['count']).'×'" icon="warning" accent
                        :hint="$detail['rawan'] ? 'Rawan: sering selisih' : 'Belum masuk Rawan'" />
        <x-ui.stat-card label="Unit Kurang" :value="$num($detail['short'])" icon="arrow-down-left" />
        <x-ui.stat-card label="Unit Lebih" :value="$num($detail['surplus'])" icon="arrow-up-right" />
        <x-ui.stat-card label="Stok Habis di QC" :value="$num($detail['phantom']).'×'" icon="scan" />
        <x-ui.stat-card label="Rasio Kurang" icon="chart"
                        :value="$detail['ratio'] !== null ? str_replace('.', ',', (string) $detail['ratio']).'%' : '—'"
                        :hint="'dari '.$num($detail['outgoing']).' unit terjual'" />
    </div>

    <div class="mt-5 overflow-hidden rounded-2xl border border-ink-100 bg-white">
        @if ($detail['events']->isEmpty())
            <x-ui.empty-state icon="check-circle" title="Tidak ada selisih" description="SKU ini tidak pernah selisih pada periode ini." />
        @else
            <div class="overflow-x-auto">
                <table class="erp-table">
                    <thead>
                        <tr>
                            <th>Tanggal</th>
                            <th>Sumber</th>
                            <th>Dokumen</th>
                            <th class="text-right">Selisih</th>
                            <th>Dicatat</th>
                            <th>Disetujui</th>
                            <th>Catatan</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($detail['events'] as $event)
                            <tr>
                                <td class="whitespace-nowrap text-sm">{{ $event->at->translatedFormat('d M Y H:i') }}</td>
                                <td>
                                    <x-ui.badge :variant="$event->source === 'stok_hantu' ? 'warning' : 'neutral'">{{ $sources[$event->source] ?? $event->source }}</x-ui.badge>
                                    @if ($event->edit_stock)
                                        <x-ui.badge variant="outline">Edit Stok</x-ui.badge>
                                    @endif
                                </td>
                                <td class="text-sm">
                                    @if ($event->url)
                                        <a href="{{ $event->url }}" class="font-medium text-ink-950 hover:underline">{{ $event->document }}</a>
                                    @else
                                        {{ $event->document }}
                                    @endif
                                </td>
                                <td class="whitespace-nowrap text-right text-sm font-semibold">
                                    @if ($event->source === 'stok_hantu')
                                        <span class="text-amber-600" title="Tidak mengubah saldo: diganti SKU lain">{{ $num($event->phantom_units) }} diganti</span>
                                    @elseif ($event->quantity < 0)
                                        <span class="text-rose-600">−{{ $num(abs($event->quantity)) }}</span>
                                    @else
                                        <span class="text-emerald-600">+{{ $num($event->quantity) }}</span>
                                    @endif
                                </td>
                                <td class="text-sm">{{ $event->user ?? '—' }}</td>
                                <td class="text-sm">{{ $event->approver ?? '—' }}</td>
                                <td class="max-w-xs text-sm text-ink-500">{{ $event->note ?: '—' }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </div>
</x-app-layout>
