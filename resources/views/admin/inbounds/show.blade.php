@php
    $supplierNames = $inbound->supplierNames();
    $lineBatches = $inbound->batchList();
    $mixed = $inbound->isMixedSource();
    $withExpected = $inbound->items->contains(fn ($item) => $item->expected_quantity !== null);
    // Dokumen campuran ditampilkan per asal; dokumen biasa satu kelompok tanpa judul.
    $groups = $mixed ? $inbound->sourceGroups() : collect([['supplier' => null, 'batch' => null, 'items' => $inbound->items]]);
@endphp
<x-app-layout title="Detail Penerimaan Barang">
    <x-ui.page-header :title="$inbound->code" :status="$inbound->statusLabel()" :status-variant="$inbound->statusVariant()" :subtitle="$inbound->date->translatedFormat('d F Y').' · '.($supplierNames->implode(', ') ?: 'Tanpa pemasok')"
                      :back="route('admin.inbounds.index')">
        <x-slot name="actions">
            @if ($inbound->isEditable())
                @can('inbounds.update')
                    <x-ui.button :href="route('admin.inbounds.edit', $inbound)" variant="secondary" icon="pencil">Ubah</x-ui.button>
                @endcan
                @can('inbounds.post')
                    <form method="POST" action="{{ route('admin.inbounds.submit', $inbound) }}">
                        @csrf
                        <x-ui.button type="submit" :icon="auth()->user()->can('inbounds.approve') ? 'check' : 'clock'">
                            {{ auth()->user()->can('inbounds.approve') ? 'Setujui & Posting' : 'Ajukan Persetujuan' }}
                        </x-ui.button>
                    </form>
                @endcan
                @can('inbounds.delete')
                    <x-ui.confirm-delete :action="route('admin.inbounds.destroy', $inbound)"
                                         title="Hapus dokumen ini?"
                                         :description="'Draft '.$inbound->code.' akan dihapus permanen.'" />
                @endcan
            @else
                @include('admin.partials.approval-actions', ['document' => $inbound, 'prefix' => 'inbounds'])
            @endif
        </x-slot>
    </x-ui.page-header>

    <div class="grid grid-cols-1 gap-6 lg:grid-cols-3">
        <div class="space-y-6 lg:col-span-2">
            <x-ui.card title="Baris Barang" :subtitle="$inbound->items->count().' baris · total '.number_format($inbound->totalQuantity(), 0, ',', '.').' unit'" padding="p-0">
                <div class="overflow-x-auto">
                    <table class="erp-table">
                        <thead>
                            <tr>
                                <th>Barang</th>
                                <th class="hidden sm:table-cell">Catatan</th>
                                @if ($withExpected)
                                    <th class="text-right">Surat Jalan</th>
                                @endif
                                <th class="text-right">Jumlah</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($groups as $group)
                            @if ($mixed)
                                <tr class="bg-ink-50/70" data-source-group>
                                    <td colspan="{{ $withExpected ? 4 : 3 }}" class="text-xs leading-relaxed">
                                        <span class="font-semibold text-ink-950">{{ $group['supplier']?->name ?? 'Tanpa pemasok' }}</span>
                                        @if ($group['batch'])
                                            &middot; Batch WIP Jahit
                                            @can('fabrics.view')
                                                <a href="{{ $group['batch']->url() }}" class="font-mono underline underline-offset-2">{{ $group['batch']->code }}</a>
                                            @else
                                                <span class="font-mono">{{ $group['batch']->code }}</span>
                                            @endcan
                                        @endif
                                        <span class="text-ink-400">&middot; {{ number_format((int) $group['items']->sum('quantity'), 0, ',', '.') }} unit</span>
                                    </td>
                                </tr>
                            @endif
                            @foreach ($group['items'] as $item)
                                <tr>
                                    <td>
                                        <a href="{{ route('admin.products.show', $item->product) }}"
                                           class="text-sm font-medium text-ink-950 underline-offset-4 hover:underline">
                                            {{ $item->product->name }}
                                        </a>
                                        <div class="mt-1"><x-ui.sku :value="$item->product->sku" /></div>
                                        @if ($item->note)
                                            <p class="mt-1 text-xs text-ink-500 sm:hidden">{{ $item->note }}</p>
                                        @endif
                                    </td>
                                    <td class="hidden text-sm text-ink-500 sm:table-cell">{{ $item->note ?: '—' }}</td>
                                    @if ($withExpected)
                                        <td class="whitespace-nowrap text-right text-sm">
                                            @if ($item->expected_quantity !== null)
                                                {{ number_format($item->expected_quantity, 0, ',', '.') }}
                                                @if ($item->shortQuantity() > 0)
                                                    <div><x-ui.badge variant="warning">Kurang {{ number_format($item->shortQuantity(), 0, ',', '.') }}</x-ui.badge></div>
                                                @elseif ($item->surplusQuantity() > 0)
                                                    <div><x-ui.badge variant="info">Lebih {{ number_format($item->surplusQuantity(), 0, ',', '.') }}</x-ui.badge></div>
                                                @endif
                                            @else
                                                <span class="text-ink-300">—</span>
                                            @endif
                                        </td>
                                    @endif
                                    <td class="text-right">
                                        <span class="text-sm font-semibold text-ink-950">{{ number_format($item->quantity, 0, ',', '.') }}</span>
                                        <span class="text-xs text-ink-400">{{ $item->product->unit }}</span>
                                    </td>
                                </tr>
                            @endforeach
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </x-ui.card>

            @if ($inbound->note)
                <x-ui.card title="Catatan">
                    <p class="whitespace-pre-line text-sm text-ink-600">{{ $inbound->note }}</p>
                </x-ui.card>
            @endif
        </div>

        <x-ui.card title="Status Dokumen">
            <div class="space-y-5">
                @include('admin.partials.approval-status', ['document' => $inbound])

                <dl class="space-y-3 text-sm">
                    <div class="flex items-center justify-between gap-3">
                        <dt class="text-ink-500">Pemasok</dt>
                        <dd class="text-right font-medium text-ink-950">{{ $supplierNames->implode(', ') ?: '—' }}</dd>
                    </div>
                    @if ($lineBatches->isNotEmpty())
                        <div class="flex items-start justify-between gap-3">
                            <dt class="text-ink-500">Batch WIP Jahit</dt>
                            <dd class="text-right font-medium text-ink-950">
                                @foreach ($lineBatches as $lineBatch)
                                    @can('fabrics.view')
                                        <a href="{{ $lineBatch->url() }}" class="block font-mono underline underline-offset-2">{{ $lineBatch->code }}</a>
                                    @else
                                        <span class="block font-mono">{{ $lineBatch->code }}</span>
                                    @endcan
                                @endforeach
                            </dd>
                        </div>
                    @endif
                    <div class="flex items-center justify-between gap-3">
                        <dt class="text-ink-500">Tanggal</dt>
                        <dd class="font-medium text-ink-950">{{ $inbound->date->translatedFormat('d M Y') }}</dd>
                    </div>
                    <div class="flex items-center justify-between gap-3">
                        <dt class="text-ink-500">Referensi</dt>
                        <dd class="font-mono text-xs text-ink-950">{{ $inbound->reference ?: '—' }}</dd>
                    </div>
                    <div class="flex items-center justify-between gap-3">
                        <dt class="text-ink-500">Dibuat oleh</dt>
                        <dd class="font-medium text-ink-950">{{ $inbound->user?->name ?? '—' }}</dd>
                    </div>
                    <div class="flex items-center justify-between gap-3">
                        <dt class="text-ink-500">Dibuat pada</dt>
                        <dd class="font-medium text-ink-950">{{ $inbound->created_at->translatedFormat('d M Y H:i') }}</dd>
                    </div>
                </dl>
            </div>
        </x-ui.card>
    </div>
</x-app-layout>
