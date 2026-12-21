<?php

namespace Tests\Feature\Admin;

use App\Models\Outbound;
use App\Models\Product;
use App\Models\Role;
use App\Models\StockAdjustment;
use App\Models\StockMovement;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Edit stok langsung dari Master Barang (khusus Super Admin), dibukukan
 * sebagai Penyesuaian Stok yang langsung disetujui.
 */
class ProductStockEditTest extends TestCase
{
    use RefreshDatabase;

    protected User $superAdmin;

    protected User $admin;

    protected Product $product;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->superAdmin = User::where('email', 'admin@cheery.test')->firstOrFail();
        $this->admin = User::factory()->create([
            'role_id' => Role::where('slug', 'admin')->value('id'),
            'is_active' => true,
        ]);

        $this->product = Product::create(['sku' => 'ALN-16', 'name' => 'Aluna 16', 'unit' => 'pcs', 'min_stock' => 2]);
        $this->product->forceFill(['stock' => 10, 'damaged_stock' => 3])->save();
    }

    protected function edit(array $overrides = [], ?User $user = null, ?Product $product = null)
    {
        $product ??= $this->product;
        $fresh = $product->fresh();

        return $this->actingAs($user ?? $this->superAdmin)
            ->from(route('admin.products.index'))
            ->patch(route('admin.products.stock.update', $product), array_merge([
                'stock' => $fresh->stock,
                'damaged_stock' => $fresh->damaged_stock,
                'expected_stock' => $fresh->stock,
                'expected_damaged_stock' => $fresh->damaged_stock,
                'reason' => 'Koreksi salah input',
                'note' => '',
            ], $overrides));
    }

    public function test_super_admin_raises_stock_through_a_posted_adjustment(): void
    {
        $this->edit(['stock' => 14, 'note' => 'hitung ulang rak A3'])
            ->assertRedirect(route('admin.products.index'))
            ->assertSessionHas('success');

        $this->product->refresh();
        $this->assertSame(14, (int) $this->product->stock);
        $this->assertSame(3, (int) $this->product->damaged_stock);

        $adjustment = StockAdjustment::with('items')->sole();
        $this->assertTrue($adjustment->isPosted());
        $this->assertSame(StockMovement::BUCKET_GOOD, $adjustment->stockBucket());
        $this->assertSame('Koreksi salah input', $adjustment->reason);
        $this->assertStringContainsString('hitung ulang rak A3', $adjustment->note);
        $this->assertSame($this->superAdmin->id, $adjustment->approved_by);
        $this->assertSame($this->superAdmin->id, $adjustment->submitted_by);
        $this->assertSame(10, $adjustment->items->sole()->system_quantity);
        $this->assertSame(14, $adjustment->items->sole()->actual_quantity);
        $this->assertSame(4, $adjustment->items->sole()->applied_difference);

        $movement = StockMovement::sole();
        $this->assertSame('in', $movement->type);
        $this->assertSame(4, (int) $movement->quantity);
        $this->assertSame(14, (int) $movement->balance_after);
        $this->assertSame(StockMovement::BUCKET_GOOD, $movement->bucket);
    }

    public function test_both_buckets_can_change_at_once_each_with_its_own_document(): void
    {
        $this->edit(['stock' => 7, 'damaged_stock' => 0])->assertSessionHas('success');

        $this->product->refresh();
        $this->assertSame(7, (int) $this->product->stock);
        $this->assertSame(0, (int) $this->product->damaged_stock);

        $this->assertSame(2, StockAdjustment::where('status', StockAdjustment::STATUS_POSTED)->count());

        $good = StockMovement::where('bucket', StockMovement::BUCKET_GOOD)->sole();
        $this->assertSame(['out', 3, 7], [$good->type, (int) $good->quantity, (int) $good->balance_after]);

        $damaged = StockMovement::where('bucket', StockMovement::BUCKET_DAMAGED)->sole();
        $this->assertSame(['out', 3, 0], [$damaged->type, (int) $damaged->quantity, (int) $damaged->balance_after]);
    }

    public function test_setting_stock_to_zero_works(): void
    {
        $this->edit(['stock' => 0])->assertSessionHas('success');

        $this->assertSame(0, (int) $this->product->refresh()->stock);
        $this->assertSame(0, (int) StockMovement::sole()->balance_after);
    }

    public function test_only_super_admin_may_edit_stock(): void
    {
        $this->edit(['stock' => 50], $this->admin)->assertForbidden();

        $this->assertSame(10, (int) $this->product->refresh()->stock);
        $this->assertSame(0, StockAdjustment::count());
    }

    public function test_stock_that_moved_since_the_dialog_opened_is_not_overwritten(): void
    {
        // Dialog dibuka saat stok 10, lalu satu paket diserahkan (stok jadi 9).
        $this->edit(['stock' => 12, 'expected_stock' => 11])
            ->assertSessionHas('error', fn ($message) => str_contains($message, 'baru saja berubah'));

        $this->assertSame(10, (int) $this->product->refresh()->stock);
        $this->assertSame(0, StockAdjustment::count());
        $this->assertSame(0, StockMovement::count());
    }

    public function test_a_double_submit_applies_the_change_only_once(): void
    {
        $payload = [
            'stock' => 15, 'damaged_stock' => 3,
            'expected_stock' => 10, 'expected_damaged_stock' => 3,
            'reason' => 'Stok opname',
        ];

        $this->actingAs($this->superAdmin)->patch(route('admin.products.stock.update', $this->product), $payload)
            ->assertSessionHas('success');
        $this->actingAs($this->superAdmin)->patch(route('admin.products.stock.update', $this->product), $payload)
            ->assertSessionHas('error');

        $this->assertSame(15, (int) $this->product->refresh()->stock);
        $this->assertSame(1, StockAdjustment::count());
        $this->assertSame(1, StockMovement::count());
    }

    public function test_unchanged_numbers_create_no_document(): void
    {
        $this->edit()->assertSessionHas('success', fn ($message) => str_contains($message, 'tidak berubah'));

        $this->assertSame(0, StockAdjustment::count());
        $this->assertSame(0, StockMovement::count());
    }

    public function test_invalid_numbers_are_rejected_without_changes(): void
    {
        foreach ([['stock' => -1], ['stock' => '2.5'], ['stock' => 'abc'], ['stock' => ''], ['damaged_stock' => -4], ['stock' => 99999999], ['reason' => 'Asal']] as $bad) {
            $this->edit($bad)->assertSessionHas('error');
        }

        $this->product->refresh();
        $this->assertSame(10, (int) $this->product->stock);
        $this->assertSame(3, (int) $this->product->damaged_stock);
        $this->assertSame(0, StockAdjustment::count());
    }

    public function test_stock_cannot_drop_below_units_already_packed_at_qc(): void
    {
        $outbound = Outbound::create([
            'code' => Outbound::nextCode(), 'date' => now(),
            'type' => Outbound::TYPE_MARKETPLACE, 'marketplace' => 'Shopee',
            'recipient' => 'Pembeli', 'tracking_number' => 'RESI-1',
            'status' => Outbound::STATUS_DRAFT, 'resi_verified_at' => now(),
        ]);
        $outbound->items()->create(['product_id' => $this->product->id, 'quantity' => 4, 'scanned_quantity' => 4]);

        $this->edit(['stock' => 3])->assertSessionHas('error', fn ($message) => str_contains($message, 'minimal 4'));
        $this->assertSame(10, (int) $this->product->refresh()->stock);

        // Tepat sebanyak yang sudah dikemas masih boleh.
        $this->edit(['stock' => 4])->assertSessionHas('success');
        $this->assertSame(4, (int) $this->product->refresh()->stock);
    }

    public function test_bundles_have_no_stock_to_edit(): void
    {
        $bundle = Product::create(['sku' => 'PKT-1', 'name' => 'Paket 1', 'unit' => 'paket', 'min_stock' => 0]);
        $bundle->forceFill(['type' => Product::TYPE_BUNDLE])->save();

        $this->edit(['stock' => 5], product: $bundle)->assertSessionHas('error');

        $this->assertSame(0, StockAdjustment::count());
    }

    public function test_edit_stock_button_shows_only_for_super_admin(): void
    {
        foreach ([
            route('admin.products.index'),
            route('admin.products.show', $this->product),
            route('admin.products.edit', $this->product),
        ] as $page) {
            $this->actingAs($this->superAdmin)->get($page)->assertOk()
                ->assertSee('Edit Stok')
                ->assertSee("\$dispatch('edit-stock'", false)
                ->assertSee('x-on:edit-stock.window', false);

            $this->actingAs($this->admin)->get($page)->assertOk()
                ->assertDontSee('edit-stock', false);
        }
    }
}
