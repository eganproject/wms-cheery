<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Kain Reject & Hilang.
 *
 * Kain cacat (reject) dan kain hilang dicatat terpisah dari pemakaian
 * normal dan dari koreksi ukur ulang:
 *
 *   - ditemukan di gudang: sisa roll berkurang (mutasi "reject"/"lost").
 *   - ditemukan di cutting: kainnya sudah keluar dari roll, jadi stok tidak
 *     berubah; catatan ini memisahkan kain reject dari kain terpakai.
 *
 * Kain reject bisa diklaim ke pemasok kain dan statusnya dipantau.
 * Semua tambahan; data lama tidak berubah.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('fabric_losses', function (Blueprint $table) {
            $table->id();
            $table->string('code', 30)->unique();
            // reject | lost
            $table->string('type', 10);
            $table->string('reason', 30)->nullable();
            // gudang | cutting | opname
            $table->string('stage', 10);
            $table->foreignId('fabric_id')->constrained()->restrictOnDelete();
            $table->foreignId('fabric_roll_id')->constrained()->restrictOnDelete();
            $table->foreignId('fabric_cutting_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('fabric_movement_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('supplier_id')->nullable()->constrained()->nullOnDelete();
            $table->decimal('quantity', 12, 2);
            $table->date('date');
            $table->string('note')->nullable();
            $table->string('image_path')->nullable();
            // null = tidak diklaim; diajukan | diganti | dipotong | ditolak
            $table->string('claim_status', 20)->nullable();
            $table->string('claim_note')->nullable();
            $table->timestamp('claim_updated_at')->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('cancelled_at')->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['date', 'type']);
            $table->index(['fabric_cutting_id', 'cancelled_at']);
        });

        $now = now();
        DB::table('permissions')->updateOrInsert(
            ['slug' => 'fabrics.loss'],
            ['name' => 'Mencatat kain reject/hilang & status klaim ke pemasok', 'group' => 'Stok Kain', 'updated_at' => $now, 'created_at' => $now],
        );

        $permissionId = DB::table('permissions')->where('slug', 'fabrics.loss')->value('id');
        $roleIds = DB::table('roles')->where(fn ($query) => $query->where('is_super_admin', true)->orWhere('slug', 'admin'))->pluck('id');

        foreach ($roleIds as $roleId) {
            DB::table('permission_role')->updateOrInsert(['role_id' => $roleId, 'permission_id' => $permissionId]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('fabric_losses');

        $id = DB::table('permissions')->where('slug', 'fabrics.loss')->value('id');
        if ($id) {
            DB::table('permission_role')->where('permission_id', $id)->delete();
            DB::table('permissions')->where('id', $id)->delete();
        }
    }
};
