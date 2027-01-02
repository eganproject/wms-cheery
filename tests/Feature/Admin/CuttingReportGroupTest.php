<?php

namespace Tests\Feature\Admin;

use App\Models\Employee;
use App\Models\FabricCutting;
use App\Models\Product;
use App\Models\ProductGroup;
use App\Models\SewingBatch;
use App\Models\Supplier;
use App\Models\User;
use App\Support\CuttingReport;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * Rekap Cutting & Jahit menjumlah pcs per produk induk (mis. "Airis Dress"
 * untuk semua motifnya), dengan rincian per varian. Barang tanpa varian
 * tetap satu baris sendiri.
 */
class CuttingReportGroupTest extends TestCase
{
    use RefreshDatabase;

    public function test_report_sums_pieces_per_parent_product(): void
    {
        $this->travelTo(Carbon::parse('2026-06-20 09:00'));
        $this->seed(RolePermissionSeeder::class);
        $admin = User::where('email', 'admin@cheery.test')->firstOrFail();
        $tailor = Supplier::create(['code' => 'SUP-1', 'name' => 'Maklun Sri', 'is_active' => true, 'is_tailor' => true]);
        $cutter = Employee::create(['code' => 'K-001', 'name' => 'Pak Cutter', 'attendance_method' => 'machine', 'is_active' => true]);

        $airis = ProductGroup::create(['name' => 'Airis Dress', 'unit' => 'pcs', 'option1_name' => 'Motif']);
        $motif = collect([1, 2, 3])->map(fn ($i) => Product::create([
            'sku' => "AIRIS-{$i}", 'name' => "Airis Dress - Motif {$i}", 'unit' => 'pcs', 'min_stock' => 0,
            'product_group_id' => $airis->id, 'option1' => "Motif {$i}",
        ]));
        $plain = Product::create(['sku' => 'SCARF-1', 'name' => 'Scarf Polos', 'unit' => 'pcs', 'min_stock' => 0]);

        $cutting = FabricCutting::create(['code' => 'CT-1', 'product_id' => $motif[0]->id, 'product_group_id' => $airis->id, 'employee_id' => $cutter->id, 'status' => FabricCutting::STATUS_CUTTING, 'user_id' => $admin->id]);
        $batch = SewingBatch::create(['code' => 'JHT-1', 'fabric_cutting_id' => $cutting->id, 'supplier_id' => $tailor->id, 'date' => '2026-06-20', 'sent_at' => '2026-06-20', 'user_id' => $admin->id]);
        $batch->items()->create(['product_id' => $motif[0]->id, 'quantity' => 10]);
        $batch->items()->create(['product_id' => $motif[1]->id, 'quantity' => 15]);
        $batch->items()->create(['product_id' => $motif[2]->id, 'quantity' => 5]);
        $batch->items()->create(['product_id' => $plain->id, 'quantity' => 7]);

        $report = CuttingReport::for(Carbon::parse('2026-06-01'), now());

        $cutterRow = $report->cutters->firstWhere('name', 'Pak Cutter');
        $this->assertSame(37, $cutterRow['pieces']);
        $this->assertSame(2, $cutterRow['groups']);

        $airisRow = $report->cutterGroups->firstWhere('group', 'Airis Dress');
        $this->assertSame(30, $airisRow['pieces']);
        $this->assertSame(3, $airisRow['variant_count']);
        $this->assertTrue($airisRow['is_variant']);
        $this->assertSame(['Motif 1', 'Motif 2', 'Motif 3'], $airisRow['variants']->pluck('variant')->all());

        $scarf = $report->cutterGroups->firstWhere('group', 'Scarf Polos');
        $this->assertFalse($scarf['is_variant']);
        $this->assertSame('SCARF-1', $scarf['sku']);

        $tailorAiris = $report->tailorGroups->where('tailor', 'Maklun Sri')->firstWhere('group', 'Airis Dress');
        $this->assertSame([30, 0, 30, 0], [$tailorAiris['handed'], $tailorAiris['received'], $tailorAiris['open'], $tailorAiris['closed_short']]);
        $this->assertSame(2, $report->tailors->firstWhere('name', 'Maklun Sri')['groups']);

        $this->actingAs($admin)->get(route('admin.fabric-cuttings.index', ['lihat' => 'rekap', 'from' => '2026-06-01', 'to' => '2026-06-20']))
            ->assertOk()->assertSee('Airis Dress')->assertSee('3 varian')->assertSee('Motif 2')->assertSee('SCARF-1');
        $this->actingAs($admin)->get(route('admin.fabric-cuttings.export', ['from' => '2026-06-01', 'to' => '2026-06-20']))->assertOk();
    }
}
