<?php

namespace Tests\Feature\Admin;

use App\Models\Inbound;
use App\Models\InboundItem;
use App\Models\Product;
use App\Models\SewingBatch;
use App\Models\Supplier;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Sinkron WIP Jahit: batch tampak belum selesai padahal barangnya sudah
 * diterima, karena baris penerimaan tidak menunjuk batch yang benar.
 */
class SewingBatchSyncTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;

    protected Supplier $galang;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->admin = User::where('email', 'admin@cheery.test')->firstOrFail();
        $this->galang = Supplier::create(['code' => 'SUP-1', 'name' => 'galang', 'is_active' => true, 'is_tailor' => true]);

        foreach (['HNM-JMB-1', 'HNM-JMB-5', 'HNM-STD-5'] as $sku) {
            Product::create(['sku' => $sku, 'name' => 'Hanum '.$sku, 'unit' => 'pcs', 'min_stock' => 0]);
        }
    }

    protected function product(string $sku): int
    {
        return Product::where('sku', $sku)->value('id');
    }

    protected function batch(array $items, int $daysAgo = 10): SewingBatch
    {
        $batch = SewingBatch::create([
            'code' => SewingBatch::nextCode(),
            'supplier_id' => $this->galang->id,
            'date' => now()->subDays($daysAgo + 1),
            'sent_at' => now()->subDays($daysAgo),
            'user_id' => $this->admin->id,
        ]);
        foreach ($items as $sku => $quantity) {
            $batch->items()->create(['product_id' => $this->product($sku), 'quantity' => $quantity]);
        }

        return $batch;
    }

    /** Penerimaan yang sudah diposting, langsung di database (data lama). */
    protected function postedInbound(array $lines): Inbound
    {
        $inbound = Inbound::create([
            'code' => Inbound::nextCode(),
            'date' => now()->subDay(),
            'status' => Inbound::STATUS_POSTED,
            'user_id' => $this->admin->id,
        ]);
        foreach ($lines as [$sku, $quantity, $batchId]) {
            InboundItem::create([
                'inbound_id' => $inbound->id,
                'product_id' => $this->product($sku),
                'supplier_id' => $this->galang->id,
                'sewing_batch_id' => $batchId,
                'quantity' => $quantity,
                'damaged_quantity' => 0,
            ]);
        }

        return $inbound;
    }

    public function test_unlinked_and_surplus_lines_are_relinked_without_changing_totals(): void
    {
        $a = $this->batch(['HNM-JMB-1' => 10], 12);
        $b = $this->batch(['HNM-JMB-1' => 5, 'HNM-JMB-5' => 4], 10);

        // 15 pcs JMB-1 semua ditautkan ke batch A (kelebihan 5 milik B),
        // dan JMB-5 diterima tanpa memilih batch.
        $inbound = $this->postedInbound([
            ['HNM-JMB-1', 15, $a->id],
            ['HNM-JMB-5', 4, null],
        ]);

        $this->assertSame(9, $b->outstanding()->sum());

        $this->actingAs($this->admin)->get(route('admin.sewing-batches.sync'))
            ->assertOk()->assertSee($inbound->code)->assertSee('tanpa batch')->assertSee('lebih dari jumlah di batch');

        $this->actingAs($this->admin)->post(route('admin.sewing-batches.sync.apply'))
            ->assertRedirect()->assertSessionHas('success');

        $this->assertSame(0, $a->fresh()->outstanding()->sum());
        $this->assertSame(0, $b->fresh()->outstanding()->sum());
        $this->assertSame(19, (int) InboundItem::where('inbound_id', $inbound->id)->sum('quantity'), 'Total penerimaan tidak berubah.');
        $this->assertNull($inbound->fresh()->sewing_batch_id, 'Header kosong karena barisnya kini campuran.');

        // Sekali lagi: tidak ada yang perlu diubah.
        $this->assertSame([], app(\App\Support\SewingBatchSync::class)->plan()['moves']);
    }

    public function test_different_variant_can_be_matched_or_closed(): void
    {
        // Kasus JHT-202612-0777: batch Jumbo, penerimaan Standar.
        $batch = $this->batch(['HNM-JMB-5' => 25]);
        $other = $this->batch(['HNM-JMB-5' => 3]);
        $this->postedInbound([['HNM-STD-5', 25, $batch->id]]);
        $this->postedInbound([['HNM-STD-5', 3, $other->id]]);

        $plan = app(\App\Support\SewingBatchSync::class)->plan();
        $this->assertSame([], $plan['moves']);
        $this->assertCount(2, $plan['mismatched']);

        $this->actingAs($this->admin)->get(route('admin.fabric-cuttings.index', ['lihat' => 'jahit']))
            ->assertOk()->assertSee('Sinkronkan WIP Jahit');

        $this->actingAs($this->admin)->post(route('admin.sewing-batches.sync.apply'), [
            'mismatch' => [$batch->id => 'match', $other->id => 'close'],
        ])->assertSessionHas('success');

        $batch->refresh()->load('items');
        $this->assertSame([$this->product('HNM-STD-5')], $batch->items->pluck('product_id')->all());
        $this->assertSame(0, $batch->outstanding()->sum());
        $this->assertNull($batch->closed_at);
        $this->assertNotNull($other->fresh()->closed_at);
        $this->assertStringContainsString('beda varian', $other->fresh()->close_reason);
    }

    public function test_inbound_rejects_a_variant_that_is_not_in_the_batch(): void
    {
        $batch = $this->batch(['HNM-JMB-5' => 25]);

        $this->actingAs($this->admin)->post(route('admin.inbounds.store'), [
            'date' => now()->toDateString(),
            'supplier_id' => $this->galang->id,
            'sewing_batch_id' => $batch->id,
            'items' => [['product_id' => $this->product('HNM-STD-5'), 'quantity' => 25]],
        ])->assertSessionHasErrors('items');

        $this->assertSame(0, Inbound::count());

        $this->actingAs($this->admin)->post(route('admin.inbounds.store'), [
            'date' => now()->toDateString(),
            'supplier_id' => $this->galang->id,
            'sewing_batch_id' => $batch->id,
            'items' => [['product_id' => $this->product('HNM-JMB-5'), 'quantity' => 25]],
        ])->assertSessionHasNoErrors();
    }

    public function test_command_is_dry_run_by_default(): void
    {
        $batch = $this->batch(['HNM-JMB-5' => 4]);
        $this->postedInbound([['HNM-JMB-5', 4, null]]);

        $this->artisan('wip-jahit:sinkron')->assertSuccessful();
        $this->assertSame(4, $batch->outstanding()->sum());

        $this->artisan('wip-jahit:sinkron', ['--apply' => true])->assertSuccessful();
        $this->assertSame(0, $batch->fresh()->outstanding()->sum());
    }
}
