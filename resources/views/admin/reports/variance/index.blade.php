{{--
    Barang Sering Selisih.

    Saldo Stok menjawab "berapa stoknya". Halaman ini menjawab "SKU mana yang
    angkanya tidak bisa dipercaya". Semua angka dalam unit; tidak ada harga.
--}}
@php
    $num = fn ($value) => number_format((int) $value, 0, ',', '.');
    $tabs = \App\Http\Controllers\Admin\StockVarianceController::TABS;
    $tabUrl = fn (string $key) => route('admin.reports.variance', array_filter(
        ['tab' => $key === 'sku' ? null : $key] + $filters->periodQuery() + ['search' => $filters->search, 'location' => $filters->location, 'view' => $filters->view === 'semua' ? null : $filters->view, 'sumber' => $key === 'luar' ? null : $filters->internalSource()],
    ));
@endphp
<x-app-layout title="Barang Sering Selisih">
    <x-ui.page-header title="Barang Sering Selisih" icon="warning"
                      subtitle="SKU yang stok sistemnya berkali-kali tidak cocok dengan barang di rak: dari opname, penyesuaian, edit stok, dan stok habis saat QC Kemas.">
        <x-slot name="actions">
            @can('reports.export')
                <x-ui.button :href="route('admin.reports.variance.export', request()->query())" variant="secondary" icon="excel" data-no-ajax>
                    Export Excel
                </x-ui.button>
                <x-ui.button :href="route('admin.reports.variance.pdf', request()->query())" variant="secondary" icon="document" data-no-ajax>
                    Export PDF
                </x-ui.button>
            @endcan
        </x-slot>
    </x-ui.page-header>

    @if ($tab !== 'luar')
    <div class="grid grid-cols-2 gap-4 xl:grid-cols-5">
        <x-ui.stat-card label="SKU Selisih" :value="$num($summary['products'])" icon="box"
                        info="SKU yang punya minimal satu kejadian selisih pada periode ini."
                        :hint="$num($summary['rawan']).' Rawan (≥'.\App\Services\StockVarianceService::RAWAN.'× selisih)'"
                        :href="route('admin.reports.variance', $filters->periodQuery() + array_filter(['view' => 'rawan', 'sumber' => $filters->internalSource()]))" accent />
        <x-ui.stat-card label="Unit Kurang" :value="$num($summary['short'])" icon="arrow-down-left"
                        info="Total unit yang ternyata tidak ada di rak (opname kurang, barang hilang, koreksi minus)."
                        hint="Barang tidak ditemukan / dikoreksi turun" />
        <x-ui.stat-card label="Unit Lebih" :value="$num($summary['surplus'])" icon="arrow-up-right"
                        info="Total unit yang ternyata lebih banyak dari catatan (opname lebih, ditemukan kembali, koreksi plus)."
                        hint="Barang lebih / ditemukan" />
        <x-ui.stat-card label="Stok Habis di QC" :value="$num($summary['phantom'])" icon="scan"
                        info="Berapa kali packer harus mengganti SKU karena raknya kosong, padahal sistem masih mencatat stok. Tanda stok hantu."
                        hint="Kali substitusi karena stok habis"
                        :href="route('admin.reports.variance', $filters->periodQuery() + ['view' => 'hantu'])" />
        <x-ui.stat-card label="Akurasi Opname" icon="check-circle"
                        :value="$summary['accuracy'] !== null ? str_replace('.', ',', (string) $summary['accuracy']).'%' : '—'"
                        info="Persen baris opname yang hasil hitungnya sama persis dengan stok sistem."
                        :hint="$summary['counted_lines'] > 0 ? $num($summary['matched_lines']).' dari '.$num($summary['counted_lines']).' baris cocok' : 'Belum ada opname di periode ini'" />
    </div>

    <div class="mt-4 flex flex-wrap items-center gap-2 text-xs">
        <span class="rounded-full bg-control px-2.5 py-1 text-ink-600">
            Periode <span class="font-semibold text-ink-950">{{ $filters->label() }}</span> ({{ $filters->days() }} hari)
        </span>
        <span class="rounded-full bg-control px-2.5 py-1 text-ink-500">Barang rusak tidak dihitung: barangnya ada, hanya pindah ke saldo rusak</span>
    </div>
    @endif

    <form method="GET" action="{{ route('admin.reports.variance') }}" data-auto-submit
          class="my-5 flex flex-col gap-3 rounded-2xl border border-ink-100 bg-white p-4">
        @if ($tab !== 'sku')
            <input type="hidden" name="tab" value="{{ $tab }}">
        @endif
        <div class="flex flex-col gap-3 sm:flex-row sm:items-center">
            <div class="relative flex-1">
                <span class="pointer-events-none absolute inset-y-0 left-0 flex w-8 items-center justify-center text-ink-500">
                    <x-icon name="search" class="h-4 w-4" />
                </span>
                <x-text-input type="search" name="search" :value="$filters->search" placeholder="{{ $tab === 'luar' ? 'Cari SKU, nama barang, pemasok, penjahit, atau nomor dokumen...' : 'Cari SKU, nama barang, atau rak...' }}" class="pl-8" />
            </div>

            @php($selectedSource = $tab === 'luar' ? \App\Support\StockVarianceFilters::sourceForSection($section) : $filters->internalSource())
            <x-ui.select name="sumber" class="sm:w-56" data-hint="Dari mana selisihnya. Sumber pihak luar (penerimaan, penjahit, retur, ...) membuka tab Kurang dari Pihak Luar.">
                <option value="">Semua sumber</option>
                <optgroup label="Di dalam gudang">
                    @foreach (\App\Support\StockVarianceFilters::internalSources() as $key => $label)
                        <option value="{{ $key }}" @selected($selectedSource === $key)>{{ $label }}</option>
                    @endforeach
                </optgroup>
                <optgroup label="Dari pihak luar">
                    @foreach (\App\Support\StockVarianceFilters::EXTERNAL_SOURCES as $key => [, $label])
                        <option value="{{ $key }}" @selected($selectedSource === $key)>{{ $label }}</option>
                    @endforeach
                </optgroup>
            </x-ui.select>

            @if ($tab !== 'luar')
            <x-ui.select name="view" class="sm:w-48">
                @foreach (\App\Support\StockVarianceFilters::VIEWS as $key => $label)
                    <option value="{{ $key }}" @selected($filters->view === $key)>{{ $label }}</option>
                @endforeach
            </x-ui.select>

            <x-ui.select name="location" class="sm:w-40">
                <option value="">Semua rak</option>
                <option value="{{ \App\Support\StockVarianceFilters::NO_LOCATION }}" @selected($filters->location === \App\Support\StockVarianceFilters::NO_LOCATION)>Belum ada lokasi</option>
                @foreach ($locations as $location)
                    <option value="{{ $location }}" @selected($filters->location === $location)>{{ $location }}</option>
                @endforeach
            </x-ui.select>
            @endif

            @if ($tab === 'sku')
                <x-ui.select name="sort" class="sm:w-52">
                    @foreach (\App\Support\StockVarianceFilters::SORTS as $key => $label)
                        <option value="{{ $key }}" @selected($filters->sort === $key)>Urut: {{ $label }}</option>
                    @endforeach
                </x-ui.select>
            @endif
        </div>

        <div class="flex flex-col gap-3 sm:flex-row sm:items-end sm:justify-between">
            <x-ui.date-filter label="Periode" :allow-all="false" :range="$filters->range()" />

            <div class="flex items-center gap-2">
                <x-ui.button type="submit" variant="secondary" icon="filter" class="flex-1 sm:flex-none">Terapkan</x-ui.button>
                @if (request()->hasAny(['search', 'view', 'location', 'sort', 'from', 'to', 'sumber']))
                    <x-ui.button :href="route('admin.reports.variance', $tab === 'sku' ? [] : ['tab' => $tab])" variant="ghost" size="icon" title="Reset filter">
                        <x-icon name="refresh" class="h-4 w-4" />
                    </x-ui.button>
                @endif
            </div>
        </div>
    </form>

    <div class="scrollbar-none mb-4 flex gap-1 overflow-x-auto border-b border-ink-200 text-sm">
        @foreach ($tabs as $key => $label)
            <a href="{{ $tabUrl($key) }}"
               @class(['-mb-px inline-flex items-center gap-1.5 whitespace-nowrap border-b-2 px-3 py-2', 'border-brand-500 font-medium text-ink-950' => $tab === $key, 'border-transparent text-ink-500 hover:text-ink-700' => $tab !== $key])>
                {{ $label }}
            </a>
        @endforeach
    </div>

    @include('admin.reports.variance.tab-'.$tab)
</x-app-layout>
