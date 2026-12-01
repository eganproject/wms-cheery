<?php

namespace Tests\Feature\Admin;

use App\Models\Product;
use App\Models\ProductGroup;
use App\Models\SewingBatch;
use App\Models\Supplier;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/** WIP Jahit > Ringkasan per Barang: pcs dalam proses per SKU. */
class WipSummaryTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;

    protected Supplier $sri;

    protected Supplier $budi;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-06-20 09:00'));
        $this->seed(RolePermissionSeeder::class);
        $this->admin = User::where('email', 'admin@cheery.test')->firstOrFail();
        $this->sri = Supplier::create(['code' => 'SUP-1', 'name' => 'Penjahit Sri', 'is_active' => true, 'is_tailor' => true]);
        $this->budi = Supplier::create(['code' => 'SUP-2', 'name' => 'Penjahit Budi', 'is_active' => true, 'is_tailor' => true]);
    }

    protected function batch(?Supplier $supplier, array $items, string $sent = '2026-06-12', bool $closed = false): SewingBatch
    {
        $batch = SewingBatch::create([
            'code' => SewingBatch::nextCode(),
            'supplier_id' => $supplier?->id,
            'date' => '2026-06-10',
            'sent_at' => $supplier ? $sent : null,
            'closed_at' => $closed ? now() : null,
            'close_reason' => $closed ? 'selisih' : null,
            'user_id' => $this->admin->id,
        ]);

        foreach ($items as $sku => $quantity) {
            $batch->items()->create(['product_id' => Product::where('sku', $sku)->value('id'), 'quantity' => $quantity]);
        }

        return $batch;
    }

    public function test_summary_groups_pieces_per_product_and_position(): void
    {
        $group = ProductGroup::create(['name' => 'Gamis Salma']);
        foreach (['GMS-S', 'GMS-M'] as $sku) {
            Product::create(['sku' => $sku, 'name' => 'Gamis Salma '.$sku, 'unit' => 'pcs', 'min_stock' => 0, 'product_group_id' => $group->id]);
        }
        Product::create(['sku' => 'KMJ-L', 'name' => 'Kemeja L', 'unit' => 'pcs', 'min_stock' => 0]);

        $this->batch($this->sri, ['GMS-S' => 10, 'GMS-M' => 5], '2026-06-01');
        $this->batch($this->budi, ['GMS-S' => 4], '2026-06-15');
        $this->batch(null, ['GMS-M' => 6]);
        $this->batch($this->sri, ['KMJ-L' => 3]);
        $this->batch($this->sri, ['KMJ-L' => 99], '2026-06-01', closed: true);

        $response = $this->actingAs($this->admin)
            ->get(route('admin.fabric-cuttings.index', ['lihat' => 'jahit', 'tampil' => 'barang']))
            ->assertOk()
            ->assertSee('Ringkasan per Barang')
            ->assertSee('Gamis Salma')
            ->assertSee('Penjahit Sri 10');

        $wip = $response->viewData('wip');
        $this->assertEquals(['total' => 28, 'warehouse' => 6, 'tailor' => 22], array_intersect_key($wip->totals, array_flip(['total', 'warehouse', 'tailor'])));

        $gamis = $wip->groups->firstWhere('name', 'Gamis Salma');
        $this->assertSame(25, $gamis['total']);
        $s = $gamis['rows']->first(fn ($row) => $row['product']->sku === 'GMS-S');
        $this->assertSame(14, $s['tailor']);
        $this->assertSame(['Penjahit Sri' => 10, 'Penjahit Budi' => 4], $s['tailors']);
        $this->assertSame('2026-06-01', $s['oldest']->format('Y-m-d'));
        $this->assertSame(19, $s['age']);
        $m = $gamis['rows']->first(fn ($row) => $row['product']->sku === 'GMS-M');
        $this->assertSame(['warehouse' => 6, 'tailor' => 5], ['warehouse' => $m['warehouse'], 'tailor' => $m['tailor']]);

        // Saring penjahit: hanya pcs di penjahit itu.
        $budi = $this->actingAs($this->admin)
            ->get(route('admin.fabric-cuttings.index', ['lihat' => 'jahit', 'tampil' => 'barang', 'supplier_id' => $this->budi->id]))
            ->viewData('wip');
        $this->assertSame(4, $budi->totals['total']);

        // Cari SKU.
        $kmj = $this->actingAs($this->admin)
            ->get(route('admin.fabric-cuttings.index', ['lihat' => 'jahit', 'tampil' => 'barang', 'search' => 'kmj']))
            ->viewData('wip');
        $this->assertSame(3, $kmj->totals['total']);

        $excel = $this->actingAs($this->admin)->get(route('admin.fabric-cuttings.wip-export'))->assertOk();
        $this->assertStringContainsString('ringkasan-wip-per-barang-2026-06-20.xlsx', $excel->headers->get('content-disposition'));

        // Tampilan per batch tetap seperti biasa.
        $this->actingAs($this->admin)->get(route('admin.fabric-cuttings.index', ['lihat' => 'jahit']))->assertOk()->assertSee('Per Batch');
    }
}
