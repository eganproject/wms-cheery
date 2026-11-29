{{-- Tujuan QR surat jalan gabungan ke penjahit (tanpa login). --}}
@php
    $num = fn ($value) => number_format((int) $value, 0, ',', '.');
    $supplier = $batches->first()->supplier;
@endphp
<x-guest-layout title="Surat Jalan Gabungan" heading="Surat Jalan ke Penjahit" :subheading="$batches->count().' batch · '.($supplier?->name ?? 'Di gudang')">
    <div class="space-y-5 text-sm">
        <dl class="grid grid-cols-3 gap-3 rounded-lg bg-ink-50 p-3">
            <div>
                <dt class="text-[11px] text-ink-500">Dikirim</dt>
                <dd class="font-semibold tabular-nums text-ink-950">{{ $num($batches->sum('handed_total')) }} pcs</dd>
            </div>
            <div>
                <dt class="text-[11px] text-ink-500">Diterima</dt>
                <dd class="font-semibold tabular-nums text-ink-950">{{ $num($batches->sum('received_total')) }} pcs</dd>
            </div>
            <div>
                <dt class="text-[11px] text-ink-500">Sisa</dt>
                <dd class="font-semibold tabular-nums text-ink-950">{{ $num($batches->sum('outstanding_total')) }} pcs</dd>
            </div>
        </dl>

        <div>
            <p class="mb-2 font-semibold text-ink-950">Batch</p>
            @foreach ($batches as $batch)
                <a href="{{ $batch->deliveryNoteUrl() }}" class="block border-b border-ink-100 py-2.5 hover:bg-ink-50">
                    <div class="flex items-center justify-between gap-3">
                        <p class="font-mono text-xs font-semibold text-ink-950">{{ $batch->code }}</p>
                        @if ($batch->closed_at)
                            <x-ui.badge variant="gray">Ditutup</x-ui.badge>
                        @elseif ($batch->inWarehouse())
                            <x-ui.badge variant="warning">Di Gudang</x-ui.badge>
                        @elseif ($batch->outstanding_total === 0)
                            <x-ui.badge variant="success">Selesai diterima</x-ui.badge>
                        @else
                            <x-ui.badge variant="info">Sedang dijahit</x-ui.badge>
                        @endif
                    </div>
                    <p class="truncate text-xs text-ink-700">{{ $batch->productName() }}</p>
                    <p class="text-xs tabular-nums text-ink-500">
                        {{ $batch->cutting?->code ?? 'Input manual' }} · kirim {{ $num($batch->handed_total) }} · terima {{ $num($batch->received_total) }} · sisa {{ $num($batch->outstanding_total) }} pcs
                    </p>
                </a>
            @endforeach
        </div>

        <p class="text-center text-[11px] text-ink-400">Ketuk batch untuk rincian dan riwayatnya. Data terkini per {{ now()->format('d/m/Y H:i') }}</p>
    </div>
</x-guest-layout>
