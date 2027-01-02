@php
    // $products: koleksi barang aktif, $items: baris yang sudah ada, $mode: inbound|outbound
    $mode = $mode ?? 'inbound';
    $checkStock = $mode === 'outbound';
    $withCondition = $mode === 'return';
    $withActual = $mode === 'adjustment';
    // Kiriman pemasok bisa datang penyok; yang rusak dicatat terpisah sejak
    // diterima supaya tautan ke surat jalannya terjaga untuk klaim.
    $withDamaged = $mode === 'inbound';

    /*
        Untuk paket bundling, "stok" berisi berapa paket yang masih bisa
        dirakit dari komponennya. Angka itulah yang membatasi berapa banyak
        yang boleh dipesan — kolom stok paket sendiri selamanya nol, dan
        memakainya akan membuat setiap paket tampak melebihi stok.
    */
    $catalog = $products->map(fn ($product) => [
        'id' => $product->id,
        'name' => $product->name,
        'sku' => $product->sku,
        'unit' => $product->unit,
        'stock' => $product->availableStock(),
        // Penyesuaian stok bisa mengoreksi saldo rusak.
        'damaged' => (int) $product->damaged_stock,
        'is_bundle' => $product->isBundle(),
    ])->values();

    // Rincian rusak/hilang hanya ada pada baris retur.
    $initial = collect(old('items', ($items ?? collect())->map(fn ($item) => [
        'product_id' => $item->product_id,
        'quantity' => $item->quantity,
        'damaged' => $withCondition || $withDamaged ? $item->damaged_quantity : 0,
        'missing' => $withCondition ? $item->missingQuantity() : 0,
        'expected' => $withDamaged ? $item->expected_quantity : null,
        // Asal baris (penerimaan dari banyak pemasok / batch).
        'supplier_id' => $withDamaged ? $item->supplier_id : null,
        'sewing_batch_id' => $withDamaged ? $item->sewing_batch_id : null,
        'actual' => $withActual ? $item->actual_quantity : 0,
        'note' => $item->note,
    ])->all()))->values();
@endphp

<div x-data="lineItems({{ Js::from($initial) }}, {{ Js::from($catalog) }}, {{ Js::from($bucket ?? 'good') }}, {{ Js::from($sources ?? null) }})"
     x-on:adjustment-bucket.window="bucket = $event.detail"
     x-on:inbound-multi.window="setMulti($event.detail)"
     x-on:inbound-add-rows.window="append($event.detail)"
     class="overflow-hidden rounded-2xl border border-ink-100 bg-white">

    <div class="flex flex-wrap items-center justify-between gap-3 border-b border-ink-100 px-5 py-4 sm:px-6">
        <div>
            <h2 class="text-sm font-semibold text-ink-950">Baris Barang</h2>
            <p class="mt-0.5 text-xs text-ink-500">
                <span x-text="filledRows"></span> baris &middot; total <span class="font-medium text-ink-950" x-text="totalQuantity"></span> unit
                @if ($withActual)
                    &middot; <span class="font-medium text-ink-950" x-text="changedRows"></span> baris berselisih
                    &middot; <span class="font-medium text-emerald-600" x-text="'+' + increaseQuantity"></span>
                    &middot; <span class="font-medium text-red-600" x-text="'-' + decreaseQuantity"></span>
                @endif
                @if ($withCondition)
                    &middot; <span class="font-medium text-emerald-600" x-text="goodQuantity"></span> layak jual
                    &middot; <span class="font-medium text-red-600" x-text="damagedQuantity"></span> rusak
                    &middot; <span class="font-medium text-amber-600" x-text="missingQuantity"></span> hilang
                @endif
                @if ($withDamaged)
                    &middot; <span class="font-medium text-emerald-600" x-text="goodQuantity"></span> layak jual
                    &middot; <span class="font-medium text-red-600" x-text="damagedQuantity"></span> rusak
                    <template x-if="shortQuantity > 0">
                        <span>&middot; <span class="font-medium text-amber-600" x-text="shortQuantity"></span> kurang dari surat jalan</span>
                    </template>
                @endif
            </p>
        </div>

        <x-ui.button type="button" variant="secondary" size="sm" icon="plus" x-on:click="add()" x-show="! multi">
            Tambah Baris
        </x-ui.button>
    </div>

    <x-input-error :messages="$errors->get('items')" class="px-5 pt-4 sm:px-6" />

    @if ($products->isEmpty())
        <x-ui.empty-state icon="box" title="Belum ada barang aktif"
                          description="Tambahkan barang di menu Barang sebelum membuat dokumen.">
            @can('products.create')
                <x-slot name="action">
                    <x-ui.button :href="route('admin.products.create')" icon="plus">Tambah Barang</x-ui.button>
                </x-slot>
            @endcan
        </x-ui.empty-state>
    @else
        @php ob_start(); @endphp
                <div class="px-5 py-4 sm:px-6">
                    <div class="flex flex-col gap-3 sm:flex-row sm:items-start">
                        {{-- Barang --}}
                        <div class="flex-1 space-y-1.5">
                            <label class="block text-xs font-medium text-ink-500" x-text="'Barang #' + (indexOf(row) + 1)"></label>
                            <select x-model="row.product_id" :name="`items[${indexOf(row)}][product_id]`"
                                    class="form-control">
                                <option value="">Pilih barang…</option>
                                <template x-for="product in products" :key="product.id">
                                    <option :value="product.id" :selected="String(product.id) === String(row.product_id)" x-text="`${product.sku} — ${product.name}`"></option>
                                </template>
                            </select>

                            <template x-if="isDuplicate(row)">
                                <p class="flex items-center gap-1.5 text-[11px] font-medium text-amber-600">
                                    <x-icon name="info" class="h-3.5 w-3.5 shrink-0" />
                                    <span x-text="multi ? 'Barang ini dengan pemasok/batch yang sama juga ada di baris lain — jumlahnya akan digabung.' : 'Barang ini juga ada di baris lain — jumlahnya akan digabung.'"></span>
                                </p>
                            </template>

                            @if ($withDamaged)
                                <template x-if="multi">
                                    <span>
                                        <input type="hidden" :name="`items[${indexOf(row)}][supplier_id]`" :value="row.supplier_id">
                                        <input type="hidden" :name="`items[${indexOf(row)}][sewing_batch_id]`" :value="row.sewing_batch_id">
                                    </span>
                                </template>
                                <template x-if="batchSisa(row) !== null">
                                    <p class="text-[11px] font-medium text-sky-700" x-text="`Sisa di batch: ${batchSisa(row)} pcs`"></p>
                                </template>
                                <template x-if="batchOf(row) && ! batchHasProduct(row)">
                                    <p class="text-[11px] font-medium text-red-600">Varian ini tidak ada di batch WIP Jahit yang dipilih. Ganti barangnya sesuai batch, atau pilih "Bukan dari batch jahit".</p>
                                </template>
                            @endif

                            <template x-if="product(row)">
                                <p class="flex flex-wrap items-center gap-1.5">
                                    <span class="inline-flex items-center gap-1 rounded-md bg-ink-100 px-1.5 py-0.5 font-mono text-[11px] font-semibold leading-4 text-ink-800 ring-1 ring-inset ring-ink-200">
                                        <span class="opacity-50">SKU</span>
                                        <span x-text="product(row).sku"></span>
                                    </span>
                                    <template x-if="product(row).is_bundle">
                                        <span class="inline-flex items-center rounded-full bg-blue-100 px-2 py-0.5 text-[11px] font-medium text-blue-700">Paket</span>
                                    </template>
                                    <span class="text-[11px] text-ink-400"
                                          x-text="product(row).is_bundle
                                              ? `Bisa dirakit: ${product(row).stock} ${product(row).unit} — isinya dipecah saat disimpan`
                                              : `Stok tersedia: ${product(row).stock} ${product(row).unit}`"></span>
                                </p>
                            </template>
                        </div>

                        {{-- Di HP: Jumlah, Surat jalan, Rusak sebaris; di layar lebar menyatu ke baris. --}}
                        @if ($withDamaged)<div class="grid grid-cols-3 gap-2 sm:contents">@endif

                        {{-- Jumlah --}}
                        @unless ($withActual)
                        <div class="w-full space-y-1.5 sm:w-36">
                            <label class="block text-xs font-medium text-ink-500">Jumlah</label>
                            <input type="number" min="1" x-model.number="row.quantity" :name="`items[${indexOf(row)}][quantity]`"
                                   class="form-control"
                                   @if ($checkStock) :class="isOverStock(row) && 'border-red-300 focus:border-red-500 focus:ring-red-500'" @endif>
                        </div>
                        @endunless

                        {{-- Hasil hitung fisik vs saldo tercatat --}}
                        @if ($withActual)
                            <div class="w-full space-y-1.5 sm:w-28">
                                <label class="block text-xs font-medium text-ink-500">Tercatat</label>
                                <p class="flex h-[2.625rem] items-center justify-center rounded-xl bg-ink-50 text-sm font-semibold text-ink-500 ring-1 ring-inset ring-ink-100"
                                   x-text="product(row) ? systemOf(row) : '—'"></p>
                            </div>

                            <div class="w-full space-y-1.5 sm:w-28">
                                <label class="block text-xs font-medium text-ink-500">Hitung Fisik</label>
                                <input type="number" min="0" x-model.number="row.actual" :name="`items[${indexOf(row)}][actual_quantity]`"
                                       class="block w-full rounded-lg text-sm font-semibold text-ink-950">
                            </div>

                            <div class="w-full space-y-1.5 sm:w-28">
                                <label class="block text-xs font-medium text-ink-500">Selisih</label>
                                <p class="flex h-[2.625rem] items-center justify-center rounded-xl text-sm font-semibold ring-1 ring-inset"
                                   :class="differenceOf(row) > 0 ? 'bg-emerald-50 text-emerald-700 ring-emerald-100'
                                        : (differenceOf(row) < 0 ? 'bg-red-50 text-red-700 ring-red-100' : 'bg-ink-50 text-ink-400 ring-ink-100')"
                                   x-text="differenceOf(row) > 0 ? '+' + differenceOf(row) : differenceOf(row)"></p>
                            </div>
                        @endif

                        {{-- Jumlah yang tertulis di surat jalan pemasok (opsional) --}}
                        @if ($withDamaged)
                            <div class="w-full space-y-1.5 sm:w-28">
                                <label class="flex items-center gap-1 whitespace-nowrap text-xs font-medium text-ink-500">
                                    Surat jalan
                                    <x-ui.hint text="Jumlah yang tertulis di surat jalan pemasok. Boleh dikosongkan. Bila diisi, kekurangannya masuk laporan Kurang dari Pihak Luar." />
                                </label>
                                <input type="number" min="0" x-model="row.expected" :name="`items[${indexOf(row)}][expected_quantity]`"
                                       placeholder="Opsional" class="form-control">
                                <p class="text-[11px]" x-show="row.expected !== ''"
                                   :class="shortOf(row) > 0 ? 'font-medium text-amber-600' : (surplusOf(row) > 0 ? 'text-sky-600' : 'text-emerald-600')"
                                   x-text="shortOf(row) > 0 ? `Kurang ${shortOf(row)}` : (surplusOf(row) > 0 ? `Lebih ${surplusOf(row)}` : 'Pas')"></p>
                            </div>
                        @endif

                        {{-- Kiriman yang datang rusak --}}
                        @if ($withDamaged)
                            <div class="w-full space-y-1.5 sm:w-28">
                                <label class="block text-xs font-medium text-ink-500">Rusak</label>
                                <input type="number" min="0" x-model.number="row.damaged" :name="`items[${indexOf(row)}][damaged_quantity]`"
                                       class="form-control"
                                       :class="isOverChecked(row) && 'border-red-300 focus:border-red-500 focus:ring-red-500'">
                                <p class="text-[11px] text-emerald-600" x-text="`${goodOf(row)} layak jual`"></p>
                            </div>
                        @endif

                        @if ($withDamaged)</div>@endif

                        {{-- Hasil pemeriksaan barang retur --}}
                        @if ($withCondition)
                            <div class="w-full space-y-1.5 sm:w-28">
                                <label class="block text-xs font-medium text-ink-500">Rusak</label>
                                <input type="number" min="0" x-model.number="row.damaged" :name="`items[${indexOf(row)}][damaged_quantity]`"
                                       class="form-control">
                            </div>

                            <div class="w-full space-y-1.5 sm:w-28">
                                <label class="block text-xs font-medium text-ink-500">Hilang</label>
                                <input type="number" min="0" x-model.number="row.missing" :name="`items[${indexOf(row)}][missing_quantity]`"
                                       class="form-control">
                                <p class="text-[11px] text-emerald-600" x-text="`${goodOf(row)} layak jual`"></p>
                            </div>
                        @endif

                        {{-- Di HP catatan dan tombol hapus sebaris. --}}
                        <div class="flex items-end gap-2 sm:contents">
                        {{-- Catatan --}}
                        <div class="w-full min-w-0 flex-1 space-y-1.5 sm:w-52 sm:flex-none">
                            <label class="block text-xs font-medium text-ink-500">Catatan</label>
                            <input type="text" x-model="row.note" :name="`items[${indexOf(row)}][note]`" placeholder="Opsional"
                                   class="form-control">
                        </div>

                        {{-- Hapus baris --}}
                        <div class="flex justify-end sm:pt-6">
                            <button type="button" x-on:click="remove(indexOf(row))" title="Hapus baris"
                                    class="inline-flex h-10 w-10 items-center justify-center rounded-xl text-ink-400 transition hover:bg-red-50 hover:text-red-600">
                                <x-icon name="trash" class="h-4 w-4" />
                                <span class="sr-only">Hapus baris</span>
                            </button>
                        </div>
                        </div>
                    </div>

                    @if ($withCondition)
                        <template x-if="isOverChecked(row)">
                            <p class="mt-2 flex items-center gap-1.5 text-xs font-medium text-red-600">
                                <x-icon name="warning" class="h-3.5 w-3.5 shrink-0" />
                                Rusak + hilang melebihi jumlah pada baris ini.
                            </p>
                        </template>
                    @endif

                    @if ($withDamaged)
                        <template x-if="isOverChecked(row)">
                            <p class="mt-2 flex items-center gap-1.5 text-xs font-medium text-red-600">
                                <x-icon name="warning" class="h-3.5 w-3.5 shrink-0" />
                                Jumlah rusak melebihi jumlah yang diterima pada baris ini.
                            </p>
                        </template>
                    @endif

                    @if ($checkStock)
                        <template x-if="isOverStock(row)">
                            <p class="mt-2 flex items-center gap-1.5 text-xs font-medium text-red-600">
                                <x-icon name="warning" class="h-3.5 w-3.5 shrink-0" />
                                <span x-text="`Melebihi stok tersedia (${product(row).stock} ${product(row).unit}).`"></span>
                            </p>
                        </template>
                    @endif
                </div>
        @php $rowBody = ob_get_clean(); @endphp

        <div x-ref="rows">
            {{-- Satu pemasok: daftar baris biasa. --}}
            <template x-if="! multi">
                <div class="divide-y divide-ink-50">
                    <template x-for="row in rows" :key="row.key">
{!! $rowBody !!}
                    </template>
                </div>
            </template>

            @if ($withDamaged)
                {{-- Banyak pemasok / batch WIP: baris dikelompokkan per kiriman. --}}
                <template x-if="multi">
                    <div class="divide-y divide-ink-100">
                        <template x-for="(section, sectionIndex) in sections" :key="section.key">
                            <div data-section>
                                <div class="space-y-3 bg-sky-50/70 px-5 py-4 sm:px-6">
                                    <div class="flex items-center justify-between gap-3">
                                        <p class="text-sm font-semibold text-ink-950">
                                            <span x-text="`Kiriman ${sectionIndex + 1}`"></span>
                                            <span class="font-normal text-ink-500" x-text="`· ${rowsOf(section).filter((row) => row.product_id).length} barang · ${sectionQuantity(section)} unit`"></span>
                                        </p>
                                        <button type="button" x-on:click="removeSection(section)" title="Hapus kiriman ini"
                                                class="inline-flex h-8 w-8 items-center justify-center rounded-lg text-ink-400 transition hover:bg-red-50 hover:text-red-600">
                                            <x-icon name="trash" class="h-4 w-4" />
                                            <span class="sr-only">Hapus kiriman</span>
                                        </button>
                                    </div>
                                    <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
                                        <div class="space-y-1.5">
                                            <label class="block text-xs font-medium text-ink-500">Pemasok</label>
                                            <select data-plain x-model="section.supplier_id" x-on:change="updateSection(section, true)" class="form-control bg-white">
                                                <option value="">Tanpa pemasok</option>
                                                <template x-for="supplier in (sources?.suppliers ?? [])" :key="supplier.id">
                                                    <option :value="supplier.id" :selected="String(supplier.id) === String(section.supplier_id)" x-text="supplier.name"></option>
                                                </template>
                                            </select>
                                        </div>
                                        <div class="space-y-1.5">
                                            <label class="block text-xs font-medium text-ink-500">Batch WIP Jahit</label>
                                            <select data-plain x-model="section.sewing_batch_id" :disabled="! batchesOf(section).length && ! section.sewing_batch_id"
                                                    x-on:change="updateSection(section); if (! rowsOf(section).some((row) => row.product_id)) fillFromBatch(section)"
                                                    class="form-control bg-white disabled:opacity-60">
                                                <option value="" x-text="batchesOf(section).length ? 'Bukan dari batch jahit' : 'Tidak ada batch terbuka'"></option>
                                                <template x-for="batch in batchesOf(section)" :key="batch.id">
                                                    <option :value="batch.id" :selected="String(batch.id) === String(section.sewing_batch_id)" x-text="`${batch.code} · ${batch.label}`"></option>
                                                </template>
                                            </select>
                                        </div>
                                    </div>
                                    <template x-if="batchOf(section)">
                                        <div class="flex flex-wrap items-center justify-between gap-2 text-xs text-sky-900">
                                            <span x-text="`Diberikan ke penjahit ${batchOf(section).sent_at ?? '-'} · sisa ${batchOf(section).items.reduce((sum, item) => sum + item.quantity, 0)} pcs`"></span>
                                            <button type="button" x-on:click="fillFromBatch(section)" class="font-medium underline underline-offset-2">Isi sisa batch</button>
                                        </div>
                                    </template>
                                </div>

                                <div class="divide-y divide-ink-50">
                                    <template x-for="row in rowsOf(section)" :key="row.key">
{!! $rowBody !!}
                                    </template>
                                </div>

                                <div class="px-5 pb-4 sm:px-6">
                                    <button type="button" x-on:click="addRowTo(section)" class="inline-flex items-center gap-1.5 text-xs font-medium text-ink-600 hover:text-ink-950">
                                        <x-icon name="plus" class="h-3.5 w-3.5" /> Tambah barang ke kiriman ini
                                    </button>
                                </div>
                            </div>
                        </template>

                        <div class="px-5 py-4 sm:px-6">
                            <x-ui.button type="button" variant="secondary" size="sm" icon="plus" x-on:click="addSection()" class="w-full sm:w-auto">
                                Tambah kiriman (pemasok / batch lain)
                            </x-ui.button>
                        </div>
                    </div>
                </template>
            @endif
        </div>

        @if ($checkStock)
            <template x-if="hasStockProblem">
                <div class="flex items-start gap-2.5 border-t border-red-100 bg-red-50 px-5 py-3.5 text-sm text-red-700 sm:px-6">
                    <x-icon name="warning" class="mt-0.5 h-4 w-4 shrink-0" />
                    <span>Ada baris yang melebihi stok tersedia. Dokumen tetap bisa disimpan sebagai draft, tetapi tidak dapat diproses.</span>
                </div>
            </template>
        @endif
    @endif
</div>
