<?php

namespace Tests\Feature\Admin;

use App\Models\DamagedDisposal;
use App\Models\Fabric;
use App\Models\FabricLoss;
use App\Models\FabricRoll;
use App\Models\Inbound;
use App\Models\Product;
use App\Models\ReturnReceipt;
use App\Models\SewingBatch;
use App\Models\StockMovement;
use App\Models\Supplier;
use App\Models\User;
use App\Services\ExternalShortageService;
use App\Support\DateRange;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Jumlah di surat jalan pada Penerimaan Barang dan tab "Kurang dari Pihak
 * Luar" di Barang Sering Selisih. Semua dalam unit, tanpa harga.
 */
class ExternalShortageReportTest extends TestCase
{
    use RefreshDatabase;

    protected User $owner;

    protected Product $shirt;

    protected Product $hat;

    protected Supplier $supplier;

    protected Supplier $tailor;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->owner = User::where('email', 'admin@cheery.test')->firstOrFail();
        config(['cache.default' => 'array']);

        $this->shirt = Product::create(['sku' => 'KAOS-M', 'name' => 'Kaos Polos M', 'unit' => 'pcs', 'cost' => 50000]);
        $this->hat = Product::create(['sku' => 'TOPI-01', 'name' => 'Topi Hitam', 'unit' => 'pcs', 'cost' => 50000]);
        $this->supplier = Supplier::create(['code' => 'SUP-1', 'name' => 'CV Kain Jaya', 'is_active' => true]);
        $this->tailor = Supplier::create(['code' => 'SUP-2', 'name' => 'Penjahit Sri', 'is_active' => true, 'is_tailor' => true]);
    }

    private function range(): DateRange
    {
        return new DateRange(now()->subDays(30)->toDateString(), now()->toDateString());
    }

    private function postedInbound(array $lines, ?SewingBatch $batch = null): Inbound
    {
        $inbound = Inbound::create([
            'code' => Inbound::nextCode(), 'date' => now()->subDays(2)->toDateString(), 'reference' => 'SJ-77',
            'supplier_id' => $batch ? $batch->supplier_id : $this->supplier->id, 'sewing_batch_id' => $batch?->id,
            'status' => Inbound::STATUS_POSTED, 'user_id' => $this->owner->id,
        ]);
        foreach ($lines as [$product, $quantity, $expected]) {
            $inbound->items()->create(['product_id' => $product->id, 'quantity' => $quantity, 'expected_quantity' => $expected]);
        }

        return $inbound;
    }

    public function test_the_inbound_form_stores_the_delivery_note_quantity(): void
    {
        $this->actingAs($this->owner)->post(route('admin.inbounds.store'), [
            'date' => now()->toDateString(),
            'supplier_id' => $this->supplier->id,
            'items' => [
                ['product_id' => $this->shirt->id, 'quantity' => 8, 'expected_quantity' => 10],
                ['product_id' => $this->hat->id, 'quantity' => 5, 'expected_quantity' => ''],
            ],
        ])->assertSessionHasNoErrors();

        $inbound = Inbound::with('items')->latest('id')->firstOrFail();
        $shirt = $inbound->items->firstWhere('product_id', $this->shirt->id);
        $hat = $inbound->items->firstWhere('product_id', $this->hat->id);

        $this->assertSame(10, $shirt->expected_quantity);
        $this->assertSame(2, $shirt->shortQuantity());
        $this->assertNull($hat->expected_quantity);
        $this->assertSame(0, $hat->shortQuantity());

        $this->get(route('admin.inbounds.show', $inbound))
            ->assertOk()
            ->assertSee('Surat Jalan')
            ->assertSee('Kurang 2');
    }

    public function test_supplier_lines_only_list_shortages_against_the_delivery_note(): void
    {
        $this->postedInbound([[$this->shirt, 8, 10], [$this->hat, 5, 5]]);
        $this->postedInbound([[$this->hat, 3, null]]);

        $lines = app(ExternalShortageService::class)->supplierLines($this->range());

        $this->assertCount(1, $lines);
        $this->assertSame('KAOS-M', $lines->first()->product->sku);
        $this->assertSame(2, $lines->first()->short);

        $suppliers = app(ExternalShortageService::class)->bySupplier($lines);
        $this->assertSame('CV Kain Jaya', $suppliers->first()->name);
        $this->assertSame(2, $suppliers->first()->short);
    }

    public function test_tailor_batches_closed_short_or_partly_received(): void
    {
        $closed = SewingBatch::create([
            'code' => SewingBatch::nextCode(), 'supplier_id' => $this->tailor->id, 'date' => now()->subDays(10)->toDateString(),
            'sent_at' => now()->subDays(10)->toDateString(), 'closed_at' => now(), 'close_reason' => 'selisih', 'user_id' => $this->owner->id,
        ]);
        $closed->items()->create(['product_id' => $this->shirt->id, 'quantity' => 20]);
        $this->postedInbound([[$this->shirt, 17, null]], $closed);

        $partial = SewingBatch::create([
            'code' => SewingBatch::nextCode(), 'supplier_id' => $this->tailor->id, 'date' => now()->subDays(5)->toDateString(),
            'sent_at' => now()->subDays(5)->toDateString(), 'user_id' => $this->owner->id,
        ]);
        $partial->items()->create(['product_id' => $this->hat->id, 'quantity' => 10]);
        $this->postedInbound([[$this->hat, 6, null]], $partial);

        // Belum diterima sama sekali: masih dikerjakan, bukan kurang.
        $untouched = SewingBatch::create([
            'code' => SewingBatch::nextCode(), 'supplier_id' => $this->tailor->id, 'date' => now()->subDays(3)->toDateString(),
            'sent_at' => now()->subDays(3)->toDateString(), 'user_id' => $this->owner->id,
        ]);
        $untouched->items()->create(['product_id' => $this->hat->id, 'quantity' => 4]);

        $service = app(ExternalShortageService::class);
        $batches = $service->tailorBatches($this->range());

        $this->assertEqualsCanonicalizing([$closed->id, $partial->id], $batches->pluck('batch.id')->all());
        $this->assertSame(3, (int) $batches->sum('closed_short'));
        $this->assertSame(4, (int) $batches->sum('tailor'));

        $tailor = $service->byTailor($batches)->first();
        $this->assertSame('Penjahit Sri', $tailor->name);
        $this->assertSame(3, $tailor->closed_short);
        $this->assertSame(4, $tailor->waiting);

        $this->actingAs($this->owner)
            ->get(route('admin.reports.variance', ['tab' => 'luar', 'bagian' => 'penjahit']))
            ->assertOk()
            ->assertSee('Rekap per penjahit')
            ->assertSee($closed->code)
            ->assertSee($partial->code)
            ->assertDontSee($untouched->code);
    }

    public function test_report_collects_returns_replacements_and_fabric(): void
    {
        $receipt = ReturnReceipt::create([
            'code' => 'RET-1', 'date' => now()->subDay()->toDateString(), 'type' => ReturnReceipt::TYPE_MARKETPLACE,
            'sender' => 'Pembeli', 'marketplace' => 'TikTok', 'tracking_number' => 'JX123', 'reason' => 'Retur', 'status' => ReturnReceipt::STATUS_POSTED,
        ]);
        $receipt->items()->create(['product_id' => $this->shirt->id, 'quantity' => 3, 'good_quantity' => 1, 'damaged_quantity' => 0]);
        $receipt->items()->create(['product_id' => $this->hat->id, 'quantity' => 1, 'good_quantity' => 1, 'damaged_quantity' => 0]);

        $disposal = DamagedDisposal::create([
            'code' => 'RSK-TEST-0001', 'date' => now()->subDays(20), 'bucket' => StockMovement::BUCKET_DAMAGED,
            'action' => DamagedDisposal::ACTION_RETURN, 'supplier_id' => $this->supplier->id,
            'return_status' => DamagedDisposal::RETURN_SENT, 'shipped_at' => now()->subDays(15),
            'status' => DamagedDisposal::STATUS_POSTED,
        ]);
        $disposal->items()->create(['product_id' => $this->hat->id, 'quantity' => 5, 'replaced_quantity' => 2]);

        $fabric = Fabric::create(['sku' => 'TYB-HTM', 'name' => 'Toyobo', 'color' => 'Hitam', 'unit' => 'meter']);
        $roll = FabricRoll::create(['fabric_id' => $fabric->id, 'code' => 'ROLL-1', 'number' => 1, 'initial_quantity' => 50, 'quantity' => 47.5]);
        FabricLoss::create([
            'code' => FabricLoss::nextCode(), 'type' => FabricLoss::TYPE_REJECT, 'reason' => 'noda', 'stage' => FabricLoss::STAGE_WAREHOUSE,
            'fabric_id' => $fabric->id, 'fabric_roll_id' => $roll->id, 'supplier_id' => $this->supplier->id, 'quantity' => 2.5, 'date' => now()->subDay()->toDateString(),
            'user_id' => $this->owner->id,
        ]);
        FabricLoss::create([
            'code' => FabricLoss::nextCode(), 'type' => FabricLoss::TYPE_LOST, 'reason' => 'lainnya', 'stage' => FabricLoss::STAGE_WAREHOUSE,
            'fabric_id' => $fabric->id, 'fabric_roll_id' => $roll->id, 'quantity' => 9, 'date' => now()->subDay()->toDateString(),
            'user_id' => $this->owner->id, 'cancelled_at' => now(),
        ]);

        $report = app(ExternalShortageService::class)->report($this->range());

        $this->assertSame(2, $report['totals']['return']);
        $this->assertSame(1, $report['totals']['return_receipts']);
        $this->assertSame(3, $report['totals']['replacement']);
        $this->assertSame(1, $report['totals']['fabric']);
        $this->assertEqualsWithDelta(2.5, $report['totals']['fabric_by_unit']['m'], 0.001);

        $this->actingAs($this->owner);
        $page = fn (string $section) => $this->get(route('admin.reports.variance', ['tab' => 'luar', 'bagian' => $section]))->assertOk();
        $page('retur')->assertSee('RET-1')->assertSee('JX123')->assertDontSee('TOPI-01');
        $page('pengganti')->assertSee('RSK-TEST-0001')->assertSee('15 hari');
        $page('kain')->assertSee('Toyobo · Hitam')->assertSee('ROLL-1');
    }

    public function test_tab_renders_every_section_without_prices(): void
    {
        $this->postedInbound([[$this->shirt, 8, 10]]);
        $this->actingAs($this->owner);

        $this->get(route('admin.reports.variance', ['tab' => 'luar']))
            ->assertOk()
            ->assertSee('Kurang dari Pihak Luar')
            ->assertSee('Rekap per pemasok')
            ->assertSee('CV Kain Jaya')
            ->assertSee('KAOS-M')
            ->assertDontSee('Rp ')
            ->assertDontSee('50.000');

        foreach (['penjahit', 'retur', 'pengganti', 'kain'] as $section) {
            $this->get(route('admin.reports.variance', ['tab' => 'luar', 'bagian' => $section]))->assertOk();
        }

        $this->get(route('admin.reports.variance', ['tab' => 'luar', 'search' => 'TOPI']))
            ->assertOk()
            ->assertDontSee('CV Kain Jaya');

        $this->get(route('admin.reports.variance.export'))->assertOk()->assertDownload();
        $this->get(route('admin.reports.variance.pdf'))->assertOk()->assertDownload();
    }
}
