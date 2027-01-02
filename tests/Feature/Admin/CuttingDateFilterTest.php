<?php

namespace Tests\Feature\Admin;

use App\Models\FabricCutting;
use App\Models\FabricOpname;
use App\Models\Product;
use App\Models\SewingBatch;
use App\Models\Supplier;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * Saringan rentang tanggal di Cutting, Hasil Potong, WIP Jahit, dan Opname
 * Kain. Tanpa tanggal berarti semua tanggal: pekerjaan lama yang masih
 * terbuka tidak boleh tersembunyi.
 */
class CuttingDateFilterTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;

    protected Supplier $sri;

    protected Product $product;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-06-20 09:00'));
        $this->seed(RolePermissionSeeder::class);
        $this->admin = User::where('email', 'admin@cheery.test')->firstOrFail();
        $this->sri = Supplier::create(['code' => 'SUP-1', 'name' => 'Penjahit Sri', 'is_active' => true, 'is_tailor' => true]);
        $this->product = Product::create(['sku' => 'GMS-S', 'name' => 'Gamis S', 'unit' => 'pcs', 'min_stock' => 0]);
    }

    protected function batch(string $code, ?Supplier $supplier, string $date, ?string $sentAt = null): SewingBatch
    {
        $batch = SewingBatch::create([
            'code' => $code,
            'supplier_id' => $supplier?->id,
            'date' => $date,
            'sent_at' => $sentAt,
            'user_id' => $this->admin->id,
        ]);
        $batch->items()->create(['product_id' => $this->product->id, 'quantity' => 10]);

        return $batch;
    }

    public function test_cutting_list_filters_by_start_date_and_defaults_to_all(): void
    {
        $old = FabricCutting::create(['code' => 'CT-OLD', 'product_id' => $this->product->id, 'status' => FabricCutting::STATUS_CUTTING, 'user_id' => $this->admin->id]);
        $old->forceFill(['created_at' => '2026-06-01 10:00'])->save();
        FabricCutting::create(['code' => 'CT-NEW', 'product_id' => $this->product->id, 'status' => FabricCutting::STATUS_CUTTING, 'user_id' => $this->admin->id]);

        $this->actingAs($this->admin)->get(route('admin.fabric-cuttings.index'))
            ->assertOk()->assertSee('CT-OLD')->assertSee('CT-NEW');

        $this->actingAs($this->admin)->get(route('admin.fabric-cuttings.index', ['from' => '2026-06-15', 'to' => '2026-06-20']))
            ->assertOk()->assertDontSee('CT-OLD')->assertSee('CT-NEW');

        $this->actingAs($this->admin)->get(route('admin.fabric-cuttings.index', ['from' => '2026-05-01', 'to' => '2026-05-31']))
            ->assertOk()->assertSee('Lihat semua tanggal');
    }

    public function test_warehouse_batches_filter_by_cut_date(): void
    {
        $this->batch('JHT-A', null, '2026-06-02');
        $this->batch('JHT-B', null, '2026-06-18');

        $this->actingAs($this->admin)->get(route('admin.fabric-cuttings.index', ['lihat' => 'gudang', 'from' => '2026-06-10', 'to' => '2026-06-20']))
            ->assertOk()->assertDontSee('JHT-A')->assertSee('JHT-B');
    }

    public function test_tailor_batches_filter_by_sent_date_with_cut_date_fallback(): void
    {
        $this->batch('JHT-C', $this->sri, '2026-06-01', '2026-06-16'); // dipotong lama, dikirim dalam rentang
        $this->batch('JHT-D', $this->sri, '2026-06-17', null);          // tanpa tanggal kirim: pakai tanggal potong
        $this->batch('JHT-E', $this->sri, '2026-06-01', '2026-06-02'); // di luar rentang

        $this->actingAs($this->admin)->get(route('admin.fabric-cuttings.index', ['lihat' => 'jahit', 'from' => '2026-06-15', 'to' => '2026-06-20']))
            ->assertOk()->assertSee('JHT-C')->assertSee('JHT-D')->assertDontSee('JHT-E');

        $this->actingAs($this->admin)->get(route('admin.fabric-cuttings.index', ['lihat' => 'jahit']))
            ->assertOk()->assertSee('JHT-E');
    }

    public function test_fabric_opname_list_filters_by_date(): void
    {
        FabricOpname::create(['code' => 'OPK-OLD', 'date' => '2026-05-10', 'status' => FabricOpname::STATUS_DRAFT, 'user_id' => $this->admin->id]);
        FabricOpname::create(['code' => 'OPK-NEW', 'date' => '2026-06-19', 'status' => FabricOpname::STATUS_DRAFT, 'user_id' => $this->admin->id]);

        $this->actingAs($this->admin)->get(route('admin.fabric-opnames.index'))
            ->assertOk()->assertSee('OPK-OLD')->assertSee('OPK-NEW');

        $this->actingAs($this->admin)->get(route('admin.fabric-opnames.index', ['from' => '2026-06-01', 'to' => '2026-06-20']))
            ->assertOk()->assertDontSee('OPK-OLD')->assertSee('OPK-NEW');
    }
}
