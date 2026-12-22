<?php

namespace Tests\Feature\Admin;

use App\Models\Product;
use App\Models\ProductPoPeriod;
use App\Models\SewingBatch;
use App\Models\ShipmentOrder;
use App\Models\Supplier;
use App\Models\User;
use App\Services\OrderPlanner;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * Halaman Tenggat PO: jumlah resi belum dikirim per kelompok batas kirim.
 */
class PoDeadlineTest extends TestCase
{
    use RefreshDatabase;

    protected User $admin;

    protected const HEADER = ['Order ID', 'Tracking ID', 'Seller SKU', 'Quantity', 'Normal or Pre-order', 'Created Time', 'Paid Time', 'Delivery Option'];

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-06-12 09:00'));
        $this->seed(RolePermissionSeeder::class);
        $this->admin = User::where('email', 'admin@cheery.test')->firstOrFail();

        $po7 = Product::create(['sku' => 'Helena 3', 'name' => 'Helena - 3', 'unit' => 'pcs', 'min_stock' => 0]);
        $po14 = Product::create(['sku' => 'Kalea 1', 'name' => 'Kalea - 1', 'unit' => 'pcs', 'min_stock' => 0]);
        ProductPoPeriod::create(['product_id' => $po7->id, 'starts_at' => '2026-01-01 00:00', 'days' => 7]);
        ProductPoPeriod::create(['product_id' => $po14->id, 'starts_at' => '2026-01-01 00:00', 'days' => 14]);
        Product::create(['sku' => 'Baru 1', 'name' => 'Baru - 1', 'unit' => 'pcs', 'min_stock' => 0]);

        $rows = [
            // PO 7 hari dibayar 1 Juni -> batas 8 Juni: lewat batas.
            ['1', 'JX01', 'Helena 3', '1', 'Pre-order', '01/06/2026 10:00:00', '01/06/2026 10:00:00', 'Standar'],
            // PO 7 hari dibayar 5 Juni 15:00 -> batas 12 Juni 15:00: hari ini.
            ['2', 'JX02', 'Helena 3', '1', 'Pre-order', '05/06/2026 15:00:00', '05/06/2026 15:00:00', 'Standar'],
            // PO 7 hari dibayar 6 Juni -> 13 Juni: besok.
            ['3', 'JX03', 'Helena 3', '1', 'Pre-order', '06/06/2026 08:00:00', '06/06/2026 08:00:00', 'Standar'],
            // PO 14 hari dibayar 10 Juni -> 24 Juni: lebih dari 7 hari.
            ['4', 'JX04', 'Kalea 1', '1', 'Pre-order', '10/06/2026 08:00:00', '10/06/2026 08:00:00', 'Standar'],
            // PO tanpa lama PO: belum ada batas.
            ['5', 'JX05', 'Baru 1', '1', 'Pre-order', '10/06/2026 08:00:00', '10/06/2026 08:00:00', 'Standar'],
            // Normal: tidak dihitung di jenis PO.
            ['6', 'JX06', 'Kalea 1', '1', 'Normal', '12/06/2026 08:00:00', '12/06/2026 08:00:00', 'Standar'],
        ];

        $csv = collect([self::HEADER, ...$rows])->map(fn (array $row) => implode(',', $row))->implode("\n");
        $path = tempnam(sys_get_temp_dir(), 'tiktok').'.csv';
        file_put_contents($path, $csv);

        $this->actingAs($this->admin)->post(route('admin.imports.store'), [
            'file' => new UploadedFile($path, 'Untuk Dikirim.csv', 'text/csv', null, true),
        ])->assertSessionHas('success');

        app(OrderPlanner::class)->refresh(force: true);
    }

    public function test_counts_po_orders_per_deadline_bucket(): void
    {
        $response = $this->actingAs($this->admin)->get(route('admin.orders.deadlines'))->assertOk();

        $buckets = $response->viewData('buckets');
        $this->assertSame(1, $buckets['overdue']['total']);
        $this->assertSame(1, $buckets['today']['total']);
        $this->assertSame(1, $buckets['tomorrow']['total']);
        $this->assertSame(0, $buckets['soon']['total']);
        $this->assertSame(1, $buckets['later']['total']);
        $this->assertSame(1, $buckets['missing']['total']);
        $this->assertSame(5, $response->viewData('total'));

        $leadTimes = $response->viewData('leadTimes')->keyBy(fn ($row) => $row['po_days'] ?? 'x');
        $this->assertSame(3, $leadTimes[7]['total']);
        $this->assertSame(1, $leadTimes[14]['total']);

        $response->assertSee('Tenggat PO')->assertSee('JX01')->assertDontSee('JX06');
    }

    public function test_all_kind_includes_normal_orders_and_cancelled_are_left_out(): void
    {
        ShipmentOrder::where('tracking_number', 'JX02')->update(['cancelled_at' => now()]);

        $response = $this->actingAs($this->admin)->get(route('admin.orders.deadlines', ['jenis' => 'semua']))->assertOk();

        $this->assertSame(5, $response->viewData('total'));
        $this->assertSame(0, $response->viewData('buckets')['today']['total']);
    }

    public function test_list_follows_selected_bucket_date_and_lead_time(): void
    {
        $this->actingAs($this->admin)->get(route('admin.orders.deadlines', ['kelompok' => 'overdue']))
            ->assertOk()->assertSee('JX01')->assertDontSee('JX03');

        $this->actingAs($this->admin)->get(route('admin.orders.deadlines', ['sort' => 'lama', 'dir' => 'desc']))
            ->assertOk()->assertSeeInOrder(['JX04', 'JX01']);

        $this->actingAs($this->admin)->get(route('admin.orders.deadlines', ['tanggal' => '2026-06-13']))
            ->assertOk()->assertSee('JX03')->assertDontSee('JX01');

        $this->actingAs($this->admin)->get(route('admin.orders.deadlines', ['lama' => '14']))
            ->assertOk()->assertSee('JX04')->assertDontSee('JX02');

        $this->actingAs($this->admin)->get(route('admin.orders.deadlines', ['lama' => 'x']))
            ->assertOk()->assertSee('JX05')->assertDontSee('JX04');
    }

    public function test_calendar_shows_counts_per_day_and_list_view_still_works(): void
    {
        $response = $this->actingAs($this->admin)->get(route('admin.orders.deadlines'))->assertOk();
        $response->assertSee('data-deadline-calendar', false)
            ->assertSee('data-day="2026-06-13"', false)
            ->assertSee('Juni 2026');
        $this->assertSame('2026-06', $response->viewData('month')->format('Y-m'));

        // Bulan berikutnya: JX04 (24 Juni) di bulan Juni, jadi Juli kosong dan menyebut resi sebelum kalender.
        $this->actingAs($this->admin)->get(route('admin.orders.deadlines', ['bulan' => '2026-07']))
            ->assertOk()->assertSee('Juli 2026')->assertSee('batasnya sebelum kalender ini');

        $this->actingAs($this->admin)->get(route('admin.orders.deadlines', ['tampilan' => 'daftar']))
            ->assertOk()->assertSee('data-deadline-days', false)->assertDontSee('data-deadline-calendar', false);
    }

    public function test_day_detail_lists_products_quantities_and_orders(): void
    {
        $this->actingAs($this->admin)->get(route('admin.orders.deadlines'))
            ->assertSee(route('admin.orders.deadlines.day', ['date' => '2026-06-13']), false);

        $response = $this->actingAs($this->admin)->get(route('admin.orders.deadlines.day', ['date' => '2026-06-08']))
            ->assertOk()
            ->assertSee('Helena 3')
            ->assertSee('JX01')
            ->assertDontSee('JX03');

        $this->assertSame(1, $response->viewData('summary')['total']);
        $this->assertSame(1, $response->viewData('summary')['overdue']);
        $this->assertSame(1, $response->viewData('products')->first()['remaining']);
        $this->assertSame(0, $response->viewData('products')->first()['stock']);

        $this->actingAs($this->admin)->get(route('admin.orders.deadlines.day', ['date' => '2026-06-08', 'per' => 'sku']))->assertOk();
        $this->actingAs($this->admin)->get('/admin/orders/po-deadlines/2026-99-99')->assertNotFound();
    }

    public function test_sku_search_narrows_counts_list_day_and_plan(): void
    {
        // Paket berisi Helena 3: resinya ikut tercari lewat isi paketnya.
        $bundle = Product::create(['sku' => 'Set Helena', 'name' => 'Set Helena', 'unit' => 'pcs', 'min_stock' => 0, 'type' => Product::TYPE_BUNDLE]);
        $bundle->bundleComponents()->create(['component_id' => Product::where('sku', 'Helena 3')->value('id'), 'quantity' => 2]);
        $kalea = ShipmentOrder::where('tracking_number', 'JX04')->firstOrFail();
        $kalea->items()->create(['sku' => 'Set Helena', 'product_id' => $bundle->id, 'quantity' => 1, 'product_name' => 'Set Helena']);

        $response = $this->actingAs($this->admin)->get(route('admin.orders.deadlines', ['sku' => 'helena']))
            ->assertOk()
            ->assertSee('data-deadline-search', false)
            ->assertSee('JX01')->assertSee('JX04')->assertDontSee('JX05');
        $this->assertSame(4, $response->viewData('total'));
        $this->assertSame(0, $response->viewData('buckets')['missing']['total']);
        // Tautan tanggal dan rencana produksi membawa pencarian SKU.
        $response->assertSee(route('admin.orders.deadlines.day', ['date' => '2026-06-13', 'sku' => 'helena']), false);

        $this->actingAs($this->admin)->get(route('admin.orders.deadlines', ['sku' => 'Kalea']))
            ->assertOk()->assertSee('JX04')->assertDontSee('JX01');

        // Rincian tanggal 24 Juni: hanya baris Helena 3, Kalea 1 di resi yang sama tidak ditampilkan.
        $day = $this->actingAs($this->admin)->get(route('admin.orders.deadlines.day', ['date' => '2026-06-24', 'sku' => 'helena']))
            ->assertOk()->assertSee('data-day-sku', false);
        $this->assertSame(['Helena 3'], $day->viewData('products')->pluck('sku')->all());
        $this->assertSame(2, $day->viewData('totals')['remaining']);

        $plan = $this->actingAs($this->admin)
            ->get(route('admin.orders.deadlines.production', ['dari' => '2026-06-12', 'sampai' => '2026-06-24', 'sku' => 'helena']))
            ->assertOk()->viewData('plan');
        $this->assertSame(['Helena 3'], $plan->rows->pluck('sku')->all());

        $this->actingAs($this->admin)
            ->get(route('admin.orders.deadlines.production.excel', ['dari' => '2026-06-12', 'sampai' => '2026-06-24', 'sku' => 'helena']))
            ->assertOk();
    }

    public function test_production_plan_uses_stock_for_earlier_deadlines_first(): void
    {
        Product::where('sku', 'Helena 3')->first()->forceFill(['stock' => 2])->save();
        app(OrderPlanner::class)->refresh(force: true);

        $response = $this->actingAs($this->admin)
            ->get(route('admin.orders.deadlines.production', ['tanggal' => '2026-06-13,2026-06-12']))
            ->assertOk()
            ->assertSee('Rencana Produksi PO')
            ->assertSee('Helena 3');

        $plan = $response->viewData('plan');
        $this->assertSame(['2026-06-12', '2026-06-13'], $plan->dates->map->format('Y-m-d')->all());
        $row = $plan->rows->firstWhere('sku', 'Helena 3');
        // JX01 (8 Juni, tidak dipilih) memakai 1 stok dulu; sisa 1 untuk 12 Juni, 13 Juni kurang 1.
        $this->assertSame(2, $row['needed']);
        $this->assertSame(1, $row['earlier']);
        $this->assertSame(1, $row['covered']);
        $this->assertSame(1, $row['short']);
        $this->assertSame(['2026-06-12' => 0, '2026-06-13' => 1], $row['short_days']);
        $this->assertSame(2, $plan->totals['orders']);

        $this->actingAs($this->admin)
            ->get(route('admin.orders.deadlines.production', ['dari' => '2026-06-12', 'sampai' => '2026-06-24']))
            ->assertOk()->assertSee('Kalea 1');

        $this->actingAs($this->admin)->get(route('admin.orders.deadlines.production'))
            ->assertOk()->assertSee('Belum ada');
    }

    public function test_production_plan_nets_out_pieces_already_in_process(): void
    {
        $helena = Product::where('sku', 'Helena 3')->first();
        $tailor = Supplier::create(['code' => 'SUP-1', 'name' => 'Penjahit Sri', 'is_active' => true, 'is_tailor' => true]);
        $batch = function (?Supplier $supplier, int $quantity, bool $closed = false) use ($helena) {
            $batch = SewingBatch::create([
                'code' => SewingBatch::nextCode(), 'supplier_id' => $supplier?->id, 'date' => '2026-06-10',
                'sent_at' => $supplier ? '2026-06-10' : null, 'user_id' => $this->admin->id,
                'closed_at' => $closed ? now() : null, 'close_reason' => $closed ? 'rusak' : null,
            ]);
            $batch->items()->create(['product_id' => $helena->id, 'quantity' => $quantity]);
        };
        $batch(null, 1);            // hasil potong di gudang
        $batch($tailor, 1);         // di penjahit
        $batch($tailor, 5, true);   // ditutup: tidak dihitung

        $plan = $this->actingAs($this->admin)
            ->get(route('admin.orders.deadlines.production', ['tanggal' => '2026-06-12,2026-06-13']))
            ->assertOk()
            ->assertSee('Tertutup hasil potong')
            ->assertSee('Tertutup di penjahit')
            ->viewData('plan');

        $row = $plan->rows->firstWhere('sku', 'Helena 3');
        // Stok 0. JX01 (8 Juni, tidak dipilih) memakai 1 WIP dulu; sisa 1 WIP untuk 12 Juni, 13 Juni kurang 1.
        $this->assertSame(2, $row['needed']);
        $this->assertSame(0, $row['covered']);
        $this->assertSame(1, $row['wip_warehouse']);
        $this->assertSame(1, $row['wip_tailor']);
        $this->assertSame(1, $row['from_wip']);
        // Hasil potong di gudang dipakai dulu (oleh JX01), jadi 12 Juni ditutup dari penjahit.
        $this->assertSame(0, $row['from_warehouse']);
        $this->assertSame(1, $row['from_tailor']);
        $this->assertSame(2, $row['short_stock']);
        $this->assertSame(1, $row['short']);
        $this->assertSame(['2026-06-12' => 0, '2026-06-13' => 1], $row['short_days']);
        $this->assertSame(1, $plan->totals['from_wip']);

        $this->actingAs($this->admin)
            ->get(route('admin.orders.deadlines.production.excel', ['tanggal' => '2026-06-12,2026-06-13']))->assertOk();
    }

    public function test_production_plan_exports_excel_and_pdf(): void
    {
        $query = ['tanggal' => '2026-06-12,2026-06-13'];

        $excel = $this->actingAs($this->admin)->get(route('admin.orders.deadlines.production.excel', $query))->assertOk();
        $this->assertStringContainsString('rencana-produksi-2026-06-12-sd-2026-06-13.xlsx', $excel->headers->get('content-disposition'));

        $pdf = $this->actingAs($this->admin)->get(route('admin.orders.deadlines.production.pdf', $query))->assertOk();
        $this->assertSame('application/pdf', $pdf->headers->get('content-type'));
    }
}
