@php
    use App\Models\FabricLoss;
@endphp

<x-app-layout title="Kain Reject & Hilang">
    <x-ui.page-header title="Kain Reject & Hilang" icon="damaged"
                      subtitle="Kain cacat dan kain hilang, terpisah dari kain keluar untuk produksi. Yang ditemukan di gudang mengurangi sisa roll; yang ditemukan di cutting memisahkan kain reject dari kain terpakai.">
        <x-slot name="actions">
            <x-ui.button :href="route('admin.fabric-losses.export', request()->query())" variant="secondary" icon="excel" data-no-ajax>
                Export Excel
            </x-ui.button>
            @can('fabrics.loss')
                <x-ui.button :href="route('admin.fabric-losses.create')" icon="plus">Catat Reject / Hilang</x-ui.button>
            @endcan
        </x-slot>
    </x-ui.page-header>

    @if ($pendingClaims > 0 && request('claim') !== FabricLoss::CLAIM_SUBMITTED)
        <a href="{{ route('admin.fabric-losses.index', ['claim' => FabricLoss::CLAIM_SUBMITTED]) }}"
           class="mb-4 flex items-center gap-2 rounded-xl bg-amber-50 px-4 py-3 text-sm text-amber-800 ring-1 ring-amber-100 hover:bg-amber-100">
            <x-icon name="warning" class="h-4 w-4" />
            {{ $pendingClaims }} klaim kain reject masih menunggu jawaban pemasok. Lihat semua →
        </a>
    @endif

    <form method="GET" action="{{ route('admin.fabric-losses.index') }}" data-auto-submit
          class="mb-5 flex flex-col gap-3 rounded-2xl border border-ink-100 bg-white p-4">
        <div class="flex flex-col gap-3 lg:flex-row lg:items-center">
            <div class="relative flex-1">
                <span class="pointer-events-none absolute inset-y-0 left-0 flex w-8 items-center justify-center text-ink-500">
                    <x-icon name="search" class="h-4 w-4" />
                </span>
                <x-text-input type="search" name="search" :value="request('search')"
                              placeholder="Cari kode KRH, kode roll, kode cutting, atau catatan..." class="pl-8" />
            </div>

            <x-ui.select name="fabric_id" class="lg:w-56">
                <option value="">Semua kain</option>
                @foreach ($fabrics as $fabric)
                    <option value="{{ $fabric->id }}" @selected((int) request('fabric_id') === $fabric->id)>{{ $fabric->sku }} — {{ $fabric->displayName() }}</option>
                @endforeach
            </x-ui.select>

            <x-ui.select name="supplier_id" class="lg:w-48">
                <option value="">Semua pemasok</option>
                @foreach ($suppliers as $supplier)
                    <option value="{{ $supplier->id }}" @selected((int) request('supplier_id') === $supplier->id)>{{ $supplier->name }}</option>
                @endforeach
            </x-ui.select>
        </div>

        <div class="flex flex-col gap-3 sm:flex-row sm:flex-wrap sm:items-center">
            <x-ui.select name="type" class="sm:w-40">
                <option value="">Semua jenis</option>
                @foreach (FabricLoss::TYPES as $value => $label)
                    <option value="{{ $value }}" @selected(request('type') === $value)>{{ $label }}</option>
                @endforeach
            </x-ui.select>

            <x-ui.select name="reason" class="sm:w-52">
                <option value="">Semua alasan</option>
                @foreach (FabricLoss::REASONS as $type => $reasons)
                    <optgroup label="{{ FabricLoss::TYPES[$type] }}">
                        @foreach ($reasons as $value => $label)
                            @continue($value === 'lainnya' && $type === FabricLoss::TYPE_LOST)
                            <option value="{{ $value }}" @selected(request('reason') === $value)>{{ $label }}</option>
                        @endforeach
                    </optgroup>
                @endforeach
            </x-ui.select>

            <x-ui.select name="stage" class="sm:w-40">
                <option value="">Semua tempat</option>
                @foreach (FabricLoss::STAGES as $value => $label)
                    <option value="{{ $value }}" @selected(request('stage') === $value)>{{ $label }}</option>
                @endforeach
            </x-ui.select>

            <x-ui.select name="claim" class="sm:w-52">
                <option value="">Semua klaim</option>
                <option value="none" @selected(request('claim') === 'none')>Reject belum diklaim</option>
                @foreach (FabricLoss::CLAIMS as $value => $label)
                    <option value="{{ $value }}" @selected(request('claim') === $value)>{{ $label }}</option>
                @endforeach
            </x-ui.select>

            <x-ui.select name="status" class="sm:w-36">
                <option value="">Semua status</option>
                <option value="aktif" @selected(request('status') === 'aktif')>Aktif</option>
                <option value="batal" @selected(request('status') === 'batal')>Dibatalkan</option>
            </x-ui.select>

            <x-ui.date-filter label="Tanggal" />

            <div class="flex items-center gap-2 sm:ml-auto">
                <x-ui.button type="submit" variant="secondary" icon="filter" class="flex-1 sm:flex-none">Terapkan</x-ui.button>
                @if (request()->hasAny(['search', 'fabric_id', 'supplier_id', 'type', 'reason', 'stage', 'claim', 'status', 'from', 'to', 'range']))
                    <x-ui.button :href="route('admin.fabric-losses.index')" variant="ghost" size="icon" title="Reset filter">
                        <x-icon name="refresh" class="h-4 w-4" />
                    </x-ui.button>
                @endif
            </div>
        </div>
    </form>

    @if ($perFabric->isNotEmpty())
        <div class="mb-5 grid grid-cols-2 gap-4 xl:grid-cols-4">
            @foreach ($perFabric->take(8) as $row)
                <x-ui.stat-card :label="$row['fabric']->sku" :value="$row['fabric']->format($row['reject'] + $row['lost'])" icon="damaged"
                                :hint="'Reject '.$row['fabric']->format($row['reject']).' · hilang '.$row['fabric']->format($row['lost'])" />
            @endforeach
        </div>
    @endif

    <div class="overflow-hidden rounded-2xl border border-ink-100 bg-white">
        @if ($losses->isEmpty())
            <x-ui.empty-state date-filtered icon="damaged" title="Belum ada kain reject atau hilang pada tanggal ini"
                              description="Catat kain cacat atau hilang dengan scan kode roll. Kain reject di cutting dicatat dari halaman cutting-nya." />
        @else
            <div class="overflow-x-auto">
                <table class="erp-table">
                    <thead>
                        <tr>
                            <th><x-ui.sort key="date" first="desc">Tanggal</x-ui.sort></th>
                            <th>Kode</th>
                            <th>Jenis</th>
                            <th>Roll / Kain</th>
                            <th class="text-right"><x-ui.sort key="quantity">Jumlah</x-ui.sort></th>
                            <th>Ditemukan</th>
                            <th>Klaim Pemasok</th>
                            <th>Oleh</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($losses as $loss)
                            <tr class="{{ $loss->isCancelled() ? 'opacity-60' : '' }}">
                                <td class="whitespace-nowrap text-sm text-ink-600">{{ $loss->date->format('d/m/Y') }}</td>
                                <td class="whitespace-nowrap">
                                    <a href="{{ route('admin.fabric-losses.show', $loss) }}" class="font-mono text-sm font-semibold text-ink-950 hover:underline">{{ $loss->code }}</a>
                                    @if ($loss->isCancelled())
                                        <span class="block"><x-ui.badge variant="gray">Dibatalkan</x-ui.badge></span>
                                    @endif
                                </td>
                                <td class="text-sm">
                                    <x-ui.badge :variant="$loss->isReject() ? 'warning' : 'danger'">{{ $loss->typeLabel() }}</x-ui.badge>
                                    <p class="mt-0.5 text-[11px] text-ink-500">{{ $loss->reasonLabel() }}</p>
                                </td>
                                <td class="text-sm">
                                    <div class="flex items-center gap-2">
                                        <x-ui.fabric-image :fabric="$loss->fabric" size="xs" />
                                        <div>
                                            <span class="font-mono text-xs font-semibold">{{ $loss->roll->code }}</span>
                                            <p class="max-w-56 truncate text-[11px] text-ink-500">{{ $loss->fabric->displayName() }}</p>
                                        </div>
                                    </div>
                                </td>
                                <td class="text-right text-sm font-semibold tabular-nums {{ $loss->isCancelled() ? 'line-through' : 'text-rose-600' }}">
                                    {{ $loss->fabric->format($loss->quantity) }}
                                </td>
                                <td class="text-sm text-ink-700">
                                    {{ $loss->stageLabel() }}
                                    @if ($loss->cutting)
                                        <a href="{{ route('admin.fabric-cuttings.show', $loss->cutting) }}" class="block font-mono text-[11px] underline underline-offset-2">{{ $loss->cutting->code }}</a>
                                    @endif
                                    @if ($loss->note)
                                        <p class="max-w-56 truncate text-[11px] text-ink-400">{{ $loss->note }}</p>
                                    @endif
                                </td>
                                <td class="text-sm">
                                    @if ($loss->isReject())
                                        <x-ui.badge :variant="$loss->claimVariant()">{{ $loss->claimLabel() }}</x-ui.badge>
                                        @if ($loss->supplier)
                                            <p class="mt-0.5 text-[11px] text-ink-500">{{ $loss->supplier->name }}</p>
                                        @endif
                                    @else
                                        <span class="text-ink-400">—</span>
                                    @endif
                                </td>
                                <td class="text-sm text-ink-500">{{ $loss->user?->name ?? '—' }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>

            <x-ui.pagination :paginator="$losses" />
        @endif
    </div>
</x-app-layout>
