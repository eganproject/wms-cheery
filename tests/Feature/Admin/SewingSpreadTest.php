<?php

namespace Tests\Feature\Admin;

use App\Models\Inbound;
use App\Models\Product;
use App\Models\SewingBatch;
use App\Models\Supplier;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/** Cutting & Jahit > Sebaran: hasil jahit ke mana, sudah / belum masuk penerimaan. */
class SewingSpreadTest extends TestCase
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
        foreach (['GMS-S', 'GMS-M', 'KMJ-L'] as $sku) {
            Product::create(['sku' => $sku, 'name' => 'Barang '.$sku, 'unit' => 'pcs', 'min_stock' => 0]);
        }
    }

    protected function batch(?Supplier $supplier, array $items, ?string $closeReason = null): SewingBatch
    {
        $batch = SewingBatch::create([
            'code' => SewingBatch::nextCode(),
            'supplier_id' => $supplier?->id,
            'date' => '2026-06-10',
            'sent_at' => $supplier ? '2026-06-11' : null,
            'closed_at' => $closeReason ? now() : null,
            'close_reason' => $closeReason,
            'user_id' => $this->admin->id,
        ]);

        foreach ($items as $sku => $quantity) {
            $batch->items()->create(['product_id' => Product::where('sku', $sku)->value('id'), 'quantity' => $quantity]);
        }

        return $batch;
    }

    protected function receive(SewingBatch $batch, array $items, bool $posted = true): Inbound
    {
        static $n = 0;
        $inbound = Inbound::create([
            'code' => 'IN-202606-'.str_pad((string) ++$n, 4, '0', STR_PAD_LEFT),
            'date' => '2026-06-15',
            'status' => $posted ? Inbound::STATUS_POSTED : Inbound::STATUS_DRAFT,
            'supplier_id' => $batch->supplier_id,
            'sewing_batch_id' => $batch->id,
        ]);

        foreach ($items as $sku => $quantity) {
            $inbound->items()->create(['product_id' => Product::where('sku', $sku)->value('id'), 'quantity' => $quantity]);
        }

        return $inbound;
    }

    public function test_spread_balances_received_open_and_closed_pieces(): void
    {
        $partial = $this->batch($this->sri, ['GMS-S' => 10, 'GMS-M' => 5]);
        $this->receive($partial, ['GMS-S' => 6]);
        $this->receive($partial, ['GMS-M' => 5], posted: false);

        $closedEmpty = $this->batch($this->budi, ['GMS-S' => 8], 'penjahit kabur');
        $this->batch(null, ['GMS-M' => 4]);
        $over = $this->batch($this->sri, ['KMJ-L' => 3]);
        $this->receive($over, ['KMJ-L' => 5, 'GMS-S' => 2]);

        $response = $this->actingAs($this->admin)
            ->get(route('admin.fabric-cuttings.index', ['lihat' => 'sebaran']))
            ->assertOk()
            ->assertSee('Sebaran')
            ->assertSee('Penjahit Sri')
            ->assertSee('Gudang');

        $spread = $response->viewData('spread');
        $t = $spread->totals;
        $this->assertSame(30, $t['cut']);
        $this->assertSame(9, $t['received']);       // 6 GMS-S + 3 KMJ-L (dibatasi sebanyak yang dikirim)
        $this->assertSame(4, $t['warehouse']);
        $this->assertSame(9, $t['tailor']);         // 4 GMS-S + 5 GMS-M di Sri
        $this->assertSame(8, $t['closed_short']);   // batch Budi ditutup tanpa penerimaan
        $this->assertSame($t['cut'], $t['received'] + $t['warehouse'] + $t['tailor'] + $t['closed_short']);
        $this->assertSame(2, $t['over']);
        $this->assertSame(2, $t['outside']);
        $this->assertSame(5, $t['pending']);
        $this->assertSame(3, $t['flagged']);        // partial (draft), closedEmpty, over

        $gmsS = $spread->products->first(fn ($row) => $row['product']->sku === 'GMS-S');
        $this->assertSame(['sent' => 10, 'received' => 6, 'open' => 4, 'closed_short' => 0], $gmsS['spread']['Penjahit Sri']);
        $this->assertSame(['sent' => 8, 'received' => 0, 'open' => 0, 'closed_short' => 8], $gmsS['spread']['Penjahit Budi']);

        $closedRow = $spread->batches->first(fn ($row) => $row['batch']->is($closedEmpty));
        $this->assertSame('Ditutup', $closedRow['status']);
        $this->assertStringContainsString('Ditutup tanpa penerimaan', $closedRow['flags'][0]);
    }

    public function test_batch_view_filters_flagged_batches_and_lists_receipts(): void
    {
        $done = $this->batch($this->sri, ['GMS-S' => 4]);
        $inbound = $this->receive($done, ['GMS-S' => 4]);
        $closed = $this->batch($this->budi, ['GMS-M' => 7], 'selisih');

        $this->actingAs($this->admin)
            ->get(route('admin.fabric-cuttings.index', ['lihat' => 'sebaran', 'tampil' => 'batch']))
            ->assertOk()
            ->assertSee($done->code)
            ->assertSee($inbound->code)
            ->assertSee('Selesai');

        $this->actingAs($this->admin)
            ->get(route('admin.fabric-cuttings.index', ['lihat' => 'sebaran', 'tampil' => 'batch', 'kondisi' => 'cek']))
            ->assertOk()
            ->assertSee($closed->code)
            ->assertSee('Alasan: selisih')
            ->assertDontSee($done->code);

        $this->actingAs($this->admin)
            ->get(route('admin.fabric-cuttings.index', ['lihat' => 'sebaran', 'search' => $inbound->code, 'tampil' => 'batch']))
            ->assertOk()
            ->assertSee($done->code)
            ->assertDontSee($closed->code);

        $this->actingAs($this->admin)
            ->get(route('admin.fabric-cuttings.spread-export', ['supplier_id' => $this->sri->id]))
            ->assertOk();
    }

    public function test_long_spread_list_is_folded(): void
    {
        foreach (range(1, 4) as $i) {
            $tailor = Supplier::create(['code' => 'SUP-X'.$i, 'name' => 'Penjahit Ke'.$i, 'is_active' => true, 'is_tailor' => true]);
            $this->batch($tailor, ['GMS-S' => $i]);
        }

        $this->actingAs($this->admin)
            ->get(route('admin.fabric-cuttings.index', ['lihat' => 'sebaran']))
            ->assertOk()
            ->assertSee('+2 lainnya')
            ->assertSee('Penjahit Ke1');
    }

    public function test_product_detail_page_lists_all_places_and_batches(): void
    {
        $batches = [];
        foreach (range(1, 4) as $i) {
            $tailor = Supplier::create(['code' => 'SUP-D'.$i, 'name' => 'Penjahit Detail'.$i, 'is_active' => true, 'is_tailor' => true]);
            $batches[] = $this->batch($tailor, ['GMS-S' => 10, 'KMJ-L' => 2]);
        }
        $inbound = $this->receive($batches[0], ['GMS-S' => 7, 'KMJ-L' => 2]);
        $product = Product::where('sku', 'GMS-S')->first();

        $response = $this->actingAs($this->admin)
            ->get(route('admin.fabric-cuttings.spread-show', $product))
            ->assertOk()
            ->assertSee('Sebaran GMS-S')
            ->assertSee('Penjahit Detail4')
            ->assertSee($batches[3]->code)
            ->assertSee($inbound->code)
            ->assertSee('Kurang 3');

        $this->receive($batches[1], ['GMS-S' => 12]);
        $this->actingAs($this->admin)
            ->get(route('admin.fabric-cuttings.spread-show', $product))
            ->assertSee('Lebih 2');

        $this->assertSame(40, $response->viewData('row')['cut']);
        $this->assertSame(7, $response->viewData('row')['received']);

        $this->actingAs($this->admin)
            ->get(route('admin.fabric-cuttings.index', ['lihat' => 'sebaran']))
            ->assertSee(route('admin.fabric-cuttings.spread-show', $product), false);
    }
}
