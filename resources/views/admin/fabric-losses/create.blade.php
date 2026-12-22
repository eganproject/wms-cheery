<x-app-layout title="Catat Kain Reject / Hilang">
    <x-ui.page-header title="Catat Kain Reject / Hilang"
                      subtitle="Untuk kain di gudang: jumlahnya dikurangi dari sisa roll. Kain reject yang ketahuan saat dipotong dicatat dari halaman cutting-nya."
                      :back="route('admin.fabric-losses.index')" />

    <div class="grid grid-cols-1 gap-6 lg:grid-cols-3">
        <div class="space-y-6 lg:col-span-2">
            <x-ui.card title="1. Scan atau ketik kode roll">
                <form method="GET" action="{{ route('admin.fabric-losses.create') }}" class="flex gap-2">
                    <div class="relative flex-1">
                        <span class="pointer-events-none absolute inset-y-0 left-0 flex w-9 items-center justify-center text-ink-500">
                            <x-icon name="scan" class="h-4 w-4" />
                        </span>
                        <x-text-input name="roll" :value="$code" placeholder="Kode roll, mis. TYB-HTM-007" class="pl-9 font-mono" autofocus autocomplete="off" />
                    </div>
                    <x-ui.button type="submit" variant="secondary" icon="search">Cari</x-ui.button>
                </form>

                @if ($code !== '' && ! $roll)
                    <p class="mt-3 rounded-lg bg-rose-50 px-3 py-2.5 text-sm text-rose-700">Roll <b class="font-mono">{{ $code }}</b> tidak ditemukan.</p>
                @endif

                @if ($roll)
                    <div class="mt-4 flex items-start gap-4 rounded-xl bg-ink-50 p-4">
                        <x-ui.fabric-image :fabric="$roll->fabric" size="md" />
                        <div class="min-w-0 flex-1 text-sm">
                            <p class="font-mono text-base font-semibold text-ink-950">{{ $roll->code }}</p>
                            <p class="text-ink-700">{{ $roll->fabric->sku }} · {{ $roll->fabric->displayName() }}</p>
                            <p class="mt-1 text-ink-600">
                                Sisa <b class="text-ink-950">{{ $roll->fabric->format($roll->quantity) }}</b>
                                dari {{ $roll->fabric->format($roll->initial_quantity) }}
                                @if ($roll->lot) · lot {{ $roll->lot }} @endif
                                @if ($roll->location) · {{ $roll->location }} @endif
                            </p>
                            @if ($roll->receipt)
                                <p class="text-[11px] text-ink-500">Masuk {{ $roll->receipt->code }} · {{ $roll->receipt->date->format('d/m/Y') }}{{ $roll->receipt->supplier ? ' · '.$roll->receipt->supplier->name : '' }}</p>
                            @endif
                        </div>
                    </div>
                    @if ($roll->isEmpty())
                        <p class="mt-3 rounded-lg bg-amber-50 px-3 py-2.5 text-sm text-amber-800">Roll ini sudah habis di gudang. Bila kainnya cacat saat dipotong, catat dari halaman cutting yang memakai roll ini.</p>
                    @endif
                @endif
            </x-ui.card>

            @if ($recent->isNotEmpty())
                <x-ui.card title="Catatan sebelumnya untuk roll ini" padding="p-0">
                    <div class="divide-y divide-ink-100">
                        @foreach ($recent as $item)
                            <a href="{{ route('admin.fabric-losses.show', $item) }}" class="flex items-center justify-between gap-3 px-5 py-3 text-sm hover:bg-ink-50 {{ $item->isCancelled() ? 'opacity-60' : '' }}">
                                <span><span class="font-mono font-semibold">{{ $item->code }}</span> · {{ $item->typeLabel() }} · {{ $item->reasonLabel() }} · {{ $item->stageLabel() }}</span>
                                <span class="tabular-nums {{ $item->isCancelled() ? 'line-through' : 'text-rose-600' }}">{{ $roll->fabric->format($item->quantity) }}</span>
                            </a>
                        @endforeach
                    </div>
                </x-ui.card>
            @endif
        </div>

        <div>
            @if ($roll && ! $roll->isEmpty())
                <x-ui.card title="2. Isi catatan">
                    <form method="POST" action="{{ route('admin.fabric-losses.store') }}" enctype="multipart/form-data" class="space-y-4">
                        @csrf
                        <input type="hidden" name="fabric_roll_id" value="{{ $roll->id }}">
                        <input type="hidden" name="stage" value="{{ \App\Models\FabricLoss::STAGE_WAREHOUSE }}">
                        @include('admin.fabric-losses.partials.fields', [
                            'max' => $roll->quantity,
                            'unit' => $roll->fabric->unitShort(),
                            'supplierName' => $roll->receipt?->supplier?->name,
                        ])
                        <x-input-error :messages="$errors->get('fabric_roll_id')" />
                        <x-ui.button type="submit" icon="check" class="w-full">Simpan Catatan</x-ui.button>
                    </form>
                </x-ui.card>
            @else
                <x-ui.card>
                    <p class="text-sm text-ink-500">Scan kode QR roll yang cacat atau hilang. Untuk roll hilang yang labelnya tidak ada, kodenya bisa dilihat di Saldo Kain atau hasil Opname Kain.</p>
                </x-ui.card>
            @endif
        </div>
    </div>
</x-app-layout>
