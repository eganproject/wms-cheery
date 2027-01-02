{{--
    Cutting & Jahit: kain yang sedang dipotong (Cutting), hasil potong yang
    disimpan di gudang, dan yang sedang dijahit di penjahit (WIP Jahit).
--}}
<x-app-layout title="Cutting & Jahit">
    @include('admin.fabric-cuttings.partials.header')

    <form method="GET" action="{{ route('admin.fabric-cuttings.index') }}" data-auto-submit
          class="mb-5 flex flex-col gap-3 rounded-2xl border border-ink-100 bg-white p-4">
        @if ($view !== 'cutting')
            <input type="hidden" name="lihat" value="{{ $view }}">
        @endif
        @if ($display === 'barang')
            <input type="hidden" name="tampil" value="barang">
        @endif
        <div class="flex flex-col gap-3 lg:flex-row lg:items-center">
        <div class="relative flex-1">
            <span class="pointer-events-none absolute inset-y-0 left-0 flex w-8 items-center justify-center text-ink-500">
                <x-icon name="search" class="h-4 w-4" />
            </span>
            <x-text-input type="search" name="search" :value="request('search')"
                          :placeholder="$view !== 'cutting' ? 'Cari no. batch, no. cutting, atau SKU barang...' : 'Cari no. cutting, barang, atau pemotong...'" class="pl-8" />
        </div>

        @if ($view === 'jahit')
            <x-ui.select name="supplier_id" class="lg:w-56">
                <option value="">Semua penjahit</option>
                @foreach ($tailors as $tailor)
                    <option value="{{ $tailor->id }}" @selected((int) request('supplier_id') === $tailor->id)>{{ $tailor->name }}</option>
                @endforeach
            </x-ui.select>
        @endif

        @if ($display !== 'barang')
        <x-ui.select name="status" class="lg:w-44">
            <option value="terbuka" @selected($status === 'terbuka')>{{ ['cutting' => 'Sedang cutting', 'gudang' => 'Masih di gudang', 'jahit' => 'Masih di penjahit'][$view] }}</option>
            @if ($view !== 'gudang')
                <option value="selesai" @selected($status === 'selesai')>{{ $view === 'jahit' ? 'Selesai / ditutup' : 'Selesai' }}</option>
            @endif
            <option value="semua" @selected($status === 'semua')>Semua</option>
        </x-ui.select>
        @endif

        </div>

        <div class="flex flex-col gap-3 lg:flex-row lg:items-start">
        <div class="flex-1">
            @if ($display !== 'barang')
                <x-ui.date-filter :label="['cutting' => 'Tanggal mulai cutting', 'gudang' => 'Tanggal potong', 'jahit' => 'Tanggal kirim ke penjahit'][$view]" :range="$range" />
            @endif
        </div>

        <x-ui.button type="submit" variant="secondary" icon="filter" class="lg:flex-none">Terapkan</x-ui.button>
        @if ($display === 'barang')
            <x-ui.button :href="route('admin.fabric-cuttings.wip-export', request()->only('supplier_id', 'search'))" variant="secondary" icon="download" class="lg:flex-none" data-no-ajax>Excel</x-ui.button>
        @elseif ($view !== 'cutting')
            @can('fabrics.issue')
                <x-ui.button :href="route('admin.sewing-batches.create')" variant="secondary" icon="plus" class="lg:flex-none">Input Manual</x-ui.button>
            @endcan
        @endif
        </div>
    </form>

    @if ($view === 'jahit')
        @php
            $keep = request()->only('supplier_id', 'search');
        @endphp
        <div class="mb-4 flex flex-wrap items-center justify-between gap-2">
        <div class="inline-flex rounded-lg bg-control p-1">
            <a href="{{ route('admin.fabric-cuttings.index', ['lihat' => 'jahit'] + $keep + request()->only('from', 'to', 'range')) }}"
               class="rounded-md px-3 py-1.5 text-sm font-semibold {{ $display !== 'barang' ? 'bg-white text-ink-950 shadow-sm' : 'text-ink-500' }}">Per Batch</a>
            <a href="{{ route('admin.fabric-cuttings.index', ['lihat' => 'jahit', 'tampil' => 'barang'] + $keep) }}"
               class="rounded-md px-3 py-1.5 text-sm font-semibold {{ $display === 'barang' ? 'bg-white text-ink-950 shadow-sm' : 'text-ink-500' }}">Ringkasan per Barang</a>
        </div>
        @can('fabrics.adjust')
            <x-ui.button :href="route('admin.sewing-batches.sync')" variant="secondary" size="sm" icon="refresh"
                         title="Cocokkan batch dengan Penerimaan Barang yang sudah disetujui">Sinkronkan WIP Jahit</x-ui.button>
        @endcan
        </div>
    @endif

    @if ($display === 'barang')
        @include('admin.fabric-cuttings.partials.wip-summary')
    @else
    @php
        // Surat jalan gabungan: centang beberapa batch dari satu penjahit.
        $combinable = $view === 'jahit' && $batches->isNotEmpty();
        $singleTailor = $combinable && $batches->pluck('supplier_id')->unique()->count() === 1;
    @endphp

    <div @if ($combinable)
             x-data="{
                 picked: [],
                 supplier: null,
                 supplierName: '',
                 sync() {
                     const boxes = [...this.$root.querySelectorAll('input[data-batch]:checked')];
                     this.picked = boxes.map((box) => box.value);
                     this.supplier = boxes[0]?.dataset.supplier ?? null;
                     this.supplierName = boxes[0]?.dataset.supplierName ?? '';
                 },
                 blocked(supplier) { return this.supplier !== null && this.supplier !== supplier; },
                 allPicked() {
                     const boxes = [...this.$root.querySelectorAll('input[data-batch]')];
                     return boxes.length > 0 && boxes.every((box) => box.checked);
                 },
                 toggleAll(on) {
                     this.$root.querySelectorAll('input[data-batch]').forEach((box) => box.checked = on);
                     this.sync();
                 },
                 clear() { this.toggleAll(false); },
             }"
             x-init="$nextTick(() => sync())"
         @endif>

    @if ($combinable)
        {{--
            Bilah aksi di luar kartu daftar: kartu itu ber-overflow-hidden,
            dan di dalamnya `sticky` tidak bekerja.
        --}}
        <form id="combined-note-form" method="GET" action="{{ route('admin.sewing-batches.combined-delivery-note') }}" target="_blank" data-no-ajax
              x-show="picked.length > 0" x-cloak
              class="sticky top-[calc(var(--navbar-height)+3.75rem)] z-20 mb-3 flex flex-col gap-3 rounded-lg border border-blue-300 bg-blue-50 px-4 py-3 shadow-sm lg:flex-row lg:items-center lg:justify-between">
            @if (request()->filled('supplier_id'))
                <input type="hidden" name="supplier_id" value="{{ request()->integer('supplier_id') }}">
            @endif
            <div class="min-w-0">
                <p class="text-sm font-semibold text-blue-900" x-text="`${picked.length} batch dipilih · ${supplierName}`"></p>
                <p class="mt-0.5 text-xs text-blue-800/80">Dicetak jadi satu surat jalan, barang dikelompokkan per batch. Batch dari penjahit lain tidak bisa ikut dipilih.</p>
            </div>
            <div class="flex flex-wrap items-center gap-2">
                <x-ui.button type="button" variant="ghost" x-on:click="clear()">Batal</x-ui.button>
                <x-ui.button type="submit" icon="printer">Cetak Surat Jalan Gabungan</x-ui.button>
            </div>
        </form>

        <p x-show="picked.length === 0" class="mb-3 flex items-center gap-2 text-xs text-ink-500">
            <x-icon name="printer" class="h-3.5 w-3.5 shrink-0" />
            Penjahit mengambil beberapa batch sekaligus? Centang batch-batchnya untuk mencetak satu surat jalan gabungan.
        </p>
    @endif

    <div class="overflow-hidden rounded-2xl border border-ink-100 bg-white">
        @if ($view === 'cutting')
            @if ($cuttings->isEmpty())
                <x-ui.empty-state icon="clipboard" title="Belum ada cutting" date-filtered :range="$range"
                                  description="Cutting dibuat otomatis saat kain di-scan keluar untuk sebuah barang dan pemotong." />
            @else
                <div class="overflow-x-auto">
                    <table class="erp-table">
                        <thead>
                            <tr>
                                <th>No. Cutting</th>
                                <th>Barang</th>
                                <th>Pemotong</th>
                                <th class="text-right">Kain</th>
                                <th class="text-right">Diserahkan</th>
                                <th>Status</th>
                                <th></th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($cuttings as $cutting)
                                @php
                                    $fabrics = $cutting->movements->pluck('fabric_id')->unique()->count();
                                @endphp
                                <tr>
                                    <td>
                                        <a href="{{ route('admin.fabric-cuttings.show', $cutting) }}" class="font-mono text-sm font-semibold text-ink-950 hover:underline">{{ $cutting->code }}</a>
                                        <p class="text-[11px] text-ink-400">{{ $cutting->created_at->format('d/m/Y H:i') }}</p>
                                    </td>
                                    <td class="text-sm">
                                        <div class="flex items-center gap-2">
                                            <x-ui.product-image :product="$cutting->product" size="xs" />
                                            <span class="min-w-0">
                                                <span class="block truncate font-medium text-ink-950">{{ $cutting->productName() }}</span>
                                                <span class="block font-mono text-[11px] text-ink-400">{{ $cutting->product->sku }}{{ $cutting->product_group_id ? ' · semua varian' : '' }}</span>
                                            </span>
                                        </div>
                                    </td>
                                    <td class="text-sm text-ink-700">{{ $cutting->employee?->name ?? '—' }}</td>
                                    <td class="text-right text-sm tabular-nums">
                                        {{ $cutting->movements->where('type', \App\Models\FabricMovement::TYPE_OUT)->pluck('fabric_roll_id')->unique()->count() }} roll
                                        <p class="text-[11px] text-ink-400">{{ $fabrics }} jenis kain</p>
                                    </td>
                                    <td class="text-right text-sm font-semibold tabular-nums">
                                        {{ number_format($cutting->handedQuantity(), 0, ',', '.') }} pcs
                                        <p class="text-[11px] font-normal text-ink-400">{{ $cutting->batches->count() }} batch</p>
                                    </td>
                                    <td>
                                        <x-ui.badge :variant="$cutting->isOpen() ? 'warning' : 'success'">{{ \App\Models\FabricCutting::STATUSES[$cutting->status] ?? $cutting->status }}</x-ui.badge>
                                    </td>
                                    <td class="text-right">
                                        <a href="{{ route('admin.fabric-cuttings.show', $cutting) }}" title="Detail"
                                           class="inline-flex h-9 w-9 items-center justify-center rounded-lg text-ink-400 transition hover:bg-ink-100 hover:text-ink-950">
                                            <x-icon name="eye" class="h-4 w-4" />
                                        </a>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                <x-ui.pagination :paginator="$cuttings" />
            @endif
        @else
            @if ($batches->isEmpty())
                <x-ui.empty-state icon="truck" date-filtered :range="$range" :title="$view === 'gudang' ? 'Tidak ada hasil potong di gudang' : 'Tidak ada batch WIP Jahit'"
                                  description="Batch dibuat dari detail Cutting lewat Catat Hasil Potong, atau lewat Input Manual untuk saldo yang sudah berjalan." />
            @else
                <div class="overflow-x-auto">
                    <table class="erp-table">
                        <thead>
                            <tr>
                                @if ($combinable)
                                    <th class="w-10 pl-5 pr-0">
                                        @if ($singleTailor)
                                            <input type="checkbox" :checked="picked.length > 0 && allPicked()" x-on:change="toggleAll($event.target.checked)"
                                                   title="Pilih semua batch"
                                                   class="h-4 w-4 rounded border-ink-300 text-ink-950 focus:ring-ink-950">
                                            <span class="sr-only">Pilih semua batch</span>
                                        @endif
                                    </th>
                                @endif
                                <th>No. Batch</th>
                                <th>Posisi</th>
                                <th>Barang</th>
                                <th class="text-right">Pcs</th>
                                <th class="text-right">Diterima</th>
                                <th class="text-right">Sisa</th>
                                <th>Status</th>
                                <th></th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($batches as $batch)
                                @php
                                    $handed = (int) $batch->items->sum('quantity');
                                    $got = (int) $batch->received_map->sum();
                                @endphp
                                <tr @if ($combinable) :class="{ 'bg-blue-50/60': picked.includes('{{ $batch->id }}') }" @endif>
                                    @if ($combinable)
                                        <td class="w-10 pl-5 pr-0 align-top">
                                            <input type="checkbox" name="ids[]" value="{{ $batch->id }}" form="combined-note-form"
                                                   data-batch data-supplier="{{ $batch->supplier_id }}" data-supplier-name="{{ $batch->supplier->name }}"
                                                   x-on:change="sync()" :disabled="blocked('{{ $batch->supplier_id }}')"
                                                   :title="blocked('{{ $batch->supplier_id }}') ? 'Beda penjahit: surat jalan gabungan hanya untuk satu penjahit' : 'Pilih untuk surat jalan gabungan'"
                                                   class="mt-0.5 h-4 w-4 rounded border-ink-300 text-ink-950 focus:ring-ink-950 disabled:cursor-not-allowed disabled:opacity-30">
                                            <span class="sr-only">Pilih {{ $batch->code }}</span>
                                        </td>
                                    @endif
                                    <td>
                                        <a href="{{ $batch->cutting ? $batch->url() : (auth()->user()->can('fabrics.issue') ? route('admin.sewing-batches.edit', $batch) : '#') }}" class="font-mono text-sm font-semibold text-ink-950 hover:underline">{{ $batch->code }}</a>
                                        <p class="text-[11px] text-ink-400">{{ $batch->date->format('d/m/Y') }} · {{ $batch->cutting?->code ?? 'input manual' }}</p>
                                    </td>
                                    <td class="text-sm">
                                        @if ($batch->inWarehouse())
                                            <span class="font-medium text-amber-700">Gudang</span>
                                            <p class="text-[11px] text-ink-400">dipotong {{ $batch->date->format('d/m/Y') }}</p>
                                        @else
                                            <span class="font-medium text-ink-950">{{ $batch->supplier->name }}</span>
                                            <p class="text-[11px] text-ink-400">dikirim {{ ($batch->sent_at ?? $batch->date)->format('d/m/Y') }}</p>
                                        @endif
                                    </td>
                                    <td class="text-sm">
                                        <span class="block font-medium text-ink-950">{{ $batch->productName() }}</span>
                                        <span class="block text-[11px] text-ink-500">
                                            {{ $batch->items->map(fn ($item) => $item->product->sku.' '.$item->quantity)->implode(' · ') }}
                                        </span>
                                    </td>
                                    <td class="text-right text-sm tabular-nums">{{ number_format($handed, 0, ',', '.') }}</td>
                                    <td class="text-right text-sm tabular-nums">{{ number_format($got, 0, ',', '.') }}</td>
                                    <td class="text-right text-sm font-semibold tabular-nums">{{ number_format($batch->outstanding_total, 0, ',', '.') }}</td>
                                    <td>
                                        @if ($batch->closed_at)
                                            <x-ui.badge variant="gray" title="{{ $batch->close_reason }}">Ditutup</x-ui.badge>
                                        @elseif ($batch->inWarehouse())
                                            <x-ui.badge variant="warning">Di Gudang</x-ui.badge>
                                        @elseif ($batch->outstanding_total === 0)
                                            <x-ui.badge variant="success">Selesai</x-ui.badge>
                                        @else
                                            <x-ui.badge variant="info">WIP Jahit</x-ui.badge>
                                        @endif
                                    </td>
                                    <td class="text-right">
                                        <div class="inline-flex items-center gap-1">
                                        @unless ($batch->inWarehouse())
                                            <a href="{{ route('admin.sewing-batches.delivery-note', $batch) }}" title="Cetak surat jalan" target="_blank" data-no-ajax
                                               class="inline-flex h-9 w-9 items-center justify-center rounded-lg text-ink-400 transition hover:bg-ink-100 hover:text-ink-950">
                                                <x-icon name="printer" class="h-4 w-4" />
                                            </a>
                                        @endunless
                                        @can('fabrics.issue')
                                            @if (! $batch->closed_at)
                                                <div class="inline-flex items-center gap-1">
                                                @if ($batch->inWarehouse() && $batch->outstanding_total > 0 && $tailors->isNotEmpty())
                                                    @include('admin.fabric-cuttings.partials.send-form', ['batch' => $batch])
                                                @endif
                                                <a href="{{ route('admin.sewing-batches.edit', $batch) }}" title="Ubah"
                                                   class="inline-flex h-9 w-9 items-center justify-center rounded-lg text-ink-400 transition hover:bg-ink-100 hover:text-ink-950">
                                                    <x-icon name="pencil" class="h-4 w-4" />
                                                </a>
                                                </div>
                                            @endif
                                        @endcan
                                        </div>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        @endif
    </div>
    </div>
    @endif
</x-app-layout>
