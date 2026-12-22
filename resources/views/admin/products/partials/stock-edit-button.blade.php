{{--
    Tombol pembuka dialog Edit Stok. Hanya untuk Super Admin dan barang
    tunggal: paket bundling tidak punya saldo sendiri.

    $held = unit yang sudah dikemas di QC Kemas tetapi belum diserahkan.
    $style = 'icon' (kolom Aksi) atau 'button'.
--}}
@if (auth()->user()?->isSuperAdmin() && ! $product->isBundle())
    @php
        $payload = [
            'id' => $product->id,
            'name' => $product->name,
            'sku' => $product->sku,
            'unit' => $product->unit,
            'stock' => (int) $product->stock,
            'damaged' => (int) $product->damaged_stock,
            'held' => (int) ($held ?? 0),
            'url' => route('admin.products.stock.update', $product),
        ];
    @endphp
    @if (($style ?? 'icon') === 'icon')
        <button type="button" title="Edit stok" x-on:click="$dispatch('edit-stock', @js($payload))"
                class="inline-flex h-9 w-9 items-center justify-center rounded-lg text-ink-400 transition hover:bg-ink-100 hover:text-ink-950">
            <x-icon name="sliders" class="h-4 w-4" />
            <span class="sr-only">Edit stok {{ $product->name }}</span>
        </button>
    @else
        <button type="button" x-on:click="$dispatch('edit-stock', @js($payload))"
                class="btn {{ ($variant ?? 'secondary') === 'primary' ? 'btn-primary' : 'btn-default' }} {{ $class ?? '' }}">
            <x-icon name="sliders" class="h-3.5 w-3.5" />
            Edit Stok
        </button>
    @endif
@endif
