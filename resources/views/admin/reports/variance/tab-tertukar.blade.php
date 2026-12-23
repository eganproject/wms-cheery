@php($num = fn ($value) => number_format((int) $value, 0, ',', '.'))
<div class="mb-3 rounded-xl border border-sky-100 bg-sky-50 px-4 py-3 text-sm text-sky-800">
    Dalam satu opname, varian dari induk yang sama selisih berlawanan dengan jumlah mirip (contoh M −3, L +3).
    Kemungkinan barangnya <strong>tertukar saat diambil atau ditaruh</strong>, bukan hilang. Cek label dan penataan raknya.
</div>
<div class="overflow-hidden rounded-2xl border border-ink-100 bg-white">
    @if ($swaps->isEmpty())
        <x-ui.empty-state icon="check-circle" title="Tidak ada varian tertukar" description="Tidak ditemukan pasangan varian yang selisih berlawanan pada opname di periode ini." />
    @else
        <div class="overflow-x-auto">
            <table class="erp-table">
                <thead>
                    <tr>
                        <th>Opname</th>
                        <th>Varian kurang</th>
                        <th class="text-right">Kurang</th>
                        <th>Varian lebih</th>
                        <th class="text-right">Lebih</th>
                        <th>Rak</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($swaps as $pair)
                        <tr>
                            <td class="whitespace-nowrap text-sm">
                                <a href="{{ route('admin.opnames.show', $pair->opname_id) }}" class="font-medium text-ink-950 hover:underline">{{ $pair->opname }}</a>
                                <p class="text-xs text-ink-400">{{ $pair->at->translatedFormat('d M Y') }}</p>
                            </td>
                            <td class="text-sm"><span class="font-mono font-semibold">{{ $pair->short->sku }}</span><p class="text-xs text-ink-500">{{ $pair->short->name }}</p></td>
                            <td class="text-right text-sm"><span class="font-semibold text-rose-600">−{{ $num($pair->short_qty) }}</span></td>
                            <td class="text-sm"><span class="font-mono font-semibold">{{ $pair->surplus->sku }}</span><p class="text-xs text-ink-500">{{ $pair->surplus->name }}</p></td>
                            <td class="text-right text-sm"><span class="font-semibold text-emerald-600">+{{ $num($pair->surplus_qty) }}</span></td>
                            <td class="whitespace-nowrap text-sm">{{ collect([$pair->short->location, $pair->surplus->location])->filter()->unique()->implode(' / ') ?: '—' }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        <x-ui.pagination :paginator="$swaps" unit="pasangan" />
    @endif
</div>
