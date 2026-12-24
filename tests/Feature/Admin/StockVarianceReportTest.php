<?php

namespace Tests\Feature\Admin;

use App\Models\Outbound;
use App\Models\Product;
use App\Models\ProductGroup;
use App\Models\Role;
use App\Models\StockAdjustment;
use App\Models\StockMovement;
use App\Models\StockOpname;
use App\Models\User;
use App\Services\StockVarianceService;
use App\Support\StockVarianceFilters;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Laporan Stok > Barang Sering Selisih: SKU yang stok sistemnya berkali-kali
 * tidak cocok dengan rak. Dalam unit saja, tanpa harga.
 */
class StockVarianceReportTest extends TestCase
{
    use RefreshDatabase;

    protected User $owner;

    protected ProductGroup $group;

    protected Product $medium;

    protected Product $large;

    protected Product $hat;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->owner = User::where('email', 'admin@cheery.test')->firstOrFail();
        config(['cache.default' => 'array']);

        $this->group = ProductGroup::create(['name' => 'Kaos Polos', 'unit' => 'pcs', 'option1_name' => 'Ukuran']);
        $this->medium = $this->product('KAOS-M', 'Kaos Polos M', 'A-01', ['product_group_id' => $this->group->id, 'option1' => 'M']);
        $this->large = $this->product('KAOS-L', 'Kaos Polos L', 'A-01', ['product_group_id' => $this->group->id, 'option1' => 'L']);
        $this->hat = $this->product('TOPI-01', 'Topi Hitam', 'B-02');
    }

    private function product(string $sku, string $name, ?string $location, array $extra = []): Product
    {
        return Product::create($extra + [
            'sku' => $sku, 'name' => $name, 'unit' => 'pcs', 'location' => $location, 'cost' => 50000,
        ]);
    }

    /** @param  array<int, array{0: Product, 1: int, 2: int}>  $lines  barang, sistem, hitung */
    private function opname(string $date, array $lines, ?User $counter = null): StockOpname
    {
        $opname = StockOpname::create([
            'code' => StockOpname::nextCode(), 'date' => $date, 'scope' => StockOpname::SCOPE_ALL,
            'status' => StockOpname::STATUS_POSTED, 'posted_at' => $date.' 10:00:00',
            'approved_by' => $this->owner->id, 'user_id' => $this->owner->id,
        ]);

        foreach ($lines as [$product, $system, $counted]) {
            $opname->items()->create([
                'product_id' => $product->id, 'system_quantity' => $system, 'counted_quantity' => $counted,
                'counted_at' => $date.' 09:00:00', 'counted_by' => ($counter ?? $this->owner)->id,
                'applied_difference' => $counted - $system,
            ]);
        }

        return $opname;
    }

    private function adjustment(string $date, Product $product, int $difference, string $reason, string $bucket = 'good', ?string $note = null): StockAdjustment
    {
        $adjustment = StockAdjustment::create([
            'code' => StockAdjustment::nextCode(), 'date' => $date, 'bucket' => $bucket, 'reason' => $reason,
            'note' => $note, 'status' => StockAdjustment::STATUS_POSTED, 'posted_at' => $date.' 11:00:00',
            'user_id' => $this->owner->id,
        ]);
        $adjustment->items()->create([
            'product_id' => $product->id, 'system_quantity' => 10, 'actual_quantity' => 10 + $difference,
            'applied_difference' => $difference,
        ]);

        return $adjustment;
    }

    private function phantom(string $at, Product $missing, Product $replacement, int $quantity = 1): void
    {
        $outbound = Outbound::create([
            'code' => Outbound::nextCode(), 'date' => substr($at, 0, 10), 'type' => Outbound::TYPE_MARKETPLACE,
            'recipient' => 'Andi', 'tracking_number' => 'JX'.random_int(100000, 999999), 'status' => Outbound::STATUS_DRAFT,
        ]);
        $outbound->items()->create([
            'product_id' => $replacement->id, 'quantity' => $quantity, 'scanned_quantity' => $quantity,
            'substituted_from_id' => $missing->id, 'substitution_reason' => 'stok_habis',
            'substituted_by' => $this->owner->id, 'substituted_at' => $at,
        ]);
    }

    private function filters(): StockVarianceFilters
    {
        return StockVarianceFilters::default();
    }

    public function test_rows_combine_opname_adjustments_and_phantom_stock_per_sku(): void
    {
        $day = now()->subDays(10)->toDateString();
        $this->opname($day, [[$this->hat, 10, 7], [$this->medium, 5, 5]]);
        $this->adjustment($day, $this->hat, -2, 'Barang hilang');
        $this->adjustment($day, $this->hat, 1, 'Barang ditemukan kembali', note: StockVarianceService::EDIT_STOCK_NOTE.' — ketemu');
        $this->phantom(now()->subDays(2)->toDateTimeString(), $this->hat, $this->medium, 2);

        // Bukan selisih: barang rusak dan saldo rusak.
        $this->adjustment($day, $this->hat, -4, 'Barang rusak / kedaluwarsa');
        $this->adjustment($day, $this->hat, -4, 'Barang hilang', 'damaged');

        $rows = app(StockVarianceService::class)->rows($this->filters());

        $this->assertCount(1, $rows, 'KAOS-M cocok saat opname, jadi tidak masuk daftar.');
        $hat = $rows->first();
        $this->assertSame('TOPI-01', $hat->product->sku);
        $this->assertSame(4, $hat->events);
        $this->assertSame(5, $hat->short);
        $this->assertSame(1, $hat->surplus);
        $this->assertSame(1, $hat->phantom);
        $this->assertSame(2, $hat->phantom_units);
        $this->assertSame(1, $hat->edit_stock);
        $this->assertTrue($hat->rawan);
        $this->assertEqualsCanonicalizing(['opname', 'hilang', 'ditemukan', 'stok_hantu'], array_keys($hat->sources));
    }

    public function test_source_filter_narrows_events_and_external_sources_open_the_outside_tab(): void
    {
        $day = now()->subDays(10)->toDateString();
        $this->opname($day, [[$this->hat, 10, 7], [$this->medium, 10, 9]]);
        $this->adjustment($day, $this->large, -2, 'Barang hilang');
        $this->adjustment($day, $this->hat, 1, 'Barang ditemukan kembali', note: StockVarianceService::EDIT_STOCK_NOTE.' — ketemu');

        $service = app(StockVarianceService::class);
        $filtered = fn (string $source) => $service->rows(new StockVarianceFilters(
            now()->subDays(89)->startOfDay()->toImmutable(), now()->startOfDay()->toImmutable(), source: $source,
        ));

        $this->assertEqualsCanonicalizing(['TOPI-01', 'KAOS-M'], $filtered('opname')->pluck('product.sku')->all());
        $this->assertSame(['KAOS-L'], $filtered('hilang')->pluck('product.sku')->all());
        $this->assertSame(['TOPI-01'], $filtered('edit_stok')->pluck('product.sku')->all());
        $this->assertSame(1, $filtered('edit_stok')->first()->events);

        $this->actingAs($this->owner);
        $this->get(route('admin.reports.variance', ['sumber' => 'hilang']))
            ->assertOk()->assertSee('KAOS-L')->assertDontSee('TOPI-01');
        $this->get(route('admin.reports.variance', ['sumber' => 'hilang', 'tab' => 'luar']))
            ->assertOk()->assertSee('KAOS-L');
        $this->get(route('admin.reports.variance', ['sumber' => 'penerimaan']))
            ->assertOk()->assertSee('Tidak ada kiriman pemasok yang kurang')->assertDontSee('KAOS-L');
        $this->get(route('admin.reports.variance', ['sumber' => 'retur']))
            ->assertOk()->assertSee('Tidak ada retur yang tidak lengkap');
        $this->get(route('admin.reports.variance', ['sumber' => 'ngawur']))
            ->assertOk()->assertSee('TOPI-01')->assertSee('KAOS-L');
        $this->get(route('admin.reports.variance.export', ['sumber' => 'opname']))->assertOk()->assertDownload();
    }

    public function test_ratio_compares_shortage_with_units_sold(): void
    {
        $this->opname(now()->subDays(5)->toDateString(), [[$this->hat, 20, 17]]);

        $outbound = Outbound::create([
            'code' => Outbound::nextCode(), 'date' => now()->toDateString(), 'type' => Outbound::TYPE_REGULAR,
            'recipient' => 'Toko', 'status' => Outbound::STATUS_DRAFT,
        ]);
        StockMovement::create([
            'product_id' => $this->hat->id, 'type' => 'out', 'quantity' => 60, 'balance_after' => 0,
            'reference_type' => Outbound::class, 'reference_id' => $outbound->id, 'bucket' => 'good',
        ]);

        $row = app(StockVarianceService::class)->rows($this->filters())->first();

        $this->assertSame(60, $row->outgoing);
        $this->assertSame(5.0, $row->ratio);
        $this->assertFalse($row->rawan);
    }

    public function test_events_outside_the_period_are_ignored(): void
    {
        $this->opname(now()->subDays(120)->toDateString(), [[$this->hat, 10, 2]]);

        $this->assertTrue(app(StockVarianceService::class)->rows($this->filters())->isEmpty());
    }

    public function test_swapped_variants_in_the_same_opname_are_paired(): void
    {
        $this->opname(now()->subDays(3)->toDateString(), [
            [$this->medium, 10, 7],
            [$this->large, 10, 13],
            [$this->hat, 10, 13], // beda induk: bukan pasangan
        ]);

        $swaps = app(StockVarianceService::class)->swaps($this->filters());

        $this->assertCount(1, $swaps);
        $this->assertSame('KAOS-M', $swaps[0]->short->sku);
        $this->assertSame(3, $swaps[0]->short_qty);
        $this->assertSame('KAOS-L', $swaps[0]->surplus->sku);
    }

    public function test_summary_reports_opname_accuracy(): void
    {
        $day = now()->subDays(3)->toDateString();
        $this->opname($day, [[$this->medium, 10, 10], [$this->large, 4, 4], [$this->hat, 10, 9], [$this->product('X-1', 'X', null), 3, 3]]);

        $summary = app(StockVarianceService::class)->summary($this->filters());

        $this->assertSame(75.0, $summary['accuracy']);
        $this->assertSame(1, $summary['products']);
        $this->assertSame(1, $summary['short']);
    }

    public function test_page_tabs_render_without_prices(): void
    {
        $day = now()->subDays(3)->toDateString();
        $this->opname($day, [[$this->medium, 10, 7], [$this->large, 10, 13], [$this->hat, 10, 8]]);
        $this->phantom(now()->subDay()->toDateTimeString(), $this->hat, $this->medium);

        $this->actingAs($this->owner);

        $this->get(route('admin.reports.variance'))
            ->assertOk()
            ->assertSee('Barang Sering Selisih')
            ->assertSee('TOPI-01')
            ->assertSee('Stok habis di QC')
            ->assertSee('Buat opname dari daftar ini')
            ->assertDontSee('Rp ')
            ->assertDontSee('50.000');

        $this->get(route('admin.reports.variance', ['tab' => 'tertukar']))->assertOk()->assertSee('KAOS-L');
        $this->get(route('admin.reports.variance', ['tab' => 'rak']))->assertOk()->assertSee('A-01')->assertSee('B-02');
        $this->get(route('admin.reports.variance', ['tab' => 'petugas']))->assertOk()->assertSee($this->owner->name);
        $this->get(route('admin.reports.variance', ['view' => 'hantu']))->assertOk()->assertSee('TOPI-01')->assertDontSee('KAOS-L');
        $this->get(route('admin.reports.variance', ['location' => 'B-02']))->assertOk()->assertSee('TOPI-01')->assertDontSee('KAOS-M');

        $this->get(route('admin.reports.variance.show', $this->hat))
            ->assertOk()
            ->assertSee('Hitung ulang (opname)')
            ->assertDontSee('Rp ');
    }

    public function test_exports_download(): void
    {
        $this->opname(now()->subDays(3)->toDateString(), [[$this->hat, 10, 8]]);
        $this->actingAs($this->owner);

        $this->get(route('admin.reports.variance.export'))->assertOk()->assertDownload();
        $this->get(route('admin.reports.variance.pdf'))->assertOk()->assertDownload();
    }

    public function test_selected_skus_become_a_draft_opname(): void
    {
        $this->hat->forceFill(['stock' => 12])->save();
        $bundle = Product::create(['sku' => 'PAKET-1', 'name' => 'Paket', 'unit' => 'pcs', 'type' => Product::TYPE_BUNDLE]);

        $this->actingAs($this->owner)
            ->post(route('admin.reports.variance.opname'), ['product_ids' => [$this->hat->id, $this->medium->id, $bundle->id]])
            ->assertRedirect();

        $opname = StockOpname::latest('id')->firstOrFail();
        $this->assertTrue($opname->isDraft());
        $this->assertSame(StockOpname::SCOPE_SELECTION, $opname->scope);
        $this->assertSame('2 SKU dari Barang Sering Selisih', $opname->scopeLabel());
        $this->assertEqualsCanonicalizing([$this->hat->id, $this->medium->id], $opname->items()->pluck('product_id')->all());
        $this->assertSame(12, (int) $opname->items()->where('product_id', $this->hat->id)->value('system_quantity'));
    }

    public function test_dashboard_warns_about_recent_rawan_skus(): void
    {
        foreach ([20, 10, 2] as $daysAgo) {
            $this->opname(now()->subDays($daysAgo)->toDateString(), [[$this->hat, 10, 9]]);
        }

        $this->actingAs($this->owner)
            ->get(route('admin.dashboard'))
            ->assertOk()
            ->assertSee('1 barang sering selisih');
    }

    public function test_staff_without_report_access_is_refused(): void
    {
        $role = Role::create(['name' => 'Kosong', 'slug' => 'kosong']);
        $user = User::factory()->create(['role_id' => $role->id]);

        $this->actingAs($user)->get(route('admin.reports.variance'))->assertForbidden();
        $this->actingAs($user)->post(route('admin.reports.variance.opname'), ['product_ids' => [$this->hat->id]])->assertForbidden();
    }
}
