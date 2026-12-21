<?php

namespace Tests\Feature\Admin;

use App\Models\Inbound;
use App\Models\SewingBatch;
use App\Models\Supplier;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** List Penerimaan Barang: kode jahit tampil dan bisa dicari. */
class InboundSewingCodeTest extends TestCase
{
    use RefreshDatabase;

    public function test_list_shows_and_searches_sewing_batch_code(): void
    {
        $this->seed(RolePermissionSeeder::class);
        $admin = User::where('email', 'admin@cheery.test')->firstOrFail();
        $sri = Supplier::create(['code' => 'SUP-1', 'name' => 'Penjahit Sri', 'is_active' => true, 'is_tailor' => true]);

        $batch = SewingBatch::create([
            'code' => 'JHT-202612-0042',
            'supplier_id' => $sri->id,
            'date' => now(),
            'sent_at' => now(),
            'user_id' => $admin->id,
        ]);

        $fromTailor = Inbound::create(['code' => 'IN-202612-0001', 'date' => now(), 'status' => Inbound::STATUS_DRAFT, 'supplier_id' => $sri->id, 'sewing_batch_id' => $batch->id]);
        $other = Inbound::create(['code' => 'IN-202612-0002', 'date' => now(), 'status' => Inbound::STATUS_DRAFT]);

        $this->actingAs($admin)->get(route('admin.inbounds.index'))
            ->assertOk()
            ->assertSee('Kode Jahit')
            ->assertSee('JHT-202612-0042');

        $this->actingAs($admin)->get(route('admin.inbounds.index', ['search' => '0042']))
            ->assertOk()
            ->assertSee($fromTailor->code)
            ->assertDontSee($other->code);

        $this->actingAs($admin)->get(route('admin.inbounds.export', ['search' => 'JHT-202612-0042']))->assertOk();
    }
}
