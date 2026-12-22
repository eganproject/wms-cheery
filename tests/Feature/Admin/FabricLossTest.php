<?php

namespace Tests\Feature\Admin;

use App\Models\Employee;
use App\Models\Fabric;
use App\Models\FabricCutting;
use App\Models\FabricLoss;
use App\Models\FabricMovement;
use App\Models\FabricOpname;
use App\Models\FabricRoll;
use App\Models\Product;
use App\Models\Role;
use App\Models\Supplier;
use App\Models\User;
use App\Support\CuttingReport;
use App\Support\FabricNeeds;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Kain Reject & Hilang: terpisah dari kain keluar dan koreksi; di gudang
 * mengurangi roll, di cutting hanya memisahkan dari kain terpakai.
 */
class FabricLossTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;

    protected Fabric $fabric;

    protected Supplier $supplier;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-06-12 09:00'));
        $this->seed(RolePermissionSeeder::class);
        $this->admin = User::where('email', 'admin@cheery.test')->firstOrFail();
        $this->supplier = Supplier::create(['code' => 'SUP-0001', 'name' => 'Toko Kain Jaya', 'is_active' => true]);
        $this->fabric = Fabric::create(['sku' => 'TYB-HTM', 'name' => 'Toyobo', 'color' => 'Hitam', 'unit' => 'meter']);

        $this->actingAs($this->admin)->post(route('admin.fabric-receipts.store'), [
            'date' => '2026-06-12',
            'supplier_id' => $this->supplier->id,
            'lines' => [['fabric_id' => $this->fabric->id, 'quantity' => 50, 'rolls' => 2]],
        ])->assertSessionHasNoErrors();
    }

    protected function roll(string $code = 'TYB-HTM-001'): FabricRoll
    {
        return FabricRoll::where('code', $code)->firstOrFail();
    }

    protected function cutting(float $quantity = 20): FabricCutting
    {
        $product = Product::create(['sku' => 'GMS-01', 'name' => 'Gamis Hitam', 'unit' => 'pcs', 'min_stock' => 0]);
        $cutter = Employee::create(['code' => 'K-001', 'name' => 'Pak Cutter', 'attendance_method' => 'machine', 'is_active' => true]);

        $this->actingAs($this->admin)->postJson(route('admin.fabric-scan.issue'), [
            'code' => 'TYB-HTM-001', 'product_id' => $product->id, 'employee_id' => $cutter->id, 'quantity' => $quantity,
        ])->assertOk();

        return FabricCutting::latest('id')->firstOrFail();
    }

    public function test_reject_in_warehouse_reduces_roll_and_can_be_claimed_and_cancelled(): void
    {
        Storage::fake('public');

        $this->actingAs($this->admin)->get(route('admin.fabric-losses.create', ['roll' => 'TYB-HTM-001']))
            ->assertOk()->assertSee('TYB-HTM-001')->assertSee('Toko Kain Jaya');

        $this->actingAs($this->admin)->post(route('admin.fabric-losses.store'), [
            'fabric_roll_id' => $this->roll()->id,
            'stage' => 'gudang',
            'type' => 'reject',
            'reason' => 'lubang',
            'quantity' => '3.5',
            'date' => '2026-06-12',
            'note' => 'bolong meter 12',
            'claim' => '1',
            'image' => UploadedFile::fake()->image('cacat.jpg'),
        ])->assertSessionHasNoErrors()->assertRedirect();

        $loss = FabricLoss::firstOrFail();
        $this->assertSame('KRH-202606-0001', $loss->code);
        $this->assertSame(46.5, $this->roll()->quantity);
        $this->assertSame($this->supplier->id, $loss->supplier_id);
        $this->assertSame(FabricLoss::CLAIM_SUBMITTED, $loss->claim_status);
        Storage::disk('public')->assertExists($loss->image_path);
        $this->assertSame(FabricMovement::TYPE_REJECT, $loss->movement->type);
        // Bukan kain keluar.
        $this->assertSame(0, FabricMovement::query()->issues()->count());

        $this->actingAs($this->admin)->get(route('admin.fabric-losses.index'))->assertOk()->assertSee('KRH-202606-0001')->assertSee('1 klaim');
        $this->actingAs($this->admin)->get(route('admin.fabric-losses.show', $loss))->assertOk()->assertSee('Bolong / sobek');
        $this->actingAs($this->admin)->get(route('admin.fabric-losses.export'))->assertOk();
        $this->actingAs($this->admin)->get(route('admin.fabrics.show', $this->fabric))->assertOk()->assertSee('Kain reject');

        $this->actingAs($this->admin)->put(route('admin.fabric-losses.claim', $loss), ['claim_status' => 'diganti', 'claim_note' => 'diganti 1 roll'])
            ->assertSessionHasNoErrors();
        $this->assertSame('diganti', $loss->fresh()->claim_status);

        $this->actingAs($this->admin)->post(route('admin.fabric-losses.cancel', $loss))->assertSessionHasNoErrors();
        $this->assertSame(50.0, $this->roll()->quantity);
        $this->assertNotNull($loss->fresh()->cancelled_at);
        $this->assertNotNull($loss->movement->fresh()->cancelled_at);

        // Dua kali batal ditolak.
        $this->actingAs($this->admin)->post(route('admin.fabric-losses.cancel', $loss))->assertSessionHasErrors('loss');
        $this->assertSame(50.0, $this->roll()->quantity);
    }

    public function test_lost_roll_takes_everything_and_validation_guards_quantity_and_reason(): void
    {
        $roll = $this->roll('TYB-HTM-002');

        $this->actingAs($this->admin)->post(route('admin.fabric-losses.store'), [
            'fabric_roll_id' => $roll->id, 'stage' => 'gudang', 'type' => 'reject', 'reason' => 'lubang', 'quantity' => 60, 'date' => '2026-06-12',
        ])->assertSessionHasErrors('quantity');

        // Alasan milik jenis lain ditolak.
        $this->actingAs($this->admin)->post(route('admin.fabric-losses.store'), [
            'fabric_roll_id' => $roll->id, 'stage' => 'gudang', 'type' => 'lost', 'reason' => 'lubang', 'all' => 1, 'date' => '2026-06-12',
        ])->assertSessionHasErrors('reason');

        $this->actingAs($this->admin)->post(route('admin.fabric-losses.store'), [
            'fabric_roll_id' => $roll->id, 'stage' => 'gudang', 'type' => 'lost', 'reason' => 'tidak_ditemukan', 'all' => 1, 'date' => '2026-06-12', 'claim' => 1,
        ])->assertSessionHasNoErrors();

        $this->assertSame(0.0, $roll->fresh()->quantity);
        $this->assertNotNull($roll->fresh()->emptied_at);
        $loss = FabricLoss::firstOrFail();
        $this->assertSame(50.0, $loss->quantity);
        // Kain hilang tidak diklaim ke pemasok.
        $this->assertNull($loss->claim_status);

        // Roll habis tidak bisa dicatat lagi.
        $this->actingAs($this->admin)->post(route('admin.fabric-losses.store'), [
            'fabric_roll_id' => $roll->id, 'stage' => 'gudang', 'type' => 'lost', 'reason' => 'lainnya', 'all' => 1, 'date' => '2026-06-12',
        ])->assertSessionHasErrors('quantity');
    }

    public function test_reject_in_cutting_keeps_roll_stock_and_is_separated_from_usage(): void
    {
        $cutting = $this->cutting(20);
        $this->assertSame(30.0, $this->roll()->quantity);

        $this->actingAs($this->admin)->get(route('admin.fabric-cuttings.show', $cutting))->assertOk()->assertSee('Catat Kain Reject / Hilang');

        $this->actingAs($this->admin)->post(route('admin.fabric-losses.store'), [
            'fabric_roll_id' => $this->roll()->id, 'stage' => 'cutting', 'fabric_cutting_id' => $cutting->id,
            'type' => 'reject', 'reason' => 'cacat_tenun', 'quantity' => 2, 'date' => '2026-06-12',
        ])->assertSessionHasNoErrors()->assertRedirect(route('admin.fabric-cuttings.show', $cutting));

        // Kain sudah di cutting: sisa roll tetap.
        $this->assertSame(30.0, $this->roll()->quantity);
        $loss = FabricLoss::firstOrFail();
        $this->assertNull($loss->fabric_movement_id);

        // Tidak bisa melebihi kain roll itu di cutting.
        $this->actingAs($this->admin)->post(route('admin.fabric-losses.store'), [
            'fabric_roll_id' => $this->roll()->id, 'stage' => 'cutting', 'fabric_cutting_id' => $cutting->id,
            'type' => 'lost', 'reason' => 'hilang_cutting', 'quantity' => 18.5, 'date' => '2026-06-12',
        ])->assertSessionHasErrors('quantity');

        // Roll lain yang tidak dipakai cutting ini ditolak.
        $this->actingAs($this->admin)->post(route('admin.fabric-losses.store'), [
            'fabric_roll_id' => $this->roll('TYB-HTM-002')->id, 'stage' => 'cutting', 'fabric_cutting_id' => $cutting->id,
            'type' => 'reject', 'reason' => 'noda', 'quantity' => 1, 'date' => '2026-06-12',
        ])->assertSessionHasErrors('quantity');

        // Kain di cutting untuk kebutuhan kain dikurangi reject.
        $this->assertSame(18.0, (float) FabricNeeds::fabricInCutting()[$this->fabric->id]);

        // Rekap pemotong memisahkan reject dari kain terpakai.
        $row = CuttingReport::for(now(), now())->fabrics->first();
        $this->assertSame(20.0, $row['used']);
        $this->assertSame(2.0, $row['lost']);

        $this->actingAs($this->admin)->get(route('admin.fabric-cuttings.index', ['lihat' => 'rekap']))->assertOk()->assertSee('Reject/Hilang');
        $this->actingAs($this->admin)->get(route('admin.fabric-cuttings.export'))->assertOk();

        // Kain keluar tidak bisa dibatalkan/dihapus selama ada catatan reject di cutting.
        $issue = FabricMovement::query()->issues()->firstOrFail();
        $this->actingAs($this->admin)->post(route('admin.fabric-issues.cancel', $issue))->assertSessionHasErrors('movement');
        $this->actingAs($this->admin)->delete(route('admin.fabric-issues.destroy', $issue))->assertSessionHasErrors('movement');

        // Sisa yang dikembalikan saat selesai maksimal 20 - 2.
        $this->actingAs($this->admin)->post(route('admin.fabric-cuttings.finish', $cutting), ['returns' => [$this->roll()->id => 19]])
            ->assertSessionHasErrors('returns.'.$this->roll()->id);
        $this->actingAs($this->admin)->post(route('admin.fabric-cuttings.finish', $cutting), ['returns' => [$this->roll()->id => 18]])
            ->assertSessionHasNoErrors();
        $this->assertSame(48.0, $this->roll()->quantity);

        // Batalkan catatan cutting: stok roll tidak berubah.
        $this->actingAs($this->admin)->post(route('admin.fabric-losses.cancel', $loss))->assertSessionHasNoErrors();
        $this->assertSame(48.0, $this->roll()->quantity);
    }

    public function test_opname_can_record_missing_rolls_as_lost(): void
    {
        $this->actingAs($this->admin)->post(route('admin.fabric-opnames.store'), ['date' => '2026-06-12', 'fabric_id' => $this->fabric->id])->assertRedirect();
        $opname = FabricOpname::latest('id')->firstOrFail();
        $this->actingAs($this->admin)->postJson(route('admin.fabric-opnames.count', $opname), ['code' => 'TYB-HTM-001', 'counted' => 49])->assertOk();

        $this->actingAs($this->admin)->post(route('admin.fabric-opnames.apply', $opname), ['missing_rule' => 'lost'])->assertSessionHasNoErrors();

        $this->assertSame(49.0, $this->roll()->quantity);
        $this->assertSame(0.0, $this->roll('TYB-HTM-002')->quantity);
        $loss = FabricLoss::firstOrFail();
        $this->assertSame(FabricLoss::STAGE_OPNAME, $loss->stage);
        $this->assertSame(FabricLoss::TYPE_LOST, $loss->type);
        $this->assertSame(50.0, $loss->quantity);
        $this->assertSame($this->roll('TYB-HTM-002')->id, $loss->fabric_roll_id);
        // Selisih ukur roll yang dihitung tetap koreksi biasa.
        $this->assertSame(1, FabricMovement::where('type', FabricMovement::TYPE_ADJUST)->count());
    }

    public function test_permissions(): void
    {
        $staff = User::factory()->create(['role_id' => Role::where('slug', 'staff-gudang')->value('id')]);

        $this->actingAs($staff)->get(route('admin.fabric-losses.index'))->assertOk();
        $this->actingAs($staff)->get(route('admin.fabric-losses.create'))->assertForbidden();
        $this->actingAs($staff)->post(route('admin.fabric-losses.store'), [])->assertForbidden();

        $this->actingAs($this->admin)->post(route('admin.fabric-losses.store'), [
            'fabric_roll_id' => $this->roll()->id, 'stage' => 'gudang', 'type' => 'reject', 'reason' => 'noda', 'quantity' => 1, 'date' => '2026-06-12',
        ])->assertSessionHasNoErrors();
        $loss = FabricLoss::firstOrFail();
        $this->actingAs($staff)->get(route('admin.fabric-losses.show', $loss))->assertOk();
        $this->actingAs($staff)->post(route('admin.fabric-losses.cancel', $loss))->assertForbidden();
        $this->actingAs($staff)->put(route('admin.fabric-losses.claim', $loss), ['claim_status' => 'diajukan'])->assertForbidden();
    }
}
