<?php

namespace Tests\Feature\Admin;

use App\Models\Product;
use App\Models\ShipmentImport;
use App\Models\ShipmentOrder;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Pilih banyak pesanan di halaman Pesanan: ringkasan pilihan dan aksi massal
 * (export, batas kirim, tandai batal, cabut batal).
 */
class OrderBulkActionTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;

    protected Product $product;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->admin = User::where('email', 'admin@cheery.test')->firstOrFail();
        $this->product = Product::create(['sku' => 'GMS-01', 'name' => 'Gamis', 'unit' => 'pcs', 'min_stock' => 0]);
    }

    protected function order(string $tracking, int $quantity = 2, string $courier = 'SPX', array $extraSkus = []): ShipmentOrder
    {
        $import = ShipmentImport::firstOrCreate(['filename' => 'tiktok.csv'], [
            'source' => 'tiktok', 'row_count' => 1, 'detected_columns' => ['tracking_number', 'sku'],
        ]);

        $order = $import->orders()->create([
            'tracking_number' => $tracking, 'order_number' => 'INV-'.$tracking,
            'marketplace' => 'TikTok', 'courier' => $courier,
        ]);
        $order->items()->create(['sku' => $this->product->sku, 'product_id' => $this->product->id, 'quantity' => $quantity]);

        foreach ($extraSkus as $sku) {
            $order->items()->create(['sku' => $sku, 'quantity' => 1]);
        }

        return $order;
    }

    public function test_page_has_checkboxes_and_summary_counts_filtered_orders(): void
    {
        $this->order('R1', 2, 'SPX', ['LAIN-1']);
        $this->order('R2', 3, 'SPX');
        $this->order('R3', 5, 'JNT');

        $this->actingAs($this->admin)->get(route('admin.orders.index', ['range' => 'semua']))
            ->assertOk()->assertSee('data-bulk-row', false)->assertSee('orderBulk(', false);

        $this->actingAs($this->admin)->getJson(route('admin.orders.bulk.summary', ['range' => 'semua', 'courier' => 'SPX']))
            ->assertOk()
            ->assertJson(['orders' => 2, 'units' => 6, 'skus' => 2]);
    }

    public function test_selected_orders_get_a_new_deadline_and_can_be_reset(): void
    {
        $a = $this->order('R1');
        $b = $this->order('R2');
        $c = $this->order('R3');

        $this->actingAs($this->admin)->post(route('admin.orders.bulk'), [
            'action' => 'deadline', 'scope' => 'selected', 'ids' => [$a->id, $b->id], 'ship_by' => '2026-12-20T17:00',
        ])->assertRedirect()->assertSessionHas('success');

        $this->assertSame('2026-12-20 17:00', $a->refresh()->ship_by->format('Y-m-d H:i'));
        $this->assertSame('manual', $a->ship_by_source);
        $this->assertSame('2026-12-20 17:00', $b->refresh()->ship_by->format('Y-m-d H:i'));
        $this->assertNull($c->refresh()->ship_by_source);

        $this->actingAs($this->admin)->post(route('admin.orders.bulk'), [
            'action' => 'deadline_reset', 'scope' => 'selected', 'ids' => [$a->id],
        ])->assertSessionHas('success');
        $this->assertNull($a->refresh()->ship_by_source);
    }

    public function test_cancel_and_restore_all_filtered_orders(): void
    {
        $a = $this->order('R1', 2, 'SPX');
        $b = $this->order('R2', 2, 'SPX');
        $c = $this->order('R3', 2, 'JNT');

        $this->actingAs($this->admin)->post(route('admin.orders.bulk'), [
            'action' => 'cancel', 'scope' => 'filtered', 'range' => 'semua', 'courier' => 'SPX',
            'cancellation_reason' => 'Dibatalkan pembeli',
        ])->assertRedirect(route('admin.orders.index', ['courier' => 'SPX', 'range' => 'semua']))->assertSessionHas('success');

        $this->assertTrue($a->refresh()->isCancelledByHand());
        $this->assertTrue($b->refresh()->isCancelledByHand());
        $this->assertFalse($c->refresh()->isCancelled());

        $this->actingAs($this->admin)->post(route('admin.orders.bulk'), [
            'action' => 'cancel', 'scope' => 'filtered', 'range' => 'semua', 'cancellation_reason' => 'x',
        ])->assertSessionHas('success', fn ($text) => str_contains($text, '1 resi ditandai batal') && str_contains($text, '2 sudah batal'));

        $this->actingAs($this->admin)->post(route('admin.orders.bulk'), [
            'action' => 'restore', 'scope' => 'selected', 'ids' => [$a->id, $b->id],
        ])->assertSessionHas('success');
        $this->assertFalse($a->refresh()->isCancelled());
        $this->assertFalse($b->refresh()->isCancelled());
    }

    public function test_cancel_needs_a_reason_and_export_selected_downloads(): void
    {
        $a = $this->order('R1');

        $this->actingAs($this->admin)->post(route('admin.orders.bulk'), [
            'action' => 'cancel', 'scope' => 'selected', 'ids' => [$a->id],
        ])->assertSessionHasErrors('cancellation_reason');
        $this->assertFalse($a->refresh()->isCancelled());

        $this->actingAs($this->admin)->post(route('admin.orders.bulk.export'), [
            'scope' => 'selected', 'ids' => [$a->id],
        ])->assertOk()->assertDownload();
    }
}
