{{--
    Sinkron WIP Jahit: pratinjau baris penerimaan yang salah/tanpa tautan
    batch, lalu jalankan. Lihat App\Support\SewingBatchSync.
--}}
@php
    $fmt = fn ($value) => number_format((int) $value, 0, ',', '.');
    $moves = collect($plan['moves']);
    $nothing = $moves->isEmpty() && empty($plan['mismatched']) && empty($plan['pending']) && empty($plan['unexplained']);
@endphp
<x-app-layout title="Sinkron WIP Jahit">
    <x-ui.page-header title="Sinkron WIP Jahit" icon="refresh" :back="route('admin.fabric-cuttings.index', ['lihat' => 'jahit'])"
                      subtitle="Cocokkan batch WIP Jahit dengan Penerimaan Barang yang sudah disetujui. Jumlah barang dan stok tidak berubah, hanya tautan baris penerimaan ke batchnya." />

    <form method="POST" action="{{ route('admin.sewing-batches.sync.apply') }}" class="space-y-5">
        @csrf

        @if ($nothing)
            <x-ui.card>
                <x-ui.empty-state icon="check" title="Semua sudah sinkron"
                                  description="{{ $plan['open_batches'] }} batch WIP Jahit masih terbuka, dan sisanya memang belum ada di penerimaan mana pun." />
            </x-ui.card>
        @endif

        @if ($moves->isNotEmpty())
            <x-ui.card title="1. Baris penerimaan yang akan ditautkan ulang" padding="p-0"
                       subtitle="Barang sudah diterima dari penjahit yang sama, tetapi barisnya tidak menunjuk batch yang menunggu varian itu. Batch terlama diisi dulu.">
                <div class="overflow-x-auto">
                    <table class="frappe-table">
                        <thead>
                            <tr>
                                <th>Penerimaan</th>
                                <th>Varian</th>
                                <th class="text-right">Pcs</th>
                                <th>Sebelumnya</th>
                                <th>Menjadi</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($moves as $move)
                                <tr>
                                    <td>
                                        <a href="{{ route('admin.inbounds.show', $move['inbound_id']) }}" class="font-mono text-sm font-semibold text-ink-950 hover:underline">{{ $move['inbound_code'] }}</a>
                                        <p class="text-[11px] text-ink-400">{{ \Illuminate\Support\Carbon::parse($move['inbound_date'])->format('d/m/Y') }} · {{ $move['supplier'] }}</p>
                                    </td>
                                    <td class="font-mono text-sm">{{ $move['sku'] }}</td>
                                    <td class="text-right text-sm tabular-nums">
                                        {{ $fmt($move['quantity']) }}
                                        @if ($move['quantity'] < $move['line_quantity'])
                                            <p class="text-[11px] text-ink-400">dari {{ $fmt($move['line_quantity']) }}</p>
                                        @endif
                                    </td>
                                    <td class="text-sm">
                                        <span class="font-mono">{{ $move['from_batch_code'] ?? '—' }}</span>
                                        <p class="text-[11px] text-amber-700">{{ $move['reason'] }}</p>
                                    </td>
                                    <td class="font-mono text-sm font-semibold text-ink-950">{{ $move['to_batch_code'] }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </x-ui.card>
        @endif

        @if (! empty($plan['mismatched']))
            <x-ui.card title="2. Jumlah sudah diterima, tetapi variannya berbeda" padding="p-0"
                       subtitle="Total pcs yang diterima dari batch ini sudah cukup, tetapi variannya lain dari yang tercatat di batch (mis. batch Jumbo, penerimaan Standar). Pilih sesuai barang fisiknya.">
                <div class="divide-y divide-ink-100">
                    @foreach ($plan['mismatched'] as $row)
                        <div class="space-y-2 px-4 py-3 text-sm sm:px-5">
                            <div>
                                <a href="{{ $row['url'] }}" class="font-mono font-semibold text-ink-950 hover:underline">{{ $row['batch_code'] }}</a>
                                <span class="text-ink-500">· {{ $row['supplier'] }}</span>
                                <span class="block text-xs text-ink-600">Di batch (belum diterima): {{ collect($row['left'])->map(fn ($line) => $line['sku'].' '.$line['quantity'])->implode(', ') }}</span>
                                <span class="block text-xs text-ink-600">Diterima: {{ collect($row['received_lines'])->map(fn ($line) => $line['sku'].' '.$line['quantity'])->implode(', ') }}</span>
                            </div>
                            <div class="flex flex-col gap-1.5 sm:flex-row sm:flex-wrap sm:gap-4">
                                <label class="inline-flex items-center gap-2 text-xs">
                                    <input type="radio" name="mismatch[{{ $row['batch_id'] }}]" value="" checked class="h-4 w-4 border-ink-300 text-ink-950 focus:ring-ink-950"> Biarkan dulu
                                </label>
                                @if ($row['can_match'])
                                    <label class="inline-flex items-center gap-2 text-xs" title="Barang fisik sesuai penerimaan; data batch yang salah.">
                                        <input type="radio" name="mismatch[{{ $row['batch_id'] }}]" value="match" class="h-4 w-4 border-ink-300 text-ink-950 focus:ring-ink-950">
                                        Samakan varian batch dengan penerimaan <span class="text-ink-400">(fisik sesuai penerimaan)</span>
                                    </label>
                                @endif
                                <label class="inline-flex items-center gap-2 text-xs" title="Batch selesai dengan alasan otomatis. Stok tidak berubah.">
                                    <input type="radio" name="mismatch[{{ $row['batch_id'] }}]" value="close" class="h-4 w-4 border-ink-300 text-ink-950 focus:ring-ink-950">
                                    Tutup batch <span class="text-ink-400">(batch selesai, data tetap)</span>
                                </label>
                            </div>
                        </div>
                    @endforeach
                </div>
                <p class="border-t border-ink-100 px-4 py-2.5 text-[11px] text-amber-800 sm:px-5">Bila barang fisiknya sesuai batch (penerimaan yang salah input), stok varian ikut salah: koreksi stoknya lewat Penyesuaian Stok, lalu tutup batch.</p>
            </x-ui.card>
        @endif

        @if (! empty($plan['pending']))
            <x-ui.card title="Penerimaan yang belum disetujui" padding="p-0"
                       subtitle="Batch baru berkurang setelah penerimaan ini disetujui. Tidak diubah oleh sinkron.">
                <div class="divide-y divide-ink-100">
                    @foreach ($plan['pending'] as $row)
                        <div class="flex flex-wrap items-center justify-between gap-2 px-4 py-3 text-sm sm:px-5">
                            <a href="{{ route('admin.inbounds.show', $row['inbound_id']) }}" class="font-mono font-semibold text-ink-950 hover:underline">{{ $row['inbound_code'] }}</a>
                            <span class="text-ink-600">{{ $fmt($row['quantity']) }} pcs · {{ implode(', ', $row['batches']) }}</span>
                        </div>
                    @endforeach
                </div>
            </x-ui.card>
        @endif

        @if (! empty($plan['unexplained']))
            <x-ui.card title="Masih di penjahit" padding="p-0"
                       subtitle="Setelah sinkron, sisa ini belum ditemukan di penerimaan mana pun dari penjahitnya. Bila barangnya sebenarnya sudah datang, cek Penerimaan Barang: mungkin dicatat dengan pemasok lain, atau belum dicatat.">
                <div class="divide-y divide-ink-100">
                    @foreach ($plan['unexplained'] as $row)
                        <div class="px-4 py-3 text-sm sm:px-5">
                            <a href="{{ $row['url'] }}" class="font-mono font-semibold text-ink-950 hover:underline">{{ $row['batch_code'] }}</a>
                            <span class="text-ink-500">· {{ $row['supplier'] }}</span>
                            <span class="block text-xs text-ink-600">Dikirim {{ $fmt($row['sent']) }} pcs, diterima {{ $fmt($row['received']) }} pcs. Sisa:
                                {{ collect($row['left'])->map(fn ($line) => $line['sku'].' '.$line['quantity'])->implode(', ') }}</span>
                        </div>
                    @endforeach
                </div>
            </x-ui.card>
        @endif

        @if ($moves->isNotEmpty() || ! empty($plan['mismatched']))
            <div class="flex flex-col gap-2 sm:flex-row sm:items-center sm:justify-end">
                <p class="text-xs text-ink-500 sm:mr-auto">Setiap perubahan tercatat di Riwayat Perubahan dokumen penerimaannya.</p>
                <x-ui.button type="submit" icon="refresh">Jalankan Sinkron</x-ui.button>
            </div>
        @endif
    </form>
</x-app-layout>
