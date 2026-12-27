<?php

namespace Tests\Feature\Admin;

use App\Models\Inbound;
use App\Models\Product;
use App\Models\SewingBatch;
use App\Models\Supplier;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Satu penerimaan barang dari banyak pemasok dan beberapa batch WIP Jahit
 * sekaligus: asal dicatat per baris, batch berkurang sesuai barisnya.
 */
class InboundMultiSourceTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;

    protected Supplier $sri;

    protected Supplier $budi;

    protected Supplier $pabrik;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->admin = User::where('email', 'admin@cheery.test')->firstOrFail();
        $this->sri = Supplier::create(['code' => 'SUP-1', 'name' => 'Penjahit Sri', 'is_active' => true, 'is_tailor' => true]);
        $this->budi = Supplier::create(['code' => 'SUP-2', 'name' => 'Penjahit Budi', 'is_active' => true, 'is_tailor' => true]);
        $this->pabrik = Supplier::create(['code' => 'SUP-3', 'name' => 'PT Kain Jadi', 'is_active' => true]);

        foreach (['GMS-HTM-S', 'GMS-HTM-M', 'KAOS-PTH'] as $sku) {
            Product::create(['sku' => $sku, 'name' => 'Barang '.$sku, 'unit' => 'pcs', 'min_stock' => 0]);
        }
    }

    protected function product(string $sku): int
    {
        return Product::where('sku', $sku)->value('id');
    }

    protected function batch(Supplier $supplier, array $items): SewingBatch
    {
        $batch = SewingBatch::create([
            'code' => SewingBatch::nextCode(),
            'supplier_id' => $supplier->id,
            'date' => now()->subDays(5),
            'sent_at' => now()->subDays(4),
            'user_id' => $this->admin->id,
        ]);

        foreach ($items as $sku => $quantity) {
            $batch->items()->create(['product_id' => $this->product($sku), 'quantity' => $quantity]);
        }

        return $batch;
    }

    public function test_one_document_receives_from_several_suppliers_and_batches(): void
    {
        $sri1 = $this->batch($this->sri, ['GMS-HTM-S' => 10, 'GMS-HTM-M' => 10]);
        $sri2 = $this->batch($this->sri, ['GMS-HTM-S' => 20]);
        $budi = $this->batch($this->budi, ['GMS-HTM-M' => 15]);

        $this->actingAs($this->admin)->post(route('admin.inbounds.store'), [
            'date' => now()->toDateString(),
            'multi_source' => 1,
            // Header diabaikan di mode banyak pemasok.
            'supplier_id' => $this->pabrik->id,
            'items' => [
                ['product_id' => $this->product('GMS-HTM-S'), 'quantity' => 8, 'supplier_id' => $this->sri->id, 'sewing_batch_id' => $sri1->id],
                ['product_id' => $this->product('GMS-HTM-M'), 'quantity' => 10, 'supplier_id' => $this->sri->id, 'sewing_batch_id' => $sri1->id],
                // Barang sama dari batch lain tetap baris terpisah.
                ['product_id' => $this->product('GMS-HTM-S'), 'quantity' => 20, 'supplier_id' => $this->sri->id, 'sewing_batch_id' => $sri2->id],
                // Batch tanpa pemasok: pemasok diambil dari penjahit batchnya.
                ['product_id' => $this->product('GMS-HTM-M'), 'quantity' => 12, 'sewing_batch_id' => $budi->id],
                ['product_id' => $this->product('KAOS-PTH'), 'quantity' => 30, 'supplier_id' => $this->pabrik->id, 'expected_quantity' => 32],
            ],
            'submit' => 1,
        ])->assertSessionHasNoErrors()->assertSessionHas('success');

        $inbound = Inbound::with('items')->sole();

        $this->assertTrue($inbound->isPosted());
        $this->assertNull($inbound->supplier_id, 'Header kosong bila pemasoknya campuran.');
        $this->assertNull($inbound->sewing_batch_id);
        $this->assertCount(5, $inbound->items);
        $this->assertTrue($inbound->isMixedSource());

        $budiLine = $inbound->items->firstWhere('sewing_batch_id', $budi->id);
        $this->assertSame($this->budi->id, $budiLine->supplier_id);

        $this->assertSame(28, Product::where('sku', 'GMS-HTM-S')->value('stock'));
        $this->assertSame(22, Product::where('sku', 'GMS-HTM-M')->value('stock'));

        $received = SewingBatch::receivedFor([$sri1->id, $sri2->id, $budi->id]);
        $this->assertSame([$this->product('GMS-HTM-S') => 8, $this->product('GMS-HTM-M') => 10], $received[$sri1->id]->all());
        $this->assertSame([$this->product('GMS-HTM-S') => 20], $received[$sri2->id]->all());
        $this->assertSame([$this->product('GMS-HTM-M') => 12], $received[$budi->id]->all());
        $this->assertSame(0, $sri2->outstanding()->sum());
        $this->assertSame(3, $budi->fresh()->outstanding()->sum());

        // Halaman detail menampilkan per asal; daftar menampilkan semua pemasok dan batch.
        $this->actingAs($this->admin)->get(route('admin.inbounds.show', $inbound))
            ->assertOk()
            ->assertSee('data-source-group', false)
            ->assertSee($sri1->code)->assertSee($sri2->code)->assertSee($budi->code)
            ->assertSee('PT Kain Jadi');

        $this->actingAs($this->admin)->get(route('admin.inbounds.index'))
            ->assertOk()
            ->assertSee('Penjahit Sri')->assertSee('+1 pemasok')
            ->assertSee($sri1->code)->assertSee('+1 batch');

        // Cari dengan nama pemasok atau kode batch dari baris mana pun.
        $this->actingAs($this->admin)->get(route('admin.inbounds.index', ['search' => 'Budi']))->assertSee($inbound->code);
        $this->actingAs($this->admin)->get(route('admin.inbounds.index', ['search' => $sri2->code]))->assertSee($inbound->code);

        // Halaman pemasok hanya menghitung unit dari pemasok itu.
        $this->actingAs($this->admin)->get(route('admin.suppliers.show', $this->pabrik))
            ->assertOk()->assertSee($inbound->code)->assertSee('30 unit');
        $this->actingAs($this->admin)->get(route('admin.suppliers.show', $this->sri))
            ->assertOk()->assertSee('38 unit');

        $this->actingAs($this->admin)->delete(route('admin.suppliers.destroy', $this->budi))->assertSessionHas('error');
        $this->actingAs($this->admin)->get(route('admin.inbounds.export'))->assertOk();
    }

    public function test_line_batch_must_belong_to_line_supplier(): void
    {
        $budi = $this->batch($this->budi, ['GMS-HTM-M' => 15]);

        $this->actingAs($this->admin)->post(route('admin.inbounds.store'), [
            'date' => now()->toDateString(),
            'multi_source' => 1,
            'items' => [
                ['product_id' => $this->product('GMS-HTM-M'), 'quantity' => 5, 'supplier_id' => $this->sri->id, 'sewing_batch_id' => $budi->id],
            ],
        ])->assertSessionHasErrors('items.0.sewing_batch_id');

        $this->assertSame(0, Inbound::count());
    }

    public function test_same_source_uniform_lines_fill_the_header(): void
    {
        $sri1 = $this->batch($this->sri, ['GMS-HTM-S' => 10]);

        $this->actingAs($this->admin)->post(route('admin.inbounds.store'), [
            'date' => now()->toDateString(),
            'multi_source' => 1,
            'items' => [
                ['product_id' => $this->product('GMS-HTM-S'), 'quantity' => 4, 'supplier_id' => $this->sri->id, 'sewing_batch_id' => $sri1->id],
                ['product_id' => $this->product('GMS-HTM-S'), 'quantity' => 3, 'supplier_id' => $this->sri->id, 'sewing_batch_id' => $sri1->id],
            ],
        ])->assertSessionHasNoErrors();

        $inbound = Inbound::with('items')->sole();
        $this->assertSame($this->sri->id, $inbound->supplier_id);
        $this->assertSame($sri1->id, $inbound->sewing_batch_id);
        $this->assertCount(1, $inbound->items, 'Barang dan asal sama digabung.');
        $this->assertSame(7, $inbound->items->first()->quantity);
    }

    public function test_single_supplier_mode_still_copies_the_header_to_every_line(): void
    {
        $sri1 = $this->batch($this->sri, ['GMS-HTM-S' => 10, 'GMS-HTM-M' => 10]);

        $this->actingAs($this->admin)->post(route('admin.inbounds.store'), [
            'date' => now()->toDateString(),
            'supplier_id' => $this->sri->id,
            'sewing_batch_id' => $sri1->id,
            'items' => [
                // Isian per baris diabaikan di mode satu pemasok.
                ['product_id' => $this->product('GMS-HTM-S'), 'quantity' => 4, 'supplier_id' => $this->budi->id],
                ['product_id' => $this->product('GMS-HTM-M'), 'quantity' => 6],
            ],
        ])->assertSessionHasNoErrors();

        $inbound = Inbound::with('items')->sole();
        $this->assertSame($this->sri->id, $inbound->supplier_id);
        $this->assertSame([$this->sri->id], $inbound->items->pluck('supplier_id')->unique()->values()->all());
        $this->assertSame([$sri1->id], $inbound->items->pluck('sewing_batch_id')->unique()->values()->all());
        $this->assertFalse($inbound->isMixedSource());

        $this->actingAs($this->admin)->post(route('admin.inbounds.store'), [
            'date' => now()->toDateString(),
            'supplier_id' => $this->budi->id,
            'sewing_batch_id' => $sri1->id,
            'items' => [['product_id' => $this->product('GMS-HTM-S'), 'quantity' => 1]],
        ])->assertSessionHasErrors('sewing_batch_id');
    }

    public function test_mixed_draft_opens_in_multi_mode_and_batch_pages_count_only_their_lines(): void
    {
        $sri1 = $this->batch($this->sri, ['GMS-HTM-S' => 10]);
        $budi = $this->batch($this->budi, ['GMS-HTM-M' => 15]);

        $this->actingAs($this->admin)->post(route('admin.inbounds.store'), [
            'date' => now()->toDateString(),
            'multi_source' => 1,
            'items' => [
                ['product_id' => $this->product('GMS-HTM-S'), 'quantity' => 9, 'sewing_batch_id' => $sri1->id],
                ['product_id' => $this->product('GMS-HTM-M'), 'quantity' => 14, 'sewing_batch_id' => $budi->id],
            ],
        ])->assertSessionHasNoErrors();

        $inbound = Inbound::sole();

        $this->actingAs($this->admin)->get(route('admin.inbounds.edit', $inbound))
            ->assertOk()
            ->assertSee('multi: true', false);

        $this->assertTrue($sri1->inbounds()->exists());
        $this->assertSame([$inbound->id], $budi->inbounds()->pluck('inbounds.id')->all());

        SewingBatch::fillReceiptQuantities($batches = SewingBatch::with('inbounds')->whereIn('id', [$sri1->id, $budi->id])->orderBy('id')->get());
        $this->assertSame(9, $batches[0]->inbounds->first()->items_sum_quantity);
        $this->assertSame(14, $batches[1]->inbounds->first()->items_sum_quantity);
    }
}
