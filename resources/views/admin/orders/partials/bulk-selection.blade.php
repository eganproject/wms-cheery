{{--
    Pesanan yang dipilih untuk aksi massal: daftar id (bisa dari beberapa
    halaman), atau "seluruh hasil saringan" — saringannya ikut terkirim dan
    server menyaring ulang. Saringan juga membawa daftar kembali ke tampilan
    yang sama setelah selesai.
--}}
<template x-if="! allFiltered">
    <div class="hidden">
        <template x-for="id in selected" :key="id">
            <input type="hidden" name="ids[]" :value="id">
        </template>
    </div>
</template>
<input type="hidden" name="scope" :value="allFiltered ? 'filtered' : 'selected'">
@foreach ($filters as $key => $value)
    <input type="hidden" name="{{ $key }}" value="{{ $value }}">
@endforeach
