<?php

namespace Tests\Feature\Admin;

use App\Models\Inbound;
use App\Models\Product;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** List Penerimaan Barang: kolom Barang berisi "SKU (qty)", diringkas bila banyak. */
class InboundListItemsTest extends TestCase
{
    use RefreshDatabase;

    public function test_list_shows_sku_with_quantity_and_folds_long_documents(): void
    {
        $this->seed(RolePermissionSeeder::class);
        $admin = User::where('email', 'admin@cheery.test')->firstOrFail();

        $products = collect(['ABC', 'DEF', 'GHI', 'JKL', 'MNO'])->map(fn ($sku) => Product::create([
            'sku' => $sku, 'name' => 'Barang '.$sku, 'category' => 'Kategori', 'unit' => 'pcs', 'min_stock' => 0, 'is_active' => true,
        ]));

        $short = Inbound::create(['code' => 'IN-202612-0001', 'date' => now(), 'status' => Inbound::STATUS_DRAFT]);
        $short->items()->create(['product_id' => $products[0]->id, 'quantity' => 20, 'damaged_quantity' => 0]);

        $long = Inbound::create(['code' => 'IN-202612-0002', 'date' => now(), 'status' => Inbound::STATUS_DRAFT]);
        foreach ($products->slice(1) as $i => $product) {
            $long->items()->create(['product_id' => $product->id, 'quantity' => 1000 + $i, 'damaged_quantity' => 0]);
        }

        $this->actingAs($admin)->get(route('admin.inbounds.index'))
            ->assertOk()
            ->assertSeeInOrder(['ABC', '(20)'])
            ->assertSee('(1.001)')
            ->assertSee('(1.003)')
            ->assertDontSee('(1.004)')
            ->assertSee('… +1 lainnya');
    }
}
