{{--
    Pesanan marketplace, bergaya halaman Pesanan wmsxshopee.

    Tab status hanya tahapan proses internal gudang — dihitung dari dokumen
    gudangnya, bukan dari status marketplace. Status dari berkas import tetap
    ditampilkan per pesanan sebagai keterangan, tapi tidak dijadikan tab.
--}}
@php
    use App\Http\Controllers\Admin\OrderController;
    use App\Models\ShipmentOrder;

    $keep = fn (array $except, array $set = []) => array_filter(
        array_merge(request()->except([...$except, 'page']), $set),
        fn ($value) => filled($value),
    );

    $pill = 'inline-flex max-w-56 items-center gap-1.5 rounded-md border px-2.5 py-1 text-xs whitespace-nowrap transition';
    $pillOn = 'border-brand-500 bg-brand-50 font-medium text-brand-800';
    $pillOff = 'border-ink-200 bg-white text-ink-600 hover:border-ink-300 hover:text-ink-950';
    $chip = 'inline-flex items-center gap-1 rounded-full border px-2.5 py-1 text-xs whitespace-nowrap transition';

    $twinsOf = fn ($order) => collect($twins[(string) $order->order_number] ?? [])
        ->reject(fn (string $resi) => $resi === $order->tracking_number)
        ->values();
    $hints = OrderController::stageHints();
@endphp

<x-app-layout title="Pesanan">
    <x-ui.page-header title="Pesanan"
                      subtitle="Semua resi hasil import dan posisinya di gudang: belum QC, sudah QC (menunggu serah terima), dikirim, atau dibatalkan.">
        <x-slot name="actions">
            {{-- Ikut tab, saringan, dan urutan yang aktif. data-no-ajax: unduhan berkas tidak boleh lewat navigasi AJAX. --}}
            <x-ui.button :href="route('admin.orders.export', request()->query())"
                         variant="secondary" icon="document" data-no-ajax
                         title="Unduh pesanan dan isi barangnya sesuai tab dan saringan yang aktif">
                Export Excel
            </x-ui.button>
            <x-ui.button :href="route('admin.orders.priority')" variant="secondary" icon="clock"
                         title="Unggah pesanan yang di TikTok harus dikirim hari ini">Harus Dikirim TikTok</x-ui.button>
            @can('imports.create')
                <x-ui.button :href="route('admin.imports.create')" variant="secondary" icon="import">Import Resi</x-ui.button>
            @endcan
            @can('outbounds.scan')
                <x-ui.button :href="route('admin.outbounds.marketplace')" icon="packing">QC Kemas</x-ui.button>
            @endcan
        </x-slot>
    </x-ui.page-header>

    {{-- Tab status: hanya proses internal gudang. --}}
    <div class="scrollbar-none mb-4 flex gap-1 overflow-x-auto border-b border-ink-200 text-sm" data-order-tabs>
        <a href="{{ route('admin.orders.index', $keep(['stage', 'status'])) }}" data-hint-title="Semua pesanan" data-hint="Seluruh pesanan sesuai filter yang sedang dipakai, dari Belum QC sampai Dibatalkan."
           @class(['-mb-px whitespace-nowrap border-b-2 px-3 py-2', 'border-brand-500 font-medium text-ink-950' => $stage === '', 'border-transparent text-ink-500 hover:text-ink-700' => $stage !== ''])>
            Semua <span class="ml-1 text-xs text-ink-400">{{ number_format($allCount, 0, ',', '.') }}</span>
        </a>
        @foreach (OrderController::STAGE_LABELS as $value => $label)
            <a href="{{ route('admin.orders.index', $keep(['stage', 'status'], ['stage' => $value])) }}" data-hint-title="{{ $label }}" data-hint="{{ $hints[$value] ?? '' }}" @if ($next = OrderController::stageNext()[$value] ?? null) data-hint-next="{{ $next }}" @endif
               @class(['-mb-px whitespace-nowrap border-b-2 px-3 py-2', 'border-brand-500 font-medium text-ink-950' => $stage === $value, 'border-transparent text-ink-500 hover:text-ink-700' => $stage !== $value])>
                {{ $label }} <span class="ml-1 text-xs text-ink-400">{{ number_format($counts[$value] ?? 0, 0, ',', '.') }}</span>
            </a>
        @endforeach
    </div>

    {{-- Penanda yang perlu dicek orang, bisa dipakai bersama tab mana pun. --}}
    <div class="mb-4 flex flex-wrap items-center gap-1.5">
        <span class="mr-1 inline-flex items-center gap-1 text-[11px] font-medium uppercase tracking-wide text-ink-500">Perlu dicek <x-ui.hint text="Penanda pesanan yang perlu diperiksa orang. Bisa dipakai bersama tab status mana pun; klik lagi untuk melepas." /></span>
        @php $onlyDuplicates = request()->boolean('duplicate'); @endphp
        <a href="{{ route('admin.orders.index', $keep(['duplicate'], ['duplicate' => $onlyDuplicates ? null : 1])) }}"
           data-hint-title="Resi Duplikat" data-hint="Satu nomor pesanan punya lebih dari satu resi, biasanya karena resi dicetak ulang. Resi lama masih menunggu dipacking, jadi pesanannya berisiko dikirim dua kali." data-hint-next="Klik untuk menampilkan daftarnya, lalu tandai batal resi yang lama dari baris pesanannya."
           @class([$chip, 'font-medium',
               'border-rose-600 bg-rose-600 text-white' => $onlyDuplicates,
               'border-rose-200 bg-rose-50 text-rose-700 hover:border-rose-300' => ! $onlyDuplicates && $duplicates,
               'border-ink-200 bg-white text-ink-400' => ! $onlyDuplicates && ! $duplicates])>
            <x-icon name="warning" class="h-3.5 w-3.5" /> Resi Duplikat
            @if ($onlyDuplicates)
                <x-icon name="close" class="h-3.5 w-3.5" />
            @else
                <span class="opacity-70">{{ $duplicates }}</span>
            @endif
        </a>
        @php $onlyUnmatched = request()->boolean('unmatched'); @endphp
        <a href="{{ route('admin.orders.index', $keep(['unmatched'], ['unmatched' => $onlyUnmatched ? null : 1])) }}"
           data-hint-title="SKU tidak dikenal" data-hint="Pesanan yang resinya memuat SKU yang tidak ada di master barang, baik sebagai barang satuan maupun paket bundling. Barangnya tidak bisa ditarik otomatis saat scan." data-hint-next="Daftarkan SKU-nya di menu Barang; resinya langsung tertaut. Cocokkan Ulang hanya perlu untuk data lama."
           @class([$chip, 'font-medium',
               'border-amber-600 bg-amber-600 text-white' => $onlyUnmatched,
               'border-amber-200 bg-amber-50 text-amber-700 hover:border-amber-300' => ! $onlyUnmatched && $unmatched,
               'border-ink-200 bg-white text-ink-400' => ! $onlyUnmatched && ! $unmatched])>
            <x-icon name="box" class="h-3.5 w-3.5" /> SKU tidak dikenal
            @if ($onlyUnmatched)
                <x-icon name="close" class="h-3.5 w-3.5" />
            @else
                <span class="opacity-70">{{ $unmatched }}</span>
            @endif
        </a>
    </div>

    {{--
        Kesiapan stok dan batas kirim. Tanpa tanggal yang dipilih sendiri,
        penanda ini mencari di seluruh resi yang belum dikirim, bukan hanya
        yang diunggah hari ini.
    --}}
    @php
        $planHints = [
            'ready.siap' => ['Siap dikemas', 'Resi Belum QC yang seluruh barangnya kebagian stok. Stok dibagi ke resi yang paling mendesak lebih dulu (prioritas, batas kirim, lalu waktu bayar).', 'Ambil labelnya dari rak dan kerjakan di QC Kemas.'],
            'ready.menunggu' => ['Menunggu stok', 'Resi Belum QC yang barangnya belum cukup. Keterangan di baris pesanan menyebut SKU yang kurang.', null],
            'deadline.overdue' => ['Lewat batas', 'Belum dikirim padahal batas kirimnya sudah lewat.', null],
            'deadline.today' => ['Sampai hari ini', 'Batas kirim hari ini atau sudah lewat.', null],
            'deadline.tomorrow' => ['Sampai besok', 'Batas kirim paling lambat besok.', null],
            'deadline.priority' => ['Prioritas', 'Pengiriman Instan / besok sampai, atau dikunci menurut TikTok.', null],
            'deadline.missing' => ['Belum ada batas kirim', 'Pesanan PO yang barangnya belum punya lama PO pada waktu bayarnya.', 'Isi lama PO di menu Lama PO.'],
            'deadline.mismatch' => ['Beda dengan TikTok', 'TikTok meminta dikirim hari ini, tetapi hitungan lama PO di sistem lebih lambat.', 'Betulkan lama PO barangnya di menu Lama PO.'],
        ];
        $planTone = ['ready.siap' => 'emerald', 'ready.menunggu' => 'amber', 'deadline.overdue' => 'rose', 'deadline.today' => 'rose', 'deadline.tomorrow' => 'amber', 'deadline.priority' => 'violet', 'deadline.missing' => 'amber', 'deadline.mismatch' => 'rose'];
    @endphp
    <div class="mb-4 flex flex-wrap items-center gap-1.5" data-plan-chips>
        <span class="mr-1 inline-flex items-center gap-1 text-[11px] font-medium uppercase tracking-wide text-ink-500">Pengiriman <x-ui.hint text="Kesiapan stok dan batas kirim resi yang belum dikirim. Tanpa tanggal unggah yang dipilih sendiri, dihitung atas seluruh resi." /></span>
        @foreach ($planHints as $key => [$label, $hint, $next])
            @php
                [$param, $value] = explode('.', $key);
                $active = request($param) === $value;
                $count = $planCounts[$key] ?? 0;
                $tone = $planTone[$key];
            @endphp
            <a href="{{ route('admin.orders.index', $keep([$param], [$param => $active ? null : $value, 'sort' => $active ? request('sort') : (request('sort') ?: 'deadline')])) }}"
               data-hint-title="{{ $label }}" data-hint="{{ $hint }}" @if ($next) data-hint-next="{{ $next }}" @endif
               @class([$chip, 'font-medium',
                   'border-emerald-600 bg-emerald-600 text-white' => $active && $tone === 'emerald',
                   'border-amber-600 bg-amber-600 text-white' => $active && $tone === 'amber',
                   'border-rose-600 bg-rose-600 text-white' => $active && $tone === 'rose',
                   'border-violet-600 bg-violet-600 text-white' => $active && $tone === 'violet',
                   'border-emerald-200 bg-emerald-50 text-emerald-700 hover:border-emerald-300' => ! $active && $count && $tone === 'emerald',
                   'border-amber-200 bg-amber-50 text-amber-700 hover:border-amber-300' => ! $active && $count && $tone === 'amber',
                   'border-rose-200 bg-rose-50 text-rose-700 hover:border-rose-300' => ! $active && $count && $tone === 'rose',
                   'border-violet-200 bg-violet-50 text-violet-700 hover:border-violet-300' => ! $active && $count && $tone === 'violet',
                   'border-ink-200 bg-white text-ink-400' => ! $active && ! $count])
               data-plan="{{ $key }}">
                {{ $label }}
                @if ($active)
                    <x-icon name="close" class="h-3.5 w-3.5" />
                @else
                    <span class="opacity-70">{{ number_format($count, 0, ',', '.') }}</span>
                @endif
            </a>
        @endforeach
    </div>

    {{--
        Peringatan SKU tidak dikenal: SKU di resi yang tidak ada di master
        barang (bukan barang satuan, bukan paket bundling). Paketnya tidak bisa
        di-QC sampai SKU-nya didaftarkan dan dicocokkan ulang.
    --}}
    @if ($unknownSkus->isNotEmpty())
        <div class="mb-4 rounded-xl border border-amber-200 bg-amber-50 p-4" data-unknown-skus x-data="{ allSkus: false }">
            <div class="flex flex-col gap-3 sm:flex-row sm:items-start">
                <x-icon name="warning" class="mt-0.5 h-5 w-5 shrink-0 text-amber-600" />
                <div class="min-w-0 flex-1">
                    <p class="text-sm font-semibold text-amber-900">
                        {{ $unknownSkus->count() }} SKU di resi tidak dikenal sistem · {{ number_format($unmatched, 0, ',', '.') }} pesanan terdampak
                    </p>
                    <p class="mt-0.5 text-xs text-amber-800">
                        SKU ini tidak ada di master barang, baik sebagai barang satuan maupun paket bundling. Pesanannya tidak bisa
                        di-QC sampai SKU-nya didaftarkan (atau diperbaiki agar sama persis), lalu dicocokkan ulang.
                    </p>
                    <div class="mt-3 flex flex-wrap gap-1.5">
                        @foreach ($unknownSkus->take(12) as $unknown)
                            <span class="inline-flex max-w-full items-center gap-1 rounded-lg border border-amber-200 bg-white py-0.5 pl-2 pr-0.5 text-xs">
                                <a href="{{ route('admin.orders.index', $keep(['search', 'search_by', 'unmatched'], ['search' => $unknown->sku, 'search_by' => 'sku'])) }}"
                                   class="min-w-0 truncate font-mono font-medium text-amber-900 hover:underline"
                                   title="{{ $unknown->product_name ? $unknown->product_name.' · ' : '' }}Tampilkan pesanan dengan SKU ini">{{ $unknown->sku }}</a>
                                <span class="shrink-0 text-amber-700" title="{{ $unknown->orders }} pesanan, {{ $unknown->units }} unit">{{ $unknown->orders }} psn</span>
                                @can('products.create')
                                    <a href="{{ route('admin.products.create', ['sku' => $unknown->sku, 'name' => $unknown->product_name]) }}"
                                       class="inline-flex h-6 w-6 shrink-0 items-center justify-center rounded-md text-amber-700 hover:bg-amber-100"
                                       title="Daftarkan {{ $unknown->sku }} di master barang">
                                        <x-icon name="plus" class="h-3.5 w-3.5" />
                                    </a>
                                @endcan
                            </span>
                        @endforeach
                        @if ($unknownSkus->count() > 12)
                            <span class="self-center text-xs text-amber-800">dan {{ $unknownSkus->count() - 12 }} SKU lainnya</span>
                        @endif
                        <button type="button" @click="allSkus = true"
                                class="inline-flex items-center gap-1 rounded-lg border border-amber-300 bg-amber-100 px-2 py-0.5 text-xs font-medium text-amber-900 hover:bg-amber-200">
                            <x-icon name="list" class="h-3.5 w-3.5" /> Lihat semua SKU ({{ $unknownSkus->count() }})
                        </button>
                    </div>
                </div>
                <div class="flex shrink-0 flex-wrap items-center gap-2">
                    @unless (request()->boolean('unmatched'))
                        <x-ui.button :href="route('admin.orders.index', $keep(['unmatched'], ['unmatched' => 1]))" variant="secondary" size="sm">Tampilkan pesanannya</x-ui.button>
                    @endunless
                    @can('imports.create')
                        <form method="POST" action="{{ route('admin.imports.rematch') }}"
                              data-hint="Setelah SKU didaftarkan di master barang, tekan ini agar resi yang sudah diimport ikut tersambung ke barangnya.">
                            @csrf
                            <input type="hidden" name="return" value="orders">
                            @foreach (OrderController::FILTER_KEYS as $filter)
                                @if (request()->filled($filter))
                                    <input type="hidden" name="{{ $filter }}" value="{{ request($filter) }}">
                                @endif
                            @endforeach
                            <x-ui.button type="submit" size="sm" icon="refresh">Cocokkan Ulang</x-ui.button>
                        </form>
                    @endcan
                </div>
            </div>

            @include('admin.orders.partials.unknown-skus-modal')
        </div>
    @endif

    <div class="frappe-card">
        {{-- Filter sekali klik: marketplace, toko, dan kurir. --}}
        <div class="space-y-2 border-b border-ink-100 px-4 pb-3 pt-4 text-sm">
            @if ($marketplaces->isNotEmpty())
                <div class="flex flex-col gap-1.5 sm:flex-row sm:items-start">
                    <span class="w-20 shrink-0 pt-1 text-xs text-ink-500">Marketplace</span>
                    <div class="flex flex-wrap gap-1.5">
                        <a href="{{ route('admin.orders.index', $keep(['marketplace'])) }}"
                           @class([$pill, $pillOn => ! request()->filled('marketplace'), $pillOff => request()->filled('marketplace')])>Semua</a>
                        @foreach ($marketplaces as $marketplace)
                            <a href="{{ route('admin.orders.index', $keep(['marketplace'], ['marketplace' => $marketplace])) }}"
                               @class([$pill, $pillOn => request('marketplace') === $marketplace, $pillOff => request('marketplace') !== $marketplace])>
                                <x-ui.marketplace-mark :marketplace="$marketplace" />
                                <span class="truncate">{{ $marketplace }}</span>
                            </a>
                        @endforeach
                    </div>
                </div>
            @endif

            @if ($stores->isNotEmpty())
                @php $storeLimit = 12; @endphp
                <div class="flex flex-col gap-1.5 sm:flex-row sm:items-start" x-data="{ more: false }">
                    <span class="w-20 shrink-0 pt-1 text-xs text-ink-500">Toko <x-ui.hint text="Nama toko dari data import. Pilih satu untuk menyaring pesanannya." /></span>
                    <div class="flex flex-wrap gap-1.5">
                        <a href="{{ route('admin.orders.index', $keep(['store'])) }}"
                           @class([$pill, $pillOn => ! request()->filled('store'), $pillOff => request()->filled('store')])>Semua</a>
                        @foreach ($stores as $store)
                            <a href="{{ route('admin.orders.index', $keep(['store'], ['store' => $store])) }}" title="{{ $store }}"
                               @if ($loop->index >= $storeLimit && request('store') !== $store) x-show="more" x-cloak @endif
                               @class([$pill, $pillOn => request('store') === $store, $pillOff => request('store') !== $store])>
                                <x-icon name="store" class="h-3.5 w-3.5" />
                                <span class="truncate">{{ $store }}</span>
                            </a>
                        @endforeach
                        @if ($stores->count() > $storeLimit)
                            <button type="button" class="px-1.5 py-1 text-xs font-medium text-brand-700 hover:underline" @click="more = ! more"
                                    x-text="more ? 'Lebih sedikit' : 'Lainnya ({{ $stores->count() - $storeLimit }})'"></button>
                        @endif
                    </div>
                </div>
            @endif

            @if ($couriers->isNotEmpty())
                <div class="flex flex-col gap-1.5 sm:flex-row sm:items-start">
                    <span class="w-20 shrink-0 pt-1 text-xs text-ink-500">Kurir</span>
                    <div class="flex flex-wrap gap-1.5">
                        <a href="{{ route('admin.orders.index', $keep(['courier'])) }}"
                           @class([$pill, $pillOn => ! request()->filled('courier'), $pillOff => request()->filled('courier')])>Semua</a>
                        @foreach ($couriers as $courier)
                            <a href="{{ route('admin.orders.index', $keep(['courier'], ['courier' => $courier])) }}" title="{{ $courier }}"
                               @class([$pill, $pillOn => request('courier') === $courier, $pillOff => request('courier') !== $courier])>
                                <x-icon name="truck" class="h-3.5 w-3.5" />
                                <span class="truncate">{{ $courier }}</span>
                            </a>
                        @endforeach
                    </div>
                </div>
            @endif
        </div>

        {{-- Pencarian: satu kata kunci, atau tempel banyak nomor sekaligus (satu per baris). --}}
        <form method="GET" action="{{ route('admin.orders.index') }}" class="space-y-3 border-b border-ink-100 p-4"
              x-data="{ multi: @js($searchTerms > 1) }">
            @foreach (['stage', 'marketplace', 'store', 'courier', 'duplicate', 'unmatched', 'ready', 'deadline', 'per_page'] as $field)
                @if (request()->filled($field))
                    <input type="hidden" name="{{ $field }}" value="{{ request($field) }}">
                @endif
            @endforeach

            <div class="flex flex-col gap-3 lg:flex-row lg:items-start">
                <div class="flex flex-1 items-start">
                    <select name="search_by" class="form-control w-36 shrink-0 rounded-r-none" aria-label="Cari berdasarkan">
                        @foreach (OrderController::SEARCH_FIELDS as $value => $label)
                            <option value="{{ $value }}" @selected((string) request('search_by') === $value)>{{ $label }}</option>
                        @endforeach
                    </select>
                    <div class="relative -ml-px flex-1">
                        <span x-show="! multi" class="pointer-events-none absolute left-0 top-0 flex h-8 w-8 items-center justify-center text-ink-400">
                            <x-icon name="search" class="h-4 w-4" />
                        </span>
                        <input type="search" name="search" value="{{ $searchTerms > 1 ? '' : request('search') }}" x-ref="single" x-show="! multi" :disabled="multi"
                               placeholder="Cari no. resi, no. pesanan, pembeli, toko, atau SKU..." class="form-control rounded-l-none pl-8 pr-9"
                               @paste="const text = $event.clipboardData.getData('text'); if (/[\r\n]/.test(text.trim())) { $event.preventDefault(); multi = true; $nextTick(() => { $refs.multi.value = text.trim(); $refs.multi.focus() }) }">
                        <textarea name="search" rows="4" x-ref="multi" x-show="multi" x-cloak :disabled="! multi"
                                  placeholder="Tempel banyak nomor resi / pesanan / SKU, satu per baris. Ctrl+Enter untuk cari."
                                  class="form-control rounded-l-none pr-9 font-mono text-xs"
                                  @keydown.ctrl.enter.prevent="$el.form.requestSubmit()">{{ $searchTerms > 1 ? request('search') : '' }}</textarea>
                        <button type="button" class="absolute right-1.5 top-1 rounded p-1 text-ink-400 hover:bg-ink-100 hover:text-ink-700"
                                :title="multi ? 'Kembali ke cari satu' : 'Cari banyak sekaligus (satu per baris)'"
                                @click="if (multi) { $refs.single.value = $refs.multi.value.split(/[\r\n]+/).filter(Boolean).join(', ') } else { $refs.multi.value = $refs.single.value.split(/\s*[,;]\s*/).filter(Boolean).join('\n') } multi = ! multi; $nextTick(() => (multi ? $refs.multi : $refs.single).focus())">
                            <x-icon name="list" class="h-4 w-4" />
                        </button>
                    </div>
                </div>
            </div>

            <div class="flex flex-col gap-3 lg:flex-row lg:items-end">
                <div class="flex min-w-0 flex-col gap-1.5 sm:flex-row sm:items-start">
                    <select name="date_by" class="form-control sm:w-48" aria-label="Jenis tanggal" onchange="this.form.requestSubmit()"
                            title="Tanggal yang disaring. Otomatis: Belum QC dan Sudah QC memakai tanggal unggah, Dikirim tanggal serah terima, Dibatalkan tanggal batal; tab Semua gabungan keempatnya.">
                        @foreach (OrderController::DATE_FIELDS as $value => $label)
                            <option value="{{ $value }}" @selected((string) request('date_by') === $value)>{{ $value === '' ? 'Otomatis: '.mb_strtolower(OrderController::dateFieldLabel(OrderController::dateField(new \Illuminate\Http\Request, $stage))) : $label }}</option>
                        @endforeach
                    </select>
                    <x-ui.date-filter :label="OrderController::dateFieldLabel($dateField)" />
                    @if (! $explicitDate && (request()->filled('ready') || request()->filled('deadline')))
                        <p class="mt-1 text-[11px] text-ink-500">Penanda pengiriman aktif: mencari di semua tanggal.</p>
                    @endif
                </div>

                <div class="flex flex-wrap items-center gap-2 lg:ml-auto">
                    <label for="order-sort" class="whitespace-nowrap text-xs text-ink-500">Urutkan</label>
                    <select id="order-sort" name="sort" class="form-control w-48" onchange="this.form.requestSubmit()">
                        @foreach (OrderController::SORTS as $value => $label)
                            <option value="{{ $value }}" @selected((string) request('sort') === $value)>{{ $label }}</option>
                        @endforeach
                    </select>
                    <x-ui.button type="submit" icon="filter">Cari</x-ui.button>
                    @if (request()->hasAny(['search', 'search_by', 'from', 'to', 'range', 'sort', ...OrderController::EXTRA_FILTER_KEYS]))
                        <x-ui.button :href="route('admin.orders.index', request()->only(['stage', 'marketplace', 'store', 'courier', 'per_page', 'ready', 'deadline']))"
                                     variant="ghost" size="icon" title="Reset pencarian">
                            <x-icon name="close" class="h-4 w-4" />
                        </x-ui.button>
                    @endif
                </div>
            </div>

            {{-- Saringan tambahan: dipilih langsung, daftar ikut berubah. --}}
            @php
                $extraSelects = [
                    'kind' => ['Jenis pesanan', OrderController::KIND_FILTERS],
                    'content' => ['Isi pesanan', OrderController::CONTENT_FILTERS],
                    'shipping_method' => ['Layanan kirim', $shippingMethods->mapWithKeys(fn ($value) => [$value => $value])->all()],
                    'order_status' => ['Status marketplace', $orderStatuses->mapWithKeys(fn ($value) => [$value => $value])->all()],
                    'returned' => ['Retur', OrderController::RETURN_FILTERS],
                ];
            @endphp
            <div class="flex flex-wrap items-center gap-2" data-extra-filters>
                <span class="inline-flex items-center gap-1 text-xs text-ink-500">Saring juga <x-ui.hint text="Saringan tambahan. Bisa digabung dengan tab, marketplace, toko, kurir, dan tanggal." /></span>
                @foreach ($extraSelects as $name => [$label, $options])
                    @continue (empty($options) && ! request()->filled($name))
                    <select name="{{ $name }}" aria-label="{{ $label }}" onchange="this.form.requestSubmit()"
                            @class(['form-control w-auto max-w-52', 'border-brand-500 bg-brand-50 text-brand-800' => request()->filled($name)])>
                        <option value="">{{ $label }}: semua</option>
                        @foreach ($options as $value => $optionLabel)
                            <option value="{{ $value }}" @selected((string) request($name) === (string) $value)>{{ $optionLabel }}</option>
                        @endforeach
                    </select>
                @endforeach
            </div>

            @if ($searchTerms > 1)
                <p class="flex items-center gap-1 text-xs text-ink-500">
                    <x-icon name="info" class="h-4 w-4" /> Mencari {{ $searchTerms }} nomor sekaligus (cocok persis). Ditemukan {{ $orders->total() }} pesanan.
                </p>
            @endif
        </form>

        {{--
            Pilih banyak pesanan untuk aksi massal. Centang per baris, centang
            judul kolom untuk satu halaman, lalu "pilih seluruh hasil saringan"
            untuk semua halaman. Jumlah pesanan, unit, dan SKU pilihan tampil
            di bilah aksi.
        --}}
        @php
            $bulkFilters = array_filter(request()->only([...OrderController::FILTER_KEYS, 'status']), fn ($value) => filled($value));
            $bulkRows = collect($orders->items())->mapWithKeys(fn ($order) => [$order->id => [
                'u' => (int) $order->totalQuantity(),
                's' => $order->items->pluck('sku')->unique()->values()->all(),
                'g' => OrderController::STAGE_LABELS[$order->stage()] ?? '',
            ]]);
        @endphp
        <div x-data="orderBulk({
                ids: @js(collect($orders->items())->pluck('id')->all()),
                rows: @js($bulkRows),
                total: {{ $orders->total() }},
                key: @js(collect(request()->query())->except(['page', 'per_page', 'sort'])->sortKeys()->toJson()),
                summaryUrl: @js(route('admin.orders.bulk.summary', request()->query())),
             })" data-order-bulk>
            <div x-show="count > 0" x-cloak data-bulk-bar
                 class="sticky top-[calc(var(--navbar-height)+0.5rem)] z-20 mx-4 my-3 rounded-lg border border-blue-300 bg-blue-50 px-4 py-3 shadow-sm">
                <div class="flex flex-col gap-3 lg:flex-row lg:items-center lg:justify-between">
                    <div class="min-w-0">
                        <p class="text-sm font-semibold text-blue-900" x-text="headline"></p>
                        <p class="mt-0.5 text-xs text-blue-900/80" x-show="detail" x-text="detail" data-bulk-detail></p>
                        <p class="mt-0.5 flex flex-wrap items-center gap-x-3 text-xs text-blue-800/80">
                            <template x-if="! allFiltered && offPage > 0">
                                <span x-text="`${offPage} di antaranya dari halaman lain`"></span>
                            </template>
                            <template x-if="! allFiltered && pageChosen && total > ids.length">
                                <button type="button" x-on:click="chooseEverything()"
                                        class="font-medium text-blue-700 underline underline-offset-4 hover:text-blue-900"
                                        x-text="`Pilih seluruh ${new Intl.NumberFormat('id-ID').format(total)} pesanan sesuai saringan`"></button>
                            </template>
                            <button type="button" x-on:click="clearAll()" class="font-medium text-blue-700 underline underline-offset-4 hover:text-blue-900">Batalkan pilihan</button>
                        </p>
                    </div>

                    <div class="flex flex-wrap items-center gap-2">
                        {{-- Unduhan berkas: data-no-ajax, tidak lewat navigasi AJAX. --}}
                        <form method="POST" action="{{ route('admin.orders.bulk.export') }}" data-no-ajax>
                            @csrf
                            @include('admin.orders.partials.bulk-selection', ['filters' => $bulkFilters])
                            <button type="submit" class="btn btn-default" title="Unduh Excel pesanan yang dipilih beserta isi barangnya">
                                <x-icon name="document" class="h-4 w-4" /> Export Excel
                            </button>
                        </form>
                        @can('imports.create')
                            <button type="button" class="btn btn-default" x-on:click="open('deadline')" :class="panel === 'deadline' && 'ring-2 ring-blue-300'">
                                <x-icon name="clock" class="h-4 w-4" /> Batas kirim
                            </button>
                        @endcan
                        @can('imports.cancel')
                            <button type="button" class="btn btn-default text-red-600" x-on:click="open('cancel')" :class="panel === 'cancel' && 'ring-2 ring-red-300'">
                                <x-icon name="x-circle" class="h-4 w-4" /> Tandai batal
                            </button>
                            <form method="POST" action="{{ route('admin.orders.bulk') }}"
                                  x-on:submit="if (! confirm(`Cabut pembatalan ${count} pesanan yang dipilih? Yang tidak sedang batal dilewati.`)) { $event.preventDefault() } else { forget() }">
                                @csrf
                                <input type="hidden" name="action" value="restore">
                                @include('admin.orders.partials.bulk-selection', ['filters' => $bulkFilters])
                                <button type="submit" class="btn btn-default"><x-icon name="refresh" class="h-4 w-4" /> Cabut batal</button>
                            </form>
                        @endcan
                        <button type="button" x-on:click="clearAll()" title="Batalkan pilihan" class="btn btn-ghost btn-icon text-blue-800">
                            <x-icon name="close" class="h-4 w-4" />
                        </button>
                    </div>
                </div>

                @can('imports.create')
                    <div x-show="panel === 'deadline'" x-cloak class="mt-3 flex flex-col gap-2 border-t border-blue-200 pt-3 sm:flex-row sm:items-end">
                        <form method="POST" action="{{ route('admin.orders.bulk') }}" class="flex flex-wrap items-end gap-2" x-on:submit="forget()">
                            @csrf
                            <input type="hidden" name="action" value="deadline">
                            @include('admin.orders.partials.bulk-selection', ['filters' => $bulkFilters])
                            <label class="block">
                                <span class="mb-1 block text-xs text-ink-600">Batas kirim baru</span>
                                <input type="datetime-local" name="ship_by" required class="form-control w-56" value="{{ now()->endOfDay()->format('Y-m-d\TH:i') }}">
                            </label>
                            <button type="submit" class="btn btn-primary"><x-icon name="check" class="h-4 w-4" /> <span x-text="`Terapkan ke ${count} pesanan`"></span></button>
                        </form>
                        <form method="POST" action="{{ route('admin.orders.bulk') }}"
                              x-on:submit="if (! confirm(`Kembalikan batas kirim ${count} pesanan ke hitungan sistem?`)) { $event.preventDefault() } else { forget() }">
                            @csrf
                            <input type="hidden" name="action" value="deadline_reset">
                            @include('admin.orders.partials.bulk-selection', ['filters' => $bulkFilters])
                            <button type="submit" class="btn btn-ghost">Kembalikan ke hitungan sistem</button>
                        </form>
                        <p class="text-[11px] text-ink-500 sm:ml-auto sm:max-w-xs">Hanya resi yang belum dikirim dan tidak batal yang diubah.</p>
                    </div>
                @endcan

                @can('imports.cancel')
                    <div x-show="panel === 'cancel'" x-cloak class="mt-3 border-t border-blue-200 pt-3">
                        <form method="POST" action="{{ route('admin.orders.bulk') }}" class="flex flex-wrap items-end gap-2"
                              x-on:submit="if (! confirm(`Tandai batal ${count} pesanan yang dipilih?`)) { $event.preventDefault() } else { forget() }">
                            @csrf
                            <input type="hidden" name="action" value="cancel">
                            @include('admin.orders.partials.bulk-selection', ['filters' => $bulkFilters])
                            <label class="block min-w-64 flex-1">
                                <span class="mb-1 block text-xs text-ink-600">Alasan pembatalan</span>
                                <input type="text" name="cancellation_reason" required maxlength="255" placeholder="Mis. dibatalkan pembeli" class="form-control w-full">
                            </label>
                            <button type="submit" class="btn btn-danger"><x-icon name="x-circle" class="h-4 w-4" /> <span x-text="`Tandai batal ${count} pesanan`"></span></button>
                        </form>
                        <p class="mt-1.5 text-[11px] text-ink-500">Aturannya sama dengan Tandai batal per baris. Yang sudah batal, sudah diserahkan ke kurir, atau di-QC kemas bukan hari ini dilewati.</p>
                    </div>
                @endcan
            </div>

        {{-- Tiap pesanan: baris judul (resi, toko, waktu) lalu baris isi (barang, pengiriman, status, aksi). --}}
        <div class="overflow-x-auto">
            <table class="min-w-full text-sm" data-order-list>
                <thead class="bg-ink-50 text-left text-[13px] text-ink-500">
                    <tr>
                        <th class="h-8 px-4 py-0 font-normal"><span class="inline-flex items-center gap-1">@if ($orders->isNotEmpty())<input type="checkbox" :checked="pageChosen" :indeterminate="pageSome" x-on:change="togglePage()" title="Pilih semua pesanan di halaman ini" aria-label="Pilih semua pesanan di halaman ini" data-bulk-page class="mr-2 h-4 w-4 rounded border-ink-300 text-ink-950 focus:ring-ink-950">@endif Barang Dipesan <x-ui.hint text="SKU dan jumlah per pesanan. SKU berwarna kuning belum terdaftar di master barang." /></span></th>
                        <th class="h-8 px-3 py-0 font-normal"><span class="inline-flex items-center gap-1">Pengiriman <x-ui.hint text="Ekspedisi, metode kirim, nama pembeli, dan catatan pembeli dari berkas import." /></span></th>
                        <th class="h-8 px-3 py-0 font-normal"><span class="inline-flex items-center gap-1">Status Gudang <x-ui.hint text="Posisi pesanan di proses gudang, dihitung dari dokumen gudangnya. Status marketplace hanya ditampilkan sebagai keterangan." /></span></th>
                        <th class="h-8 px-4 py-0 text-right font-normal">Aksi</th>
                    </tr>
                </thead>
                @forelse ($orders as $order)
                    @php
                        $orderStage = $order->stage();
                        $twin = $twinsOf($order);
                        $unmatchedItems = $order->unmatchedItems();
                    @endphp
                    <tbody @class(['border-t border-ink-200', 'bg-rose-50/40' => $twin->isNotEmpty()]) :class="isSelected({{ $order->id }}) && '!bg-blue-50/60'">
                        <tr class="bg-ink-50/70 text-xs">
                            <td colspan="4" class="px-4 py-2">
                                <div class="flex flex-wrap items-center gap-x-4 gap-y-1">
                                    <label class="-my-1 -ml-1 inline-flex cursor-pointer items-center p-1" title="Pilih pesanan ini">
                                        <input type="checkbox" :checked="isSelected({{ $order->id }})" x-on:change="toggle({{ $order->id }})" data-bulk-row="{{ $order->id }}"
                                               class="h-4 w-4 rounded border-ink-300 text-ink-950 focus:ring-ink-950">
                                        <span class="sr-only">Pilih resi {{ $order->tracking_number }}</span>
                                    </label>
                                    <span class="font-mono text-[13px] font-semibold text-ink-950" title="Nomor resi">{{ $order->tracking_number }}</span>
                                    <span class="flex min-w-0 items-center gap-1.5 text-ink-700">
                                        <x-ui.marketplace-mark :marketplace="$order->marketplace" />
                                        <span class="max-w-56 truncate">{{ $order->store_name ?: ($order->marketplace ?: 'Tanpa toko') }}</span>
                                        @if ($order->order_number)
                                            <span class="font-mono text-ink-500" title="Nomor pesanan">· {{ $order->order_number }}</span>
                                        @endif
                                    </span>
                                    @if ($twin->isNotEmpty())
                                        <span class="inline-flex items-center gap-1 font-medium text-rose-700" title="Pesanan yang sama juga punya resi: {{ $twin->implode(', ') }}">
                                            <x-icon name="warning" class="h-3.5 w-3.5" /> Resi duplikat: <span class="font-mono">{{ $twin->implode(', ') }}</span>
                                        </span>
                                    @endif
                                    @if ($unmatchedItems->isNotEmpty())
                                        <span class="inline-flex items-center gap-1 font-medium text-amber-700">
                                            <x-icon name="warning" class="h-3.5 w-3.5" /> SKU tidak dikenal: <span class="font-mono">{{ $unmatchedItems->pluck('sku')->unique()->implode(', ') }}</span>
                                        </span>
                                    @endif
                                    <span class="ml-auto flex flex-wrap items-center gap-x-4 gap-y-1 whitespace-nowrap text-ink-500">
                                        @if ($order->ship_by && $orderStage !== ShipmentOrder::STAGE_SHIPPED && $orderStage !== ShipmentOrder::STAGE_CANCELLED)
                                            @php [$dlText, $dlTone] = $order->deadlineState(); @endphp
                                            <span class="inline-flex items-center gap-1" data-deadline
                                                  title="{{ $order->isShipByLocked() ? ($order->ship_by_source === 'tiktok' ? 'Dikunci menurut TikTok' : 'Diubah manual') : 'Waktu bayar + '.(OrderController::orderKind($order) ?: 'aturan') }}">
                                                Kirim sebelum <span class="font-medium text-ink-800">{{ $order->ship_by->format('d/m/Y H:i') }}</span>
                                                <x-ui.badge :variant="$dlTone">{{ $dlText }}</x-ui.badge>
                                            </span>
                                        @endif
                                        @if ($order->order_date)
                                            <span title="Tanggal pesanan di marketplace">Dipesan <span class="text-ink-700">{{ $order->order_date->format('d/m/Y') }}</span></span>
                                        @endif
                                        @if ($order->outbound?->resi_verified_at && in_array($orderStage, [ShipmentOrder::STAGE_HANDOVER, ShipmentOrder::STAGE_SHIPPED], true))
                                            <span title="Waktu resi discan di QC Kemas">QC <span class="text-ink-700">{{ $order->outbound->resi_verified_at->format('d/m/Y H:i') }}</span></span>
                                        @endif
                                        @if ($order->shipped_at && $orderStage === ShipmentOrder::STAGE_SHIPPED)
                                            <span title="Waktu paket diserahkan ke kurir (Serah Terima Paket)">Serah terima <span class="font-medium text-emerald-700">{{ $order->shipped_at->format('d/m/Y H:i') }}</span></span>
                                        @endif
                                        <span title="Waktu resi diimport">Diunggah <span class="text-ink-700">{{ $order->created_at->format('d/m/Y H:i') }}</span></span>
                                    </span>
                                </div>
                            </td>
                        </tr>
                        <tr class="align-top">
                            <td class="px-4 py-3">
                                <ul class="w-64 max-w-full space-y-1">
                                    @foreach ($order->items as $item)
                                        <li class="flex items-start justify-between gap-3 text-xs">
                                            <span class="min-w-0">
                                                <span @class(['block truncate font-mono', 'text-ink-900' => $item->isMatched(), 'text-amber-700' => ! $item->isMatched()])
                                                      title="{{ $item->product_name }}">{{ $item->sku }}</span>
                                                @unless ($item->isMatched())
                                                    <span class="mt-0.5 inline-flex items-center gap-1 rounded bg-amber-100 px-1.5 py-px text-[10px] font-medium text-amber-800 cursor-help"
                                                          data-hint-title="SKU tidak dikenal" data-hint="SKU ini tidak ada di master barang (bukan barang satuan maupun paket bundling), jadi tidak bisa ditarik saat QC." data-hint-next="Daftarkan SKU-nya di menu Barang; resinya langsung tertaut.">Tidak ada di sistem</span>
                                                @endunless
                                                @if ($item->product_name)
                                                    <span class="block truncate text-[11px] text-ink-400">{{ $item->product_name }}</span>
                                                @endif
                                            </span>
                                            <span class="shrink-0 font-medium tabular-nums text-ink-700">×{{ $item->quantity }}</span>
                                        </li>
                                    @endforeach
                                </ul>
                                @if ($order->items->count() > 1)
                                    <p class="mt-1.5 text-[11px] text-ink-400">{{ $order->items->count() }} SKU · {{ $order->totalQuantity() }} unit</p>
                                @endif
                            </td>
                            <td class="px-3 py-3">
                                <p class="text-xs text-ink-800">{{ $order->courier ?: 'Tanpa ekspedisi' }}</p>
                                @if ($order->shipping_method)
                                    <p class="text-[11px] text-ink-500">{{ $order->shipping_method }}</p>
                                @endif
                                @if ($order->buyer_name)
                                    <p class="mt-1 flex items-center gap-1 text-[11px] text-ink-500"><x-icon name="user" class="h-3 w-3" /> {{ $order->buyer_name }}</p>
                                @endif
                                @if ($order->buyer_note)
                                    <p class="mt-1 max-w-56 text-[11px] italic text-ink-500" title="Catatan pembeli">“{{ \Illuminate\Support\Str::limit($order->buyer_note, 80) }}”</p>
                                @endif
                            </td>
                            <td class="px-3 py-3">
                                <x-ui.badge :variant="OrderController::stageTone($orderStage)" class="cursor-help" data-hint-title="{{ OrderController::STAGE_LABELS[$orderStage] }}" data-hint="{{ $hints[$orderStage] ?? '' }}">{{ OrderController::STAGE_LABELS[$orderStage] }}</x-ui.badge>
                                @if ($twin->isNotEmpty())
                                    <x-ui.badge variant="danger" class="ml-1 cursor-help" data-hint-title="Resi duplikat" data-hint="Pesanan yang sama juga punya resi {{ $twin->implode(', ') }}. Pastikan hanya satu resi yang dikirim." data-hint-next="Tandai batal resi yang tidak dipakai.">Duplikat</x-ui.badge>
                                @endif
                                <p class="mt-1 max-w-56 text-[11px] text-ink-500">{{ $order->stageDetail() }}</p>
                                @if ($orderStage === ShipmentOrder::STAGE_AWAITING_QC && $order->stock_status)
                                    <div class="mt-1.5" data-stock-status="{{ $order->stock_status }}">
                                        @if ($order->stock_status === \App\Services\OrderPlanner::READY)
                                            <x-ui.badge variant="success" class="cursor-help" data-hint-title="Siap dikemas" data-hint="Semua barangnya kebagian stok. Stok dibagi ke resi yang paling mendesak lebih dulu.">Siap dikemas</x-ui.badge>
                                        @elseif ($order->stock_status === \App\Services\OrderPlanner::WAITING)
                                            <x-ui.badge variant="warning">Menunggu stok</x-ui.badge>
                                            @if ($order->stock_note)
                                                <p class="mt-0.5 max-w-56 text-[11px] text-amber-700">{{ $order->stock_note }}</p>
                                            @endif
                                        @endif
                                    </div>
                                @endif
                                @if ($order->isOpen())
                                    <div class="mt-1.5 flex flex-wrap items-center gap-1">
                                        @if ($kind = OrderController::orderKind($order))
                                            <x-ui.badge variant="outline">{{ $kind }}</x-ui.badge>
                                        @endif
                                        @if ($order->is_priority)
                                            <x-ui.badge variant="purple" class="cursor-help" data-hint-title="Prioritas" data-hint="{{ $order->ship_by_source === 'tiktok' ? 'Dikunci menurut TikTok: harus dikirim hari ini.' : 'Pengiriman '.$order->shipping_method.': kirim hari yang sama.' }}">Prioritas</x-ui.badge>
                                        @endif
                                        @if ($order->differsFromTikTok())
                                            <x-ui.badge variant="danger" class="cursor-help" data-hint-title="Beda dengan TikTok" data-hint="Hitungan sistem: {{ $order->computed_ship_by?->format('d/m/Y H:i') ?? 'belum ada' }}. TikTok meminta lebih cepat." data-hint-next="Betulkan lama PO barangnya.">Beda dgn TikTok</x-ui.badge>
                                        @elseif (! $order->ship_by)
                                            <x-ui.badge variant="warning" class="cursor-help" data-hint-title="Belum ada batas kirim" data-hint="Barangnya belum punya lama PO yang berlaku pada waktu bayar pesanan ini." data-hint-next="Isi di menu Lama PO.">Lama PO belum diisi</x-ui.badge>
                                        @endif
                                    </div>
                                @endif
                                @if ($order->order_status)
                                    <p class="mt-1 text-[11px] text-ink-400" title="Status di marketplace saat diimport (hanya keterangan)">Marketplace: {{ $order->order_status }}</p>
                                @endif
                            </td>
                            <td class="px-4 py-3">
                                <div class="flex flex-wrap items-start justify-end gap-0.5">
                                    @if ($order->outbound)
                                        @if ($orderStage === ShipmentOrder::STAGE_AWAITING_QC && ! $order->outbound->isPosted())
                                            @can('outbounds.scan')
                                                <a href="{{ route('admin.outbounds.scan', $order->outbound) }}" class="btn btn-ghost btn-icon" title="Lanjutkan scan di QC Kemas">
                                                    <x-icon name="scan" class="h-4 w-4" />
                                                </a>
                                            @endcan
                                        @endif
                                        @can('outbounds.view')
                                            <a href="{{ route('admin.outbounds.show', $order->outbound) }}" class="btn btn-ghost btn-icon" title="Dokumen {{ $order->outbound->code }}">
                                                <x-icon name="eye" class="h-4 w-4" />
                                            </a>
                                        @endcan
                                    @endif
                                    @if ($order->import)
                                        <a href="{{ route('admin.imports.show', $order->import) }}" class="btn btn-ghost btn-icon" title="Batch import asal resi ini">
                                            <x-icon name="import" class="h-4 w-4" />
                                        </a>
                                    @endif
                                    @can('imports.create')
                                        @if ($order->isOpen())
                                            <div class="relative" x-data="{ open: false }" @keydown.escape="open = false">
                                                <button type="button" class="btn btn-ghost btn-icon" title="Ubah batas kirim" @click="open = ! open">
                                                    <x-icon name="clock" class="h-4 w-4" />
                                                </button>
                                                <div x-show="open" x-cloak @click.outside="open = false"
                                                     class="absolute right-0 z-20 mt-1 w-64 rounded-lg border border-ink-200 bg-white p-3 text-left shadow-lg">
                                                    <form method="POST" action="{{ route('admin.orders.deadline', $order) }}" class="space-y-2">
                                                        @csrf
                                                        @method('PUT')
                                                        <label class="block text-xs font-medium text-ink-700" for="ship-by-{{ $order->id }}">Batas kirim resi ini</label>
                                                        <input id="ship-by-{{ $order->id }}" type="datetime-local" name="ship_by" class="form-control w-full" required
                                                               value="{{ ($order->ship_by ?? now()->endOfDay())->format('Y-m-d\TH:i') }}">
                                                        <p class="text-[11px] text-ink-500">Hitungan sistem: {{ $order->computed_ship_by?->format('d/m/Y H:i') ?? 'belum ada' }}</p>
                                                        <x-ui.button type="submit" size="sm" class="w-full">Simpan</x-ui.button>
                                                    </form>
                                                    @if ($order->isShipByLocked())
                                                        <form method="POST" action="{{ route('admin.orders.deadline.reset', $order) }}" class="mt-2">
                                                            @csrf
                                                            @method('DELETE')
                                                            <x-ui.button type="submit" size="sm" variant="ghost" class="w-full">Kembalikan ke hitungan sistem</x-ui.button>
                                                        </form>
                                                    @endif
                                                </div>
                                            </div>
                                        @endif
                                    @endcan
                                    @include('admin.imports.partials.cancel-control')
                                </div>
                            </td>
                        </tr>
                    </tbody>
                @empty
                    <tbody>
                        <tr>
                            <td colspan="4">
                                <x-ui.empty-state icon="shopping-cart" title="Belum ada pesanan"
                                                  description="Pesanan muncul di sini setelah berkas resi dari TikTok Shop diimport. Coba ubah tanggal atau filter bila sudah pernah import." />
                            </td>
                        </tr>
                    </tbody>
                @endforelse
            </table>
        </div>

        <x-ui.pagination :paginator="$orders" unit="pesanan" />
        </div>
    </div>
</x-app-layout>
