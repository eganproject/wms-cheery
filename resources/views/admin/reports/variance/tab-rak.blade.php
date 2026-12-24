@php($num = fn ($value) => number_format((int) $value, 0, ',', '.'))
<div class="mb-3 rounded-xl border border-sky-100 bg-sky-50 px-4 py-3 text-sm text-sky-800">
    Rak yang paling sering selisih, menurut lokasi rak barang saat ini. Rak di urutan atas layak dicek penataan dan labelnya.
</div>
<div class="overflow-hidden rounded-2xl border border-ink-100 bg-white">
    @if ($locationRows->isEmpty())
        <x-ui.empty-state icon="check-circle" title="Tidak ada selisih" description="Tidak ada SKU yang selisih pada periode dan saringan ini." />
    @else
        <div class="overflow-x-auto">
            <table class="erp-table">
                <thead>
                    <tr>
                        <th>Lokasi Rak</th>
                        <th class="text-right">SKU Selisih</th>
                        <th class="text-right">SKU Rawan</th>
                        <th class="text-right">Kejadian</th>
                        <th class="text-right">Kurang</th>
                        <th class="text-right">Lebih</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($locationRows as $row)
                        <tr>
                            <td class="text-sm font-medium">
                                <a class="hover:underline" href="{{ route('admin.reports.variance', $filters->periodQuery() + array_filter(['location' => $row->location ?? \App\Support\StockVarianceFilters::NO_LOCATION, 'sumber' => $filters->internalSource()])) }}">{{ $row->location ?? 'Belum ada lokasi' }}</a>
                            </td>
                            <td class="text-right text-sm">{{ $num($row->products) }}</td>
                            <td class="text-right text-sm"><span class="{{ $row->rawan > 0 ? 'font-semibold text-rose-600' : 'text-ink-300' }}">{{ $num($row->rawan) }}</span></td>
                            <td class="text-right text-sm font-semibold">{{ $num($row->events) }}×</td>
                            <td class="text-right text-sm"><span class="font-semibold text-rose-600">{{ $row->short > 0 ? '−'.$num($row->short) : '0' }}</span></td>
                            <td class="text-right text-sm"><span class="font-semibold text-emerald-600">{{ $row->surplus > 0 ? '+'.$num($row->surplus) : '0' }}</span></td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        <x-ui.pagination :paginator="$locationRows" unit="rak" />
    @endif
</div>
