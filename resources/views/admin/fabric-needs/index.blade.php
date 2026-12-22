{{--
    Kebutuhan Kain dari Rencana Produksi: harus diproduksi × pemakaian kain
    per unit, dijumlahkan per jenis kain lalu dibandingkan dengan sisa roll.
--}}
<x-app-layout title="Kebutuhan Kain">
    <x-ui.page-header title="Kebutuhan Kain" icon="restock"
                      subtitle="Dari Rencana Produksi: (harus diproduksi − hasil potong di gudang & penjahit) × pemakaian kain per unit, dikurangi kain yang masih di Cutting, dibandingkan dengan sisa roll kain.">
        <x-slot name="actions">
            <x-ui.button :href="$productionUrl" variant="secondary" icon="calendar-days">Rencana Produksi</x-ui.button>
            <x-ui.button :href="route('admin.fabric-needs.export', request()->query())" variant="secondary" icon="excel" data-no-ajax>
                Export Excel
            </x-ui.button>
        </x-slot>
    </x-ui.page-header>

    {{--
        Saringan dibagi dua: yang menentukan pesanan mana yang dihitung
        (jenis, tahap, batas kirim, toko, kurir, barang) dan yang hanya
        menyaring baris jenis kain di tabel (kain, pemasok, satuan, status).
    --}}
    @php
        $moreKeys = ['store', 'courier', 'barang', 'kategori', 'kain', 'pemasok', 'satuan', 'status', 'urut'];
        $moreActive = collect($moreKeys)->filter(fn ($key) => request()->filled($key))->count();
        $on = fn (string $key) => request()->filled($key) ? 'border-brand-500 bg-brand-50 text-brand-800' : '';
    @endphp
    <form method="GET" action="{{ route('admin.fabric-needs.index') }}" data-fabric-need-filters
          x-data="{ more: @js($moreActive > 0) }"
          class="mb-5 space-y-3 rounded-2xl border border-ink-100 bg-white p-4">
        <div class="grid grid-cols-2 gap-3 sm:flex sm:flex-wrap sm:items-end">
            <x-ui.field label="Jenis pesanan" class="col-span-2 sm:w-44">
                <x-ui.select name="jenis">
                    @foreach ($kinds as $value => $label)
                        <option value="{{ $value }}" @selected($kind === $value)>{{ $label }}</option>
                    @endforeach
                </x-ui.select>
            </x-ui.field>
            <x-ui.field label="Tahap resi" class="col-span-2 sm:w-48" info="Belum QC: barangnya belum dikemas. Sudah QC: sudah dikemas, menunggu serah terima.">
                <x-ui.select name="tahap" :class="$on('tahap')">
                    @foreach ($stages as $value => $label)
                        <option value="{{ $value }}" @selected($stage === $value)>{{ $label }}</option>
                    @endforeach
                </x-ui.select>
            </x-ui.field>
            <x-ui.field label="Batas kirim dari" class="sm:w-40">
                <x-text-input type="date" name="dari" :value="$from->format('Y-m-d')" />
            </x-ui.field>
            <x-ui.field label="sampai" class="sm:w-40">
                <x-text-input type="date" name="sampai" :value="$to->format('Y-m-d')" />
            </x-ui.field>
            <div class="col-span-2 flex flex-wrap items-center gap-2">
                <x-ui.button type="submit" icon="filter">Hitung</x-ui.button>
                <button type="button" class="btn btn-default" x-on:click="more = ! more" :aria-expanded="more">
                    <x-icon name="filter" class="h-4 w-4" />
                    Saringan lainnya
                    @if ($moreActive)
                        <span class="rounded-full bg-brand-500 px-1.5 text-[11px] font-semibold text-white">{{ $moreActive }}</span>
                    @endif
                    <x-icon name="chevron-down" class="h-3.5 w-3.5 transition" x-bind:class="more && 'rotate-180'" />
                </button>
                @if ($activeFilters)
                    <x-ui.button :href="route('admin.fabric-needs.index')" variant="ghost" size="sm" icon="refresh" title="Hapus semua saringan, kembali ke bawaan">
                        Reset
                    </x-ui.button>
                @endif
            </div>
        </div>

        <div x-show="more" x-cloak class="space-y-3 border-t border-ink-100 pt-3">
            <p class="text-[11px] font-medium uppercase tracking-wide text-ink-500">Pesanan yang dihitung</p>
            <div class="grid grid-cols-2 gap-3 sm:flex sm:flex-wrap sm:items-end">
                <x-ui.field label="Toko" class="sm:w-48">
                    <x-ui.select name="store" :class="$on('store')">
                        <option value="">Semua toko</option>
                        @foreach ($stores as $store)
                            <option value="{{ $store }}" @selected(request('store') === $store)>{{ $store }}</option>
                        @endforeach
                    </x-ui.select>
                </x-ui.field>
                <x-ui.field label="Kurir" class="sm:w-44">
                    <x-ui.select name="courier" :class="$on('courier')">
                        <option value="">Semua kurir</option>
                        @foreach ($couriers as $courier)
                            <option value="{{ $courier }}" @selected(request('courier') === $courier)>{{ $courier }}</option>
                        @endforeach
                    </x-ui.select>
                </x-ui.field>
                <x-ui.field label="Cari barang" class="col-span-2 sm:w-56" info="SKU, nama, atau kategori barang jadi. Kebutuhan kain dihitung hanya untuk barang yang cocok.">
                    <x-text-input type="search" name="barang" :value="request('barang')" placeholder="SKU / nama barang" :class="$on('barang')" />
                </x-ui.field>
                @if ($categories->isNotEmpty())
                    <x-ui.field label="Kategori barang" class="sm:w-44">
                        <x-ui.select name="kategori" :class="$on('kategori')">
                            <option value="">Semua kategori</option>
                            @foreach ($categories as $category)
                                <option value="{{ $category }}" @selected(request('kategori') === $category)>{{ $category }}</option>
                            @endforeach
                        </x-ui.select>
                    </x-ui.field>
                @endif
            </div>

            <p class="text-[11px] font-medium uppercase tracking-wide text-ink-500">Jenis kain di tabel</p>
            <div class="grid grid-cols-2 gap-3 sm:flex sm:flex-wrap sm:items-end">
                <x-ui.field label="Cari kain" class="col-span-2 sm:w-56">
                    <x-text-input type="search" name="kain" :value="request('kain')" placeholder="SKU, nama, atau warna kain" :class="$on('kain')" />
                </x-ui.field>
                @if ($suppliers->isNotEmpty())
                    <x-ui.field label="Pemasok kain" class="sm:w-48">
                        <x-ui.select name="pemasok" :class="$on('pemasok')">
                            <option value="">Semua pemasok</option>
                            @foreach ($suppliers as $supplier)
                                <option value="{{ $supplier->id }}" @selected((string) request('pemasok') === (string) $supplier->id)>{{ $supplier->name }}</option>
                            @endforeach
                        </x-ui.select>
                    </x-ui.field>
                @endif
                @if ($units->count() > 1)
                    <x-ui.field label="Satuan" class="sm:w-32">
                        <x-ui.select name="satuan" :class="$on('satuan')">
                            <option value="">Semua</option>
                            @foreach ($units as $unit)
                                <option value="{{ $unit }}" @selected(request('satuan') === $unit)>{{ $unit }}</option>
                            @endforeach
                        </x-ui.select>
                    </x-ui.field>
                @endif
                <x-ui.field label="Status" class="sm:w-56" info="Kurang: stok tidak cukup. Cukup, sisa di bawah minimum: cukup untuk pesanan ini, tetapi sisanya di bawah stok minimum kain.">
                    <x-ui.select name="status" :class="$on('status')">
                        <option value="">Semua status</option>
                        @foreach (\App\Http\Controllers\Admin\FabricNeedController::STATUSES as $value => $label)
                            <option value="{{ $value }}" @selected(request('status') === $value)>{{ $label }}</option>
                        @endforeach
                    </x-ui.select>
                </x-ui.field>
                <x-ui.field label="Urutkan" class="sm:w-52">
                    <x-ui.select name="urut">
                        @foreach (\App\Http\Controllers\Admin\FabricNeedController::SORTS as $value => $label)
                            <option value="{{ $value }}" @selected((string) request('urut') === $value)>{{ $label }}</option>
                        @endforeach
                    </x-ui.select>
                </x-ui.field>
            </div>
        </div>
    </form>

    <p class="mb-4 text-xs text-ink-500">{{ $description }} · {{ number_format($plan->totals['orders'], 0, ',', '.') }} resi</p>

    <div class="grid grid-cols-2 gap-4 xl:grid-cols-4">
        <x-ui.stat-card label="Harus Diproduksi" :value="number_format($needs->totals['units'], 0, ',', '.').' unit'" icon="box"
                        :hint="$needs->totals['products'].' barang kurang stok · '.number_format($needs->totals['wip_units'], 0, ',', '.').' unit sudah dipotong (gudang & penjahit)'" :href="$productionUrl" />
        <x-ui.stat-card label="Jenis Kain Dibutuhkan" :value="number_format($needs->totals['fabrics'], 0, ',', '.')" icon="layers" hint="Dari pemakaian kain per barang" />
        <x-ui.stat-card label="Kain Kurang" :value="number_format($needs->totals['short_fabrics'], 0, ',', '.')" icon="warning" accent
                        hint="Jenis kain yang stoknya tidak cukup" />
        <x-ui.stat-card label="Belum Ada Pemakaian" :value="number_format($needs->totals['missing'], 0, ',', '.')" icon="info"
                        :hint="$needs->totals['missing_units'].' unit tidak terhitung kainnya'" />
    </div>

    <div class="mt-5 overflow-hidden rounded-2xl border border-ink-100 bg-white">
        @if ($needs->rows->isEmpty())
            <x-ui.empty-state icon="layers" title="Tidak ada kebutuhan kain"
                              :description="$activeFilters && $needs->totals['products'] > 0
                                ? 'Tidak ada jenis kain yang cocok dengan saringan. Coba longgarkan saringannya.'
                                : ($needs->totals['products'] > 0
                                    ? 'Ada barang yang harus diproduksi, tetapi belum ada yang diatur pemakaian kainnya. Atur di halaman detail tiap jenis kain.'
                                    : 'Tidak ada barang yang harus diproduksi pada rentang batas kirim ini.')">
                @if ($activeFilters)
                    <x-slot name="action">
                        <x-ui.button :href="route('admin.fabric-needs.index')" variant="secondary" size="sm" icon="refresh">Reset saringan</x-ui.button>
                    </x-slot>
                @endif
            </x-ui.empty-state>
        @else
            <div class="overflow-x-auto">
                <table class="erp-table">
                    <thead>
                        <tr>
                            <th>Kain</th>
                            <th class="text-right">Sisa Diproduksi</th>
                            <th class="text-right">Kebutuhan</th>
                            <th class="text-right">Masih di Cutting</th>
                            <th class="text-right">Stok Kain</th>
                            <th class="text-right">Kurang</th>
                            <th class="text-right">Sisa Setelahnya</th>
                        </tr>
                    </thead>
                    @foreach ($needs->rows as $row)
                        @php($fabric = $row['fabric'])
                        <tbody x-data="{ open: false }" class="border-b border-ink-100">
                            <tr class="cursor-pointer" x-on:click="open = ! open">
                                <td>
                                    <div class="flex items-center gap-2">
                                        <x-icon name="chevron-right" class="h-4 w-4 shrink-0 text-ink-400 transition" x-bind:class="open && 'rotate-90'" />
                                        <x-ui.fabric-image :fabric="$fabric" size="sm" x-on:click.stop />
                                        <div class="min-w-0">
                                            <a href="{{ route('admin.fabrics.show', $fabric) }}" x-on:click.stop class="font-mono text-xs font-semibold text-ink-800 hover:underline">{{ $fabric->sku }}</a>
                                            <p class="truncate text-sm font-medium text-ink-950">{{ $fabric->displayName() }}</p>
                                        </div>
                                    </div>
                                </td>
                                <td class="text-right text-sm tabular-nums">{{ number_format($row['units'], 0, ',', '.') }}
                                    @if ($row['wip'] > 0)
                                        <p class="text-[11px] text-ink-400">{{ number_format($row['wip'], 0, ',', '.') }} sudah dipotong</p>
                                    @endif
                                </td>
                                <td class="text-right text-sm font-semibold tabular-nums">{{ $fabric->format($row['need']) }}</td>
                                <td class="text-right text-sm tabular-nums text-ink-500">{{ $row['in_cutting'] > 0 ? $fabric->format($row['in_cutting']) : '—' }}</td>
                                <td class="text-right text-sm tabular-nums">{{ $fabric->format($row['stock']) }}
                                    <p class="text-[11px] text-ink-400">{{ $row['open_rolls'] }} roll</p></td>
                                <td class="text-right">
                                    @if ($row['short'] > 0)
                                        <span class="text-sm font-semibold tabular-nums text-rose-600">{{ $fabric->format($row['short']) }}</span>
                                    @else
                                        <x-ui.badge variant="success">Cukup</x-ui.badge>
                                    @endif
                                </td>
                                <td class="text-right text-sm tabular-nums {{ $row['after'] < 0 ? 'text-rose-600' : 'text-ink-600' }}">{{ $fabric->format($row['after']) }}</td>
                            </tr>
                            {{-- Rincian baru dibentuk saat dibuka: ratusan jenis kain tetap ringan di peramban. --}}
                            <template x-if="open">
                            <tr class="bg-ink-50/60">
                                <td colspan="7" class="!py-0">
                                    <table class="w-full text-sm">
                                        <thead>
                                            <tr class="text-[11px] uppercase tracking-wide text-ink-400">
                                                <th class="py-2 pl-6 text-left font-medium">Barang</th>
                                                <th class="py-2 text-right font-medium">Harus diproduksi</th>
                                                <th class="py-2 text-right font-medium">Sudah dipotong</th>
                                                <th class="py-2 text-right font-medium">Sisa</th>
                                                <th class="py-2 text-right font-medium">Pemakaian / unit</th>
                                                <th class="py-2 pr-2 text-right font-medium">Kebutuhan</th>
                                            </tr>
                                        </thead>
                                        <tbody>
                                            @foreach ($row['products'] as $product)
                                                <tr class="border-t border-ink-100">
                                                    <td class="py-2 pl-6"><span class="font-mono text-xs">{{ $product['sku'] }}</span> <span class="text-ink-600">{{ $product['name'] }}</span></td>
                                                    <td class="py-2 text-right tabular-nums">{{ number_format($product['short'], 0, ',', '.') }}</td>
                                                    <td class="py-2 text-right tabular-nums text-ink-500">{{ $product['wip'] ? number_format($product['wip'], 0, ',', '.') : '—' }}</td>
                                                    <td class="py-2 text-right tabular-nums">{{ number_format($product['net'], 0, ',', '.') }}</td>
                                                    <td class="py-2 text-right tabular-nums text-ink-500">{{ $fabric->format($product['usage']) }}</td>
                                                    <td class="py-2 pr-2 text-right font-semibold tabular-nums">{{ $fabric->format($product['need']) }}</td>
                                                </tr>
                                            @endforeach
                                        </tbody>
                                    </table>
                                </td>
                            </tr>
                            </template>
                        </tbody>
                    @endforeach
                </table>
            </div>
        @endif
    </div>

    @if ($needs->missing->isNotEmpty())
        <x-ui.card class="mt-6" title="Barang Belum Ada Pemakaian Kain" padding="p-0"
                   subtitle="Barang ini harus diproduksi tetapi kainnya belum diatur, jadi tidak ikut terhitung. Buka jenis kainnya lalu tambahkan barang ini di Pemakaian Kain per Barang.">
            <div class="overflow-x-auto">
                <table class="erp-table">
                    <thead><tr><th>Barang</th><th class="text-right">Harus Diproduksi</th></tr></thead>
                    <tbody>
                        @foreach ($needs->missing->take(100) as $product)
                            <tr>
                                <td><span class="font-mono text-xs font-semibold">{{ $product['sku'] }}</span> <span class="text-sm text-ink-700">{{ $product['name'] }}</span></td>
                                <td class="text-right text-sm tabular-nums">{{ number_format($product['short'], 0, ',', '.') }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            @if ($needs->missing->count() > 100)
                <p class="px-5 py-3 text-xs text-ink-400">Dan {{ $needs->missing->count() - 100 }} barang lainnya (lihat Export Excel).</p>
            @endif
        </x-ui.card>
    @endif
</x-app-layout>
