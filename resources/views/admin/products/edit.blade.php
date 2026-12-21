<x-app-layout title="Ubah Barang">
    <x-ui.page-header :title="$product->name"
                      :subtitle="$product->isBundle()
                          ? 'Perbarui identitas paket dan susunan barang di dalamnya.'
                          : 'Perbarui identitas, klasifikasi, dan batas stok barang.'"
                      :back="route('admin.products.index')">
        <x-slot name="actions">
            @if (auth()->user()?->isSuperAdmin() && ! $product->isBundle())
                @include('admin.products.partials.stock-edit-button', [
                    'product' => $product,
                    'held' => (int) (\App\Models\Product::unitsHeldInPackages([$product->id])[$product->id] ?? 0),
                    'style' => 'button',
                ])
            @endif
            <x-ui.button :href="route('admin.products.show', $product)" variant="secondary" icon="document">
                {{ $product->isBundle() ? 'Detail Paket' : 'Kartu Stok' }}
            </x-ui.button>
        </x-slot>
    </x-ui.page-header>

    @include('admin.products.partials.form', ['product' => $product, 'catalog' => $catalog])

    @include('admin.products.partials.stock-edit-dialog')
</x-app-layout>
