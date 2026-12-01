{{-- WIP Jahit > Ringkasan per Barang: pcs yang masih dalam proses per SKU. --}}
@php
    $fmt = fn ($value) => number_format((int) $value, 0, ',', '.');
@endphp

<div class="mb-4 grid grid-cols-2 gap-3 lg:grid-cols-4">
    <div class="rounded-xl border border-ink-100 bg-white px-4 py-3">
        <p class="text-xs text-ink-500">Total dalam proses</p>
        <p class="mt-1 text-lg font-semibold tabular-nums text-ink-950">{{ $fmt($wip->totals['total']) }} pcs</p>
        <p class="text-[11px] text-ink-400">{{ $fmt($wip->totals['products']) }} barang · {{ $fmt($wip->totals['skus']) }} SKU</p>
    </div>
    <div class="rounded-xl border border-ink-100 bg-white px-4 py-3">
        <p class="text-xs text-ink-500">Hasil potong di gudang</p>
        <p class="mt-1 text-lg font-semibold tabular-nums text-amber-700">{{ $fmt($wip->totals['warehouse']) }} pcs</p>
        <p class="text-[11px] text-ink-400">Belum dikirim ke penjahit</p>
    </div>
    <div class="rounded-xl border border-ink-100 bg-white px-4 py-3">
        <p class="text-xs text-ink-500">Di penjahit</p>
        <p class="mt-1 text-lg font-semibold tabular-nums text-ink-950">{{ $fmt($wip->totals['tailor']) }} pcs</p>
        <p class="text-[11px] text-ink-400">Belum diterima jadi barang</p>
    </div>
    <div class="rounded-xl border border-ink-100 bg-white px-4 py-3">
        <p class="text-xs text-ink-500">Cutting berjalan</p>
        <p class="mt-1 text-lg font-semibold tabular-nums text-ink-950">{{ $fmt($wip->totals['cuttings']) }}</p>
        <p class="text-[11px] text-ink-400">Pcs-nya diketahui setelah hasil potong dicatat</p>
    </div>
</div>

<div class="overflow-hidden rounded-2xl border border-ink-100 bg-white">
    @if ($wip->groups->isEmpty())
        <x-ui.empty-state icon="layers" title="Tidak ada barang dalam proses"
                          description="Belum ada hasil potong di gudang atau pcs di penjahit yang belum diterima." />
    @else
        <div class="overflow-x-auto">
            <table class="erp-table">
                <thead>
                    <tr>
                        <th>Barang / SKU</th>
                        <th class="text-right">Di Gudang</th>
                        <th class="text-right">Di Penjahit</th>
                        <th class="text-right">Total Proses</th>
                        <th>Penjahit</th>
                        <th>Terlama Dikirim</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($wip->groups as $group)
                        <tr class="bg-ink-50/70">
                            <td>
                                <div class="flex items-center gap-2">
                                    <x-ui.product-image :product="$group['product']" size="xs" />
                                    <span class="min-w-0">
                                        <span class="block truncate font-semibold text-ink-950">{{ $group['name'] }}</span>
                                        <span class="block text-[11px] text-ink-500">
                                            {{ $group['rows']->count() }} SKU
                                            @if ($group['cuttings'] > 0)
                                                · <span class="font-medium text-amber-700">{{ $group['cuttings'] }} cutting berjalan</span>
                                            @endif
                                        </span>
                                    </span>
                                </div>
                            </td>
                            <td class="text-right text-sm font-semibold tabular-nums">{{ $fmt($group['warehouse']) }}</td>
                            <td class="text-right text-sm font-semibold tabular-nums">{{ $fmt($group['tailor']) }}</td>
                            <td class="text-right text-sm font-bold tabular-nums text-ink-950">{{ $fmt($group['total']) }}</td>
                            <td></td>
                            <td class="text-sm text-ink-700">{{ $group['oldest']?->format('d/m/Y') ?? '—' }}</td>
                        </tr>
                        @foreach ($group['rows'] as $row)
                            <tr>
                                <td class="pl-12 text-sm">
                                    <a href="{{ route('admin.fabric-cuttings.index', ['lihat' => 'jahit', 'search' => $row['product']->sku] + request()->only('supplier_id')) }}"
                                       class="font-mono text-[13px] font-semibold text-ink-950 hover:underline" title="Lihat batch SKU ini">{{ $row['product']->sku }}</a>
                                    <span class="block truncate text-[11px] text-ink-500">{{ $row['product']->name }} · {{ $row['batches'] }} batch</span>
                                </td>
                                <td class="text-right text-sm tabular-nums {{ $row['warehouse'] ? 'text-amber-700' : 'text-ink-300' }}">{{ $fmt($row['warehouse']) }}</td>
                                <td class="text-right text-sm tabular-nums {{ $row['tailor'] ? '' : 'text-ink-300' }}">{{ $fmt($row['tailor']) }}</td>
                                <td class="text-right text-sm font-semibold tabular-nums">{{ $fmt($row['total']) }}</td>
                                <td class="text-xs text-ink-700">
                                    {{ collect($row['tailors'])->map(fn ($qty, $name) => $name.' '.$fmt($qty))->implode(' · ') ?: '—' }}
                                </td>
                                <td class="text-sm">
                                    @if ($row['oldest'])
                                        <span class="text-ink-700">{{ $row['oldest']->format('d/m/Y') }}</span>
                                        <span class="block text-[11px] {{ $row['age'] > 14 ? 'font-semibold text-red-600' : 'text-ink-400' }}">{{ $row['age'] }} hari lalu</span>
                                    @else
                                        <span class="text-ink-300">—</span>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</div>
