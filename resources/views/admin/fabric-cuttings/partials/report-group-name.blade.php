{{-- Nama produk induk di Rekap; varian bisa dibuka lewat tombol jumlah varian (Alpine "open" dari tbody). --}}
<span class="block text-sm font-medium text-ink-950">{{ $group['group'] }}</span>
@if ($group['is_variant'])
    <button type="button" @click="open = ! open"
            class="mt-0.5 inline-flex items-center gap-1 whitespace-nowrap rounded-full bg-violet-50 px-2 py-px text-[11px] font-medium text-violet-700 hover:bg-violet-100">
        <span x-text="open ? 'Sembunyikan varian' : '{{ $group['variant_count'] }} varian'">{{ $group['variant_count'] }} varian</span>
        <svg class="size-3 transition" :class="open && 'rotate-180'" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path fill-rule="evenodd" d="M5.23 7.21a.75.75 0 0 1 1.06.02L10 11.06l3.71-3.83a.75.75 0 1 1 1.08 1.04l-4.25 4.39a.75.75 0 0 1-1.08 0L5.21 8.27a.75.75 0 0 1 .02-1.06Z" clip-rule="evenodd" /></svg>
    </button>
@else
    <x-ui.sku :value="$group['sku']" class="mt-0.5" />
@endif
