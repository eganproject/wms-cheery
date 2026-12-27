<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Pemasok dan batch WIP Jahit per baris penerimaan.
 *
 * Satu dokumen penerimaan kini boleh berisi barang dari beberapa pemasok
 * dan beberapa batch WIP Jahit sekaligus. Kolom di header (inbounds) tetap
 * ada dan tidak diubah: isinya pemasok/batch bila semua baris sama, atau
 * kosong bila campuran.
 *
 * Baris lama hanya disalin pemasok/batch dari header dokumennya, supaya
 * laporan cukup membaca satu tempat. Tidak ada angka atau status yang
 * berubah.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('inbound_items', function (Blueprint $table) {
            $table->foreignId('supplier_id')->nullable()->after('product_id')->constrained()->nullOnDelete();
            $table->foreignId('sewing_batch_id')->nullable()->after('supplier_id')->constrained()->nullOnDelete();
        });

        DB::table('inbound_items')->update([
            'supplier_id' => DB::raw('(SELECT inbounds.supplier_id FROM inbounds WHERE inbounds.id = inbound_items.inbound_id)'),
            'sewing_batch_id' => DB::raw('(SELECT inbounds.sewing_batch_id FROM inbounds WHERE inbounds.id = inbound_items.inbound_id)'),
        ]);
    }

    public function down(): void
    {
        Schema::table('inbound_items', function (Blueprint $table) {
            $table->dropConstrainedForeignId('sewing_batch_id');
            $table->dropConstrainedForeignId('supplier_id');
        });
    }
};
