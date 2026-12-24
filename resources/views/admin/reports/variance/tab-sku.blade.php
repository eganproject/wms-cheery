@php
    $num = fn ($value) => number_format((int) $value, 0, ',', '.');
    $sources = \App\Services\StockVarianceService::SOURCES;
@endphp
{{-- Centang SKU lalu buka satu sesi opname khusus untuk menghitung ulang. --}}
<form method="POST" action="{{ route('admin.reports.variance.opname') }}"
      x-data="{ picked: [] }" class="overflow-hidden rounded-2xl border border-ink-100 bg-white">
    @csrf
    @if ($rows->isEmpty())
        <x-ui.empty-state icon="check-circle" title="Tidak ada selisih"
                          description="Tidak ada SKU yang selisih pada periode dan saringan ini. Perluas periode atau ubah saringan." />
    @else
        @can('opnames.create')
            <div class="flex flex-wrap items-center justify-between gap-2 border-b border-ink-100 px-4 py-2.5 text-sm">
                <p class="text-ink-500">
                    <span x-show="picked.length === 0">Centang barang untuk dihitung ulang lewat opname.</span>
                    <span x-show="picked.length > 0" x-cloak><span class="font-semibold text-ink-950" x-text="picked.length"></span> barang dipilih</span>
                </p>
                <x-ui.button type="submit" size="sm" icon="opname" x-bind:disabled="picked.length === 0">
                    Buat opname dari daftar ini
                </x-ui.button>
            </div>
        @endcan

        <div class="overflow-x-auto">
            <table class="erp-table">
                <thead>
                    <tr>
                        @can('opnames.create')
                            <th class="w-8">
                                <x-ui.checkbox title="Pilih semua di halaman ini"
                                               x-on:change="picked = $event.target.checked ? @js($rows->pluck('product.id')->map(fn ($id) => (string) $id)->values()) : []" />
                            </th>
                        @endcan
                        <th><x-ui.sort key="sku">Barang</x-ui.sort></th>
                        <th>Rak</th>
                        <th class="text-right"><span class="inline-flex items-center gap-1"><x-ui.sort key="kejadian">Kejadian</x-ui.sort> <x-ui.hint text="Berapa kali SKU ini selisih: per baris opname, per dokumen penyesuaian/edit stok, dan per kali stok habis di QC Kemas." /></span></th>
                        <th class="text-right"><x-ui.sort key="kurang">Kurang</x-ui.sort></th>
                        <th class="text-right"><x-ui.sort key="lebih">Lebih</x-ui.sort></th>
                        <th class="text-right"><span class="inline-flex items-center gap-1"><x-ui.sort key="rasio">Rasio</x-ui.sort> <x-ui.hint text="Unit kurang dibanding unit yang terjual pada periode yang sama. 5% = dari setiap 100 unit terjual, 5 hilang dari catatan." /></span></th>
                        <th>Sumber</th>
                        <th><x-ui.sort key="terbaru">Terakhir</x-ui.sort></th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($rows as $row)
                        <tr class="align-top">
                            @can('opnames.create')
                                <td><x-ui.checkbox name="product_ids[]" :value="$row->product->id" x-model="picked" /></td>
                            @endcan
                            <td>
                                <div class="flex items-start gap-3">
                                    <x-ui.product-image :product="$row->product" size="sm" />
                                    <div class="min-w-0">
                                        <a href="{{ route('admin.reports.variance.show', ['product' => $row->product] + $filters->periodQuery() + array_filter(['sumber' => $filters->internalSource()])) }}"
                                           class="font-mono text-sm font-semibold text-ink-950 hover:underline">{{ $row->product->sku }}</a>
                                        <p class="max-w-xs truncate text-xs text-ink-500">{{ $row->product->name }}</p>
                                        @if ($row->rawan)
                                            <x-ui.badge variant="danger" icon="warning" class="mt-1">Rawan</x-ui.badge>
                                        @endif
                                    </div>
                                </div>
                            </td>
                            <td class="whitespace-nowrap text-sm">{{ $row->product->location ?: '—' }}</td>
                            <td class="text-right text-sm font-semibold text-ink-950">{{ $num($row->events) }}×</td>
                            <td class="text-right text-sm"><span class="{{ $row->short > 0 ? 'font-semibold text-rose-600' : 'text-ink-300' }}">{{ $row->short > 0 ? '−'.$num($row->short) : '0' }}</span></td>
                            <td class="text-right text-sm"><span class="{{ $row->surplus > 0 ? 'font-semibold text-emerald-600' : 'text-ink-300' }}">{{ $row->surplus > 0 ? '+'.$num($row->surplus) : '0' }}</span></td>
                            <td class="whitespace-nowrap text-right text-sm">
                                @if ($row->ratio !== null)
                                    {{ str_replace('.', ',', (string) $row->ratio) }}%
                                    <p class="text-[11px] text-ink-400">dari {{ $num($row->outgoing) }} terjual</p>
                                @else
                                    <span class="text-ink-300" title="Tidak ada penjualan pada periode ini">—</span>
                                @endif
                            </td>
                            <td>
                                <div class="flex max-w-xs flex-wrap gap-1">
                                    @foreach ($row->sources as $source => $count)
                                        <x-ui.badge :variant="$source === 'stok_hantu' ? 'warning' : 'neutral'">{{ $sources[$source] ?? $source }} {{ $count }}×</x-ui.badge>
                                    @endforeach
                                    @if ($row->edit_stock > 0)
                                        <x-ui.badge variant="outline" title="Sebagian koreksi dilakukan lewat Edit Stok di Master Barang">Edit Stok {{ $row->edit_stock }}×</x-ui.badge>
                                    @endif
                                </div>
                            </td>
                            <td class="whitespace-nowrap text-sm">
                                <p class="text-ink-950">{{ $row->last_at->translatedFormat('d M Y') }}</p>
                                <p class="text-xs text-ink-400">{{ $row->last_by ?? '—' }}</p>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>

        <x-ui.pagination :paginator="$rows" unit="barang" />
    @endif
</form>
