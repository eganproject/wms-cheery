<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Riwayat perubahan: siapa mengubah data apa, kapan, dan dari mana.
 *
 * Hanya ditambah, tidak pernah diubah atau dihapus dari aplikasi, supaya bisa
 * dipakai menelusuri selisih stok atau data yang tiba-tiba berubah.
 */
return new class extends Migration
{
    protected array $permissions = [
        'activity-logs.view' => 'Melihat riwayat perubahan data & riwayat masuk',
    ];

    public function up(): void
    {
        Schema::create('activity_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            // Nama disalin supaya catatan tetap terbaca walau akunnya dihapus.
            $table->string('user_name')->nullable();
            $table->string('event', 30);
            $table->string('subject_type', 100)->nullable();
            $table->unsignedBigInteger('subject_id')->nullable();
            $table->string('subject_label')->nullable();
            $table->string('description')->nullable();
            $table->json('changes')->nullable();
            $table->string('source', 20)->nullable();
            $table->string('ip', 45)->nullable();
            $table->timestamp('created_at')->nullable()->index();

            $table->index(['subject_type', 'subject_id']);
            $table->index(['user_id', 'created_at']);
            $table->index(['event', 'created_at']);
        });

        $now = now();
        foreach ($this->permissions as $slug => $name) {
            DB::table('permissions')->updateOrInsert(
                ['slug' => $slug],
                ['name' => $name, 'group' => 'Riwayat Perubahan', 'updated_at' => $now, 'created_at' => $now],
            );
        }

        // Hanya super admin: riwayat ini dipakai pemilik untuk memeriksa
        // pekerjaan semua orang, termasuk admin. Bisa diberikan ke role lain
        // lewat Hak Akses.
        $permissionIds = DB::table('permissions')->whereIn('slug', array_keys($this->permissions))->pluck('id');
        foreach (DB::table('roles')->where('is_super_admin', true)->pluck('id') as $roleId) {
            foreach ($permissionIds as $permissionId) {
                DB::table('permission_role')->updateOrInsert(['role_id' => $roleId, 'permission_id' => $permissionId]);
            }
        }
    }

    public function down(): void
    {
        $ids = DB::table('permissions')->whereIn('slug', array_keys($this->permissions))->pluck('id');
        DB::table('permission_role')->whereIn('permission_id', $ids)->delete();
        DB::table('permissions')->whereIn('id', $ids)->delete();

        Schema::dropIfExists('activity_logs');
    }
};
