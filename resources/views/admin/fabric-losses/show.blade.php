@php
    use App\Models\FabricLoss;
    $fabric = $loss->fabric;
@endphp

<x-app-layout :title="$loss->code">
    <x-ui.page-header :title="$loss->typeLabel().' '.$loss->code"
                      :subtitle="$loss->roll->code.' · '.$fabric->displayName().' · '.$loss->stageLabel().' · '.$loss->date->format('d/m/Y')"
                      :back="route('admin.fabric-losses.index')"
                      :status="$loss->isCancelled() ? 'Dibatalkan' : 'Aktif'"
                      :statusVariant="$loss->isCancelled() ? 'gray' : ($loss->isReject() ? 'warning' : 'danger')">
        <x-slot name="actions">
            @if (! $loss->isCancelled())
                @can('fabrics.adjust')
                    <form method="POST" action="{{ route('admin.fabric-losses.cancel', $loss) }}"
                          onsubmit="return confirm('Batalkan catatan {{ $loss->code }}?{{ $loss->reducesRoll() ? ' Jumlahnya kembali ke roll '.$loss->roll->code.'.' : '' }}')">
                        @csrf
                        <x-ui.button type="submit" variant="secondary" icon="x-circle">Batalkan Catatan</x-ui.button>
                    </form>
                @endcan
            @endif
        </x-slot>
    </x-ui.page-header>

    <div class="grid grid-cols-1 gap-6 lg:grid-cols-3">
        <div class="space-y-6 lg:col-span-2">
            <x-ui.card title="Rincian">
                <dl class="grid grid-cols-1 gap-x-6 gap-y-4 text-sm sm:grid-cols-2">
                    <div><dt class="text-ink-500">Jenis</dt><dd class="font-semibold text-ink-950">{{ $loss->typeLabel() }}</dd></div>
                    <div><dt class="text-ink-500">Alasan</dt><dd class="font-semibold text-ink-950">{{ $loss->reasonLabel() ?? '—' }}</dd></div>
                    <div><dt class="text-ink-500">Jumlah</dt><dd class="font-semibold text-rose-600 {{ $loss->isCancelled() ? 'line-through' : '' }}">{{ $fabric->format($loss->quantity) }}</dd></div>
                    <div>
                        <dt class="text-ink-500">Ditemukan</dt>
                        <dd class="font-semibold text-ink-950">
                            {{ $loss->stageLabel() }}
                            @if ($loss->cutting)
                                · <a href="{{ route('admin.fabric-cuttings.show', $loss->cutting) }}" class="font-mono underline underline-offset-2">{{ $loss->cutting->code }}</a>
                                @if ($loss->cutting->employee) <span class="font-normal text-ink-500">(pemotong {{ $loss->cutting->employee->name }})</span> @endif
                            @endif
                        </dd>
                    </div>
                    <div>
                        <dt class="text-ink-500">Roll</dt>
                        <dd><a href="{{ route('admin.fabrics.show', $fabric) }}" class="font-mono font-semibold hover:underline">{{ $loss->roll->code }}</a>
                            <span class="block text-[11px] text-ink-500">{{ $fabric->sku }} · {{ $fabric->displayName() }} · sisa sekarang {{ $fabric->format($loss->roll->quantity) }}</span></dd>
                    </div>
                    <div>
                        <dt class="text-ink-500">Pengaruh ke stok</dt>
                        <dd class="text-ink-800">
                            @if ($loss->reducesRoll())
                                Sisa roll dikurangi {{ $fabric->format($loss->quantity) }}{{ $loss->movement ? ' (sisa sesudahnya '.$fabric->format($loss->movement->balance_after).')' : '' }}.
                            @else
                                Tidak mengubah stok; kain sudah keluar ke cutting. Dipisahkan dari kain terpakai.
                            @endif
                        </dd>
                    </div>
                    @if ($loss->roll->receipt)
                        <div><dt class="text-ink-500">Kain masuk</dt><dd><a href="{{ route('admin.fabric-receipts.show', $loss->roll->receipt) }}" class="font-mono hover:underline">{{ $loss->roll->receipt->code }}</a> · {{ $loss->roll->receipt->date->format('d/m/Y') }}</dd></div>
                    @endif
                    <div><dt class="text-ink-500">Dicatat oleh</dt><dd>{{ $loss->user?->name ?? '—' }} · {{ $loss->created_at->format('d/m/Y H:i') }}</dd></div>
                    @if ($loss->note)
                        <div class="sm:col-span-2"><dt class="text-ink-500">Catatan</dt><dd>{{ $loss->note }}</dd></div>
                    @endif
                    @if ($loss->isCancelled())
                        <div class="sm:col-span-2"><dt class="text-ink-500">Dibatalkan</dt><dd>{{ $loss->cancelled_at->format('d/m/Y H:i') }} oleh {{ $loss->canceller?->name ?? '—' }}</dd></div>
                    @endif
                </dl>
            </x-ui.card>

            @if ($loss->image_url)
                <x-ui.card title="Foto">
                    <a href="{{ $loss->image_url }}" target="_blank" rel="noopener" data-no-ajax>
                        <img src="{{ $loss->image_url }}" alt="Foto {{ $loss->code }}" class="max-h-96 rounded-xl object-contain ring-1 ring-ink-100">
                    </a>
                </x-ui.card>
            @endif
        </div>

        <div class="space-y-6">
            @if ($loss->isReject())
                <x-ui.card title="Klaim ke Pemasok" :subtitle="$loss->supplier ? 'Pemasok kain: '.$loss->supplier->name : 'Pemasok kain belum tercatat di kain masuk.'">
                    <p class="mb-3"><x-ui.badge :variant="$loss->claimVariant()">{{ $loss->claimLabel() }}</x-ui.badge>
                        @if ($loss->claim_updated_at) <span class="text-[11px] text-ink-500">· {{ $loss->claim_updated_at->format('d/m/Y H:i') }}</span> @endif
                    </p>
                    @if ($loss->claim_note)
                        <p class="mb-3 text-sm text-ink-700">{{ $loss->claim_note }}</p>
                    @endif
                    @can('fabrics.loss')
                        @unless ($loss->isCancelled())
                            <form method="POST" action="{{ route('admin.fabric-losses.claim', $loss) }}" class="space-y-3">
                                @csrf
                                @method('PUT')
                                <x-ui.select name="claim_status">
                                    <option value="">Tidak diklaim</option>
                                    @foreach (FabricLoss::CLAIMS as $value => $label)
                                        <option value="{{ $value }}" @selected($loss->claim_status === $value)>{{ $label }}</option>
                                    @endforeach
                                </x-ui.select>
                                <x-text-input name="claim_note" :value="$loss->claim_note" maxlength="255" placeholder="Catatan klaim, mis. diganti 1 roll di KM-…" />
                                <x-ui.button type="submit" variant="secondary" icon="check" class="w-full">Simpan Status Klaim</x-ui.button>
                            </form>
                            <p class="mt-2 text-[11px] text-ink-500">Kain pengganti dari pemasok dicatat sebagai Kain Masuk biasa.</p>
                        @endunless
                    @endcan
                </x-ui.card>
            @endif
        </div>
    </div>
</x-app-layout>
