@php($num = fn ($value) => number_format((int) $value, 0, ',', '.'))
<div class="mb-3 rounded-xl border border-sky-100 bg-sky-50 px-4 py-3 text-sm text-sky-800">
    Siapa yang mencatat dan menyetujui selisih. Ini untuk melihat siapa yang perlu dibimbing cara menghitung atau mencatat, bukan untuk menyalahkan:
    selisih paling sering ditemukan oleh yang paling rajin menghitung.
</div>
<div class="overflow-hidden rounded-2xl border border-ink-100 bg-white">
    @if ($userRows->isEmpty())
        <x-ui.empty-state icon="users" title="Belum ada data" description="Tidak ada selisih yang tercatat pada periode ini." />
    @else
        <div class="overflow-x-auto">
            <table class="erp-table">
                <thead>
                    <tr>
                        <th>Petugas</th>
                        <th class="text-right"><span class="inline-flex items-center gap-1">Mencatat <x-ui.hint text="Baris opname yang dihitungnya, dokumen penyesuaian/edit stok yang dibuatnya, dan substitusi stok habis di QC Kemas." /></span></th>
                        <th class="text-right">Menyetujui</th>
                        <th class="text-right">SKU</th>
                        <th class="text-right">Kurang</th>
                        <th class="text-right">Lebih</th>
                        <th class="text-right">Stok habis di QC</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($userRows as $row)
                        <tr>
                            <td class="text-sm font-medium">{{ $row->name }}</td>
                            <td class="text-right text-sm font-semibold">{{ $num($row->recorded) }}×</td>
                            <td class="text-right text-sm">{{ $num($row->approved) }}×</td>
                            <td class="text-right text-sm">{{ $num($row->products) }}</td>
                            <td class="text-right text-sm"><span class="font-semibold text-rose-600">{{ $row->short > 0 ? '−'.$num($row->short) : '0' }}</span></td>
                            <td class="text-right text-sm"><span class="font-semibold text-emerald-600">{{ $row->surplus > 0 ? '+'.$num($row->surplus) : '0' }}</span></td>
                            <td class="text-right text-sm">{{ $num($row->phantom) }}×</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        <x-ui.pagination :paginator="$userRows" unit="petugas" />
    @endif
</div>
