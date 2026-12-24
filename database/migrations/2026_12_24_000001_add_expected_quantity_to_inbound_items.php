<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Jumlah yang tertulis di surat jalan pemasok, per baris penerimaan.
 *
 * Boleh kosong: dokumen lama dan kiriman tanpa surat jalan tetap sah. Bila
 * diisi, selisihnya terhadap jumlah yang diterima menjadi "kurang dari
 * pemasok" di laporan Barang Sering Selisih.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('inbound_items', function (Blueprint $table) {
            $table->unsignedInteger('expected_quantity')->nullable()->after('quantity');
        });
    }

    public function down(): void
    {
        Schema::table('inbound_items', function (Blueprint $table) {
            $table->dropColumn('expected_quantity');
        });
    }
};
