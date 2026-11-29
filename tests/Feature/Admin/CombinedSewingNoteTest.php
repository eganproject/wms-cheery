<?php

namespace Tests\Feature\Admin;

use App\Models\FabricCutting;
use App\Models\Product;
use App\Models\SewingBatch;
use App\Models\Supplier;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/** Surat jalan gabungan: beberapa batch WIP Jahit ke satu penjahit dalam satu lembar. */
class CombinedSewingNoteTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;

    protected Supplier $sri;

    protected Supplier $budi;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-06-12 09:00'));
        $this->seed(RolePermissionSeeder::class);
        $this->admin = User::where('email', 'admin@cheery.test')->firstOrFail();
        $this->sri = Supplier::create(['code' => 'SUP-1', 'name' => 'Penjahit Sri', 'is_active' => true, 'is_tailor' => true, 'phone' => '0812']);
        $this->budi = Supplier::create(['code' => 'SUP-2', 'name' => 'Penjahit Budi', 'is_active' => true, 'is_tailor' => true]);
    }

    protected function batch(?Supplier $supplier, array $items, string $sent = '2026-06-12', ?string $note = null): SewingBatch
    {
        $batch = SewingBatch::create([
            'code' => SewingBatch::nextCode(),
            'supplier_id' => $supplier?->id,
            'date' => '2026-06-10',
            'sent_at' => $supplier ? $sent : null,
            'note' => $note,
            'user_id' => $this->admin->id,
        ]);

        foreach ($items as $sku => $quantity) {
            $product = Product::firstOrCreate(['sku' => $sku], ['name' => 'Barang '.$sku, 'unit' => 'pcs', 'min_stock' => 0]);
            $batch->items()->create(['product_id' => $product->id, 'quantity' => $quantity]);
        }

        return $batch;
    }

    public function test_several_batches_for_one_tailor_print_as_one_pdf(): void
    {
        $a = $this->batch($this->sri, ['GMS-S' => 10, 'GMS-M' => 5], '2026-06-11');
        $b = $this->batch($this->sri, ['KMJ-L' => 7]);
        $c = $this->batch($this->sri, ['GMS-S' => 3], '2026-06-12', 'Kancing beda');

        $response = $this->actingAs($this->admin)
            ->get(route('admin.sewing-batches.combined-delivery-note', ['ids' => [$a->id, $b->id, $c->id]]))
            ->assertOk();
        $this->assertSame('application/pdf', $response->headers->get('Content-Type'));
        $this->assertStringContainsString('surat-jalan-jahit-gabungan-penjahit-sri-20260612.pdf', $response->headers->get('Content-Disposition'));
        $this->assertStringStartsWith('%PDF', $response->getContent());

        // Satu batch juga boleh lewat jalur ini; nama file memakai nomor batch.
        $single = $this->actingAs($this->admin)->get(route('admin.sewing-batches.combined-delivery-note', ['ids' => [$a->id]]))->assertOk();
        $this->assertStringContainsString($a->code, $single->headers->get('Content-Disposition'));

        // Bentuk "1,2,3" dan duplikat juga diterima.
        $this->actingAs($this->admin)->get(route('admin.sewing-batches.combined-delivery-note', ['ids' => "{$a->id},{$b->id},{$a->id}"]))->assertOk();
    }

    public function test_combined_note_content_groups_items_per_batch_with_totals(): void
    {
        $a = $this->batch($this->sri, ['GMS-S' => 10, 'GMS-M' => 5], '2026-06-11');
        $b = $this->batch($this->sri, ['KMJ-L' => 1200], '2026-06-12', 'Kancing beda');

        $batches = SewingBatch::whereKey([$a->id, $b->id])->with(['supplier', 'items.product.group', 'cutting'])->orderBy('id')->get();
        $html = view('admin.fabric-cuttings.pdf.combined-batch-note', [
            'batches' => $batches,
            'supplier' => $this->sri,
            'qr' => 'data:image/svg+xml;base64,',
            'printedBy' => $this->admin,
        ])->render();

        foreach ([$a->code, $b->code, 'GMS-S', 'GMS-M', 'KMJ-L', 'Penjahit Sri', '0812', 'Kancing beda', 'Subtotal '.$a->code, 'Total 2 batch', '1.215', '11 Jun 2026 – 12 Jun 2026', $this->admin->name] as $text) {
            $this->assertStringContainsString(e($text), $html, "Tidak ada: {$text}");
        }
        // Nomor baris berurutan di semua batch.
        $this->assertMatchesRegularExpression('/<td>3<\/td>\s*<td class="sku">KMJ-L/', $html);
    }

    public function test_selection_must_be_one_tailor_and_already_sent(): void
    {
        $a = $this->batch($this->sri, ['GMS-S' => 10]);
        $b = $this->batch($this->budi, ['GMS-M' => 4]);
        $stored = $this->batch(null, ['GMS-L' => 2]);
        $route = fn (array $ids) => route('admin.sewing-batches.combined-delivery-note', ['ids' => $ids]);

        $this->actingAs($this->admin)->get($route([$a->id, $b->id]))
            ->assertRedirect(route('admin.fabric-cuttings.index', ['lihat' => 'jahit']))
            ->assertSessionHas('error', fn ($message) => str_contains($message, 'satu penjahit') && str_contains($message, 'Penjahit Budi'));

        $this->actingAs($this->admin)->get($route([$a->id, $stored->id]))
            ->assertSessionHas('error', fn ($message) => str_contains($message, $stored->code) && str_contains($message, 'gudang'));

        $this->actingAs($this->admin)->get($route([$a->id, 999999]))->assertSessionHas('error', fn ($m) => str_contains($m, 'tidak ditemukan'));
        $this->actingAs($this->admin)->get(route('admin.sewing-batches.combined-delivery-note'))->assertSessionHas('error', fn ($m) => str_contains($m, 'Pilih minimal'));
        $this->actingAs($this->admin)->get(route('admin.sewing-batches.combined-delivery-note', ['ids' => ['abc', '-3']]))->assertSessionHas('error');
        $this->actingAs($this->admin)->get(route('admin.sewing-batches.combined-delivery-note', ['ids' => [['x' => 1]]]))->assertSessionHas('error');
        $this->actingAs($this->admin)->get($route(range(1, 51)))->assertSessionHas('error', fn ($m) => str_contains($m, 'maksimal 50'));

        // Saringan penjahit di daftar tetap terbawa saat kembali.
        $this->actingAs($this->admin)
            ->get(route('admin.sewing-batches.combined-delivery-note', ['ids' => [$a->id, $b->id], 'supplier_id' => $this->sri->id]))
            ->assertRedirect(route('admin.fabric-cuttings.index', ['lihat' => 'jahit', 'supplier_id' => $this->sri->id]));
    }

    public function test_list_offers_checkboxes_only_on_wip_tab(): void
    {
        $a = $this->batch($this->sri, ['GMS-S' => 10]);
        $b = $this->batch($this->budi, ['GMS-M' => 4]);
        $stored = $this->batch(null, ['GMS-L' => 2]);

        $this->actingAs($this->admin)->get(route('admin.fabric-cuttings.index', ['lihat' => 'jahit']))
            ->assertOk()
            ->assertSee('combined-note-form', false)
            ->assertSee(route('admin.sewing-batches.combined-delivery-note'))
            ->assertSee('Cetak Surat Jalan Gabungan')
            ->assertSee('value="'.$a->id.'" form="combined-note-form"', false)
            ->assertSee('data-supplier-name="Penjahit Budi"', false)
            ->assertDontSee('title="Pilih semua batch"', false);

        // Satu penjahit (disaring): ada "pilih semua".
        $this->actingAs($this->admin)->get(route('admin.fabric-cuttings.index', ['lihat' => 'jahit', 'supplier_id' => $this->sri->id]))
            ->assertOk()->assertSee('title="Pilih semua batch"', false)
            ->assertSee('name="supplier_id" value="'.$this->sri->id.'"', false);

        $this->actingAs($this->admin)->get(route('admin.fabric-cuttings.index', ['lihat' => 'gudang']))
            ->assertOk()->assertSee($stored->code)->assertDontSee('combined-note-form', false);
        $this->actingAs($this->admin)->get(route('admin.fabric-cuttings.index'))
            ->assertOk()->assertDontSee('combined-note-form', false);
        // Tanpa batch: tidak ada bilah gabungan.
        $this->actingAs($this->admin)->get(route('admin.fabric-cuttings.index', ['lihat' => 'jahit', 'search' => 'tidak-ada']))
            ->assertOk()->assertDontSee('combined-note-form', false);
    }

    public function test_qr_page_lists_batches_with_progress_only_via_signed_link(): void
    {
        $a = $this->batch($this->sri, ['GMS-S' => 10, 'GMS-M' => 5]);
        $b = $this->batch($this->sri, ['KMJ-L' => 7]);
        $b->forceFill(['closed_at' => now(), 'close_reason' => 'hilang'])->save();

        $this->get(route('delivery-notes.batches', ['ids' => "{$a->id},{$b->id}"]))->assertForbidden();

        $url = \Illuminate\Support\Facades\URL::signedRoute('delivery-notes.batches', ['ids' => "{$a->id},{$b->id}"]);
        $this->get($url)->assertOk()
            ->assertSee($a->code)->assertSee($b->code)->assertSee('Penjahit Sri')->assertSee('2 batch')
            ->assertSee('22 pcs')->assertSee('Sedang dijahit')->assertSee('Ditutup')
            ->assertSee(route('delivery-notes.batch', $a), false);

        $empty = \Illuminate\Support\Facades\URL::signedRoute('delivery-notes.batches', ['ids' => '999999']);
        $this->get($empty)->assertNotFound();
    }

    public function test_staff_without_fabric_access_cannot_print(): void
    {
        $a = $this->batch($this->sri, ['GMS-S' => 10]);
        $user = User::factory()->create();

        $this->actingAs($user)->get(route('admin.sewing-batches.combined-delivery-note', ['ids' => [$a->id]]))->assertForbidden();
    }

    public function test_batches_from_real_cuttings_show_cutting_and_cutter(): void
    {
        $employee = \App\Models\Employee::query()->create(['name' => 'Pak Udin', 'code' => 'K-01']);
        $product = Product::create(['sku' => 'GMS-01', 'name' => 'Gamis Hitam', 'unit' => 'pcs', 'min_stock' => 0]);
        $cutting = FabricCutting::create(['code' => 'CUT-01', 'product_id' => $product->id, 'employee_id' => $employee->id, 'status' => FabricCutting::STATUS_CUTTING, 'user_id' => $this->admin->id]);
        $batch = $this->batch($this->sri, ['GMS-01' => 9]);
        $batch->forceFill(['fabric_cutting_id' => $cutting->id])->save();

        $this->actingAs($this->admin)->get(route('admin.sewing-batches.combined-delivery-note', ['ids' => [$batch->id]]))->assertOk();

        $html = view('admin.fabric-cuttings.pdf.combined-batch-note', [
            'batches' => SewingBatch::whereKey($batch->id)->with(['supplier', 'items.product.group', 'cutting.employee', 'cutting.product', 'cutting.group'])->get(),
            'supplier' => $this->sri,
            'qr' => '',
            'printedBy' => $this->admin,
        ])->render();
        $this->assertStringContainsString('Cutting CUT-01', $html);
        $this->assertStringContainsString('pemotong Pak Udin', $html);
        $this->assertStringNotContainsString('Subtotal', $html);

        $this->get(\Illuminate\Support\Facades\URL::signedRoute('delivery-notes.batches', ['ids' => (string) $batch->id]))
            ->assertOk()->assertSee('CUT-01')->assertSee('Gamis Hitam');
    }
}
