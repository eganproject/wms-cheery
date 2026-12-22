{{--
    Isian catatan kain reject/hilang. Dipakai di halaman Catat Reject/Hilang
    (kain di gudang) dan di halaman cutting (kain di cutting).
    $max  = jumlah maksimal yang bisa dicatat (sisa roll / kain di cutting)
    $unit = singkatan satuan kain
--}}
@php
    use App\Models\FabricLoss;
    $compact = $compact ?? false;
@endphp

<div class="space-y-4" x-data="{ type: @js(old('type', FabricLoss::TYPE_REJECT)), reasons: @js(FabricLoss::REASONS), all: @js((bool) old('all')) }">
    <div class="grid grid-cols-2 gap-1 rounded-xl bg-control p-1">
        @foreach (FabricLoss::TYPES as $value => $label)
            <label class="cursor-pointer rounded-lg px-3 py-2 text-center text-sm font-semibold"
                   :class="type === '{{ $value }}' ? 'bg-white text-ink-950 shadow-sm' : 'text-ink-500'">
                <input type="radio" name="type" value="{{ $value }}" x-model="type" class="sr-only"> {{ $label }}
            </label>
        @endforeach
    </div>
    <x-input-error :messages="$errors->get('type')" />

    <x-ui.field label="Alasan" for="reason{{ $suffix ?? '' }}" :error="$errors->get('reason')" required>
        <select id="reason{{ $suffix ?? '' }}" name="reason" class="form-control h-10" required>
            <option value="">Pilih alasan…</option>
            <template x-for="(label, value) in reasons[type]" :key="type + value">
                <option :value="value" x-text="label" :selected="value === @js(old('reason'))"></option>
            </template>
        </select>
    </x-ui.field>

    <x-ui.field label="Jumlah kain" for="quantity{{ $suffix ?? '' }}" :error="$errors->get('quantity')"
                :hint="'Maksimal '.\App\Models\Fabric::formatQuantity($max, $unit).'.'" required>
        <div class="flex items-center gap-3">
            <span class="relative flex-1">
                <input id="quantity{{ $suffix ?? '' }}" type="number" name="quantity" min="0.01" step="0.01" max="{{ $max }}" inputmode="decimal"
                       value="{{ old('quantity') }}" :disabled="all" :required="! all" placeholder="0"
                       class="form-control h-10 pr-10 text-right tabular-nums disabled:opacity-50">
                <span class="pointer-events-none absolute inset-y-0 right-3 flex items-center text-xs text-ink-400">{{ $unit }}</span>
            </span>
            <label class="flex shrink-0 items-center gap-2 text-sm text-ink-700">
                <input type="checkbox" name="all" value="1" x-model="all" class="h-3.5 w-3.5 rounded-[4px] border-ink-300 text-ink-950"> Semua
            </label>
        </div>
    </x-ui.field>

    <x-ui.field label="Tanggal ditemukan" for="date{{ $suffix ?? '' }}" :error="$errors->get('date')" required>
        <x-text-input id="date{{ $suffix ?? '' }}" name="date" type="date" :value="old('date', now()->format('Y-m-d'))" max="{{ now()->format('Y-m-d') }}" required />
    </x-ui.field>

    <x-ui.field label="Catatan" for="note{{ $suffix ?? '' }}" :error="$errors->get('note')">
        <x-text-input id="note{{ $suffix ?? '' }}" name="note" type="text" maxlength="255" :value="old('note')" placeholder="Opsional, mis. bolong di meter ke-12" />
    </x-ui.field>

    <x-ui.field label="Foto" for="image{{ $suffix ?? '' }}" :error="$errors->get('image')" hint="Opsional. JPG/PNG/WEBP, maks 4 MB. Berguna sebagai bukti klaim.">
        <input id="image{{ $suffix ?? '' }}" name="image" type="file" accept="image/jpeg,image/png,image/webp" capture="environment"
               class="block w-full text-sm text-ink-700 file:mr-3 file:rounded-lg file:border-0 file:bg-ink-100 file:px-3 file:py-1.5 file:text-sm file:text-ink-800 hover:file:bg-ink-200">
    </x-ui.field>

    <label x-show="type === '{{ FabricLoss::TYPE_REJECT }}'" class="flex items-start gap-2 text-sm text-ink-700">
        <input type="checkbox" name="claim" value="1" @checked(old('claim')) class="mt-0.5 h-3.5 w-3.5 rounded-[4px] border-ink-300 text-ink-950">
        <span>Klaim ke pemasok kain{{ ! empty($supplierName) ? ' ('.$supplierName.')' : '' }}. Statusnya bisa diperbarui nanti.</span>
    </label>
</div>
