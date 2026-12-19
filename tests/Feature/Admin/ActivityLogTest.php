<?php

namespace Tests\Feature\Admin;

use App\Models\ActivityLog;
use App\Models\AppSetting;
use App\Models\Outbound;
use App\Models\Permission;
use App\Models\Product;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Riwayat Perubahan: siapa mengubah data apa dan kapan.
 */
class ActivityLogTest extends TestCase
{
    use RefreshDatabase;

    protected User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolePermissionSeeder::class);
        $this->owner = User::where('email', 'admin@cheery.test')->firstOrFail();
        config(['cache.default' => 'array']);
    }

    private function product(array $attributes = []): Product
    {
        return Product::create($attributes + [
            'sku' => 'KAOS-01',
            'name' => 'Kaos Polos',
            'unit' => 'pcs',
            'min_stock' => 5,
            'cost' => 25000,
        ]);
    }

    public function test_product_create_update_delete_are_logged_with_user_and_changes(): void
    {
        $this->actingAs($this->owner);

        $product = $this->product();
        $product->update(['cost' => 30000, 'location' => 'A-01', 'min_stock' => 5]);
        $product->delete();

        $logs = ActivityLog::where('subject_type', Product::class)->orderBy('id')->get();

        $this->assertSame(['created', 'updated', 'deleted'], $logs->pluck('event')->all());
        $this->assertSame($this->owner->id, $logs[0]->user_id);
        $this->assertSame($this->owner->name, $logs[0]->user_name);
        $this->assertSame('KAOS-01 · Kaos Polos', $logs[0]->subject_label);
        $this->assertSame('KAOS-01', $logs[0]->changes['sku']);

        // Hanya kolom yang benar-benar berubah; 5 → 5 bukan perubahan.
        $this->assertEqualsCanonicalizing(['cost', 'location'], array_keys($logs[1]->changes));
        $this->assertEquals([25000, 30000], array_map('floatval', $logs[1]->changes['cost']));
        $this->assertSame([null, 'A-01'], $logs[1]->changes['location']);

        // Isi data terhapus disimpan supaya tetap bisa dilihat.
        $this->assertSame('Kaos Polos', $logs[2]->changes['name']);
    }

    public function test_stock_counter_changes_are_not_logged(): void
    {
        $product = $this->product();
        $before = ActivityLog::count();

        $product->forceFill(['stock' => 40])->save();

        $this->assertSame($before, ActivityLog::count());
    }

    public function test_password_change_is_logged_without_the_value(): void
    {
        $user = User::factory()->create(['password' => 'rahasia-lama']);
        $user->update(['password' => 'rahasia-baru']);

        $log = ActivityLog::where('subject_type', User::class)->where('event', 'updated')->latest('id')->firstOrFail();

        $this->assertSame([ActivityLog::MASKED, ActivityLog::MASKED], $log->changes['password']);
        $this->assertStringNotContainsString('rahasia', json_encode(ActivityLog::all()->toArray()));
    }

    public function test_marketplace_outbounds_are_only_logged_when_deleted(): void
    {
        $outbound = Outbound::create([
            'code' => Outbound::nextCode(),
            'date' => now()->toDateString(),
            'type' => Outbound::TYPE_MARKETPLACE,
            'recipient' => 'Andi',
            'tracking_number' => 'JX123',
            'status' => 'draft',
        ]);
        $outbound->update(['note' => 'scan']);

        $this->assertSame(0, ActivityLog::where('subject_type', Outbound::class)->count());

        $outbound->delete();

        $this->assertSame(['deleted'], ActivityLog::where('subject_type', Outbound::class)->pluck('event')->all());
    }

    public function test_app_setting_with_text_key_is_logged(): void
    {
        AppSetting::put(AppSetting::NORMAL_SHIP_DAYS, '3');

        $log = ActivityLog::where('subject_type', AppSetting::class)->latest('id')->firstOrFail();

        $this->assertNull($log->subject_id);
        $this->assertSame('Batas kirim pesanan normal (hari)', $log->subject_label);
    }

    public function test_role_permission_changes_are_logged_by_name(): void
    {
        $role = Role::where('slug', 'staff-gudang')->firstOrFail();
        $current = $role->permissions()->pluck('permissions.id')->all();
        $added = Permission::where('slug', 'users.view')->firstOrFail();

        $this->actingAs($this->owner)
            ->put(route('admin.permissions.update'), [
                'role_id' => $role->id,
                'permissions' => [...$current, $added->id],
            ])
            ->assertRedirect();

        $log = ActivityLog::where('event', ActivityLog::EVENT_PERMISSIONS)->latest('id')->firstOrFail();

        $this->assertSame($role->id, $log->subject_id);
        $this->assertSame([$added->name], $log->changes['Ditambah']);
        $this->assertArrayNotHasKey('Dicabut', $log->changes);
    }

    public function test_web_login_and_failed_login_are_logged(): void
    {
        $user = User::factory()->create(['password' => 'sandi-benar']);

        $this->post('/login', ['email' => $user->email, 'password' => 'salah']);
        $this->post('/login', ['email' => $user->email, 'password' => 'sandi-benar']);

        $failed = ActivityLog::where('event', ActivityLog::EVENT_LOGIN_FAILED)->firstOrFail();
        $this->assertNull($failed->user_id);
        $this->assertSame($user->id, $failed->subject_id);
        $this->assertStringContainsString($user->email, $failed->description);

        $login = ActivityLog::where('event', ActivityLog::EVENT_LOGIN)->firstOrFail();
        $this->assertSame($user->id, $login->user_id);
        $this->assertSame(ActivityLog::SOURCE_WEB, $login->source);
    }

    public function test_page_shows_changes_with_readable_values(): void
    {
        $this->actingAs($this->owner);
        $product = $this->product();
        $product->update(['cost' => 30000, 'is_active' => false]);

        $this->get(route('admin.activity-logs.index'))
            ->assertOk()
            ->assertSee('Riwayat Perubahan')
            ->assertSee('KAOS-01 · Kaos Polos')
            ->assertSee('Harga Modal')
            ->assertSee('Rp 25.000')
            ->assertSee('Rp 30.000')
            ->assertSee('Tidak')
            ->assertSee(route('admin.products.show', $product), false);
    }

    public function test_page_filters_one_subject_across_all_dates(): void
    {
        $this->actingAs($this->owner);
        $first = $this->product();
        $other = $this->product(['sku' => 'KEMEJA-01', 'name' => 'Kemeja']);
        ActivityLog::where('subject_id', $first->id)->update(['created_at' => now()->subMonths(2)]);

        $this->get(route('admin.activity-logs.index', ['jenis' => 'Product', 'id' => $first->id]))
            ->assertOk()
            ->assertSee('KAOS-01 · Kaos Polos')
            ->assertDontSee('KEMEJA-01 · Kemeja')
            ->assertSee('Lihat semua data');

        // Tanpa saringan data, bawaannya hari ini saja.
        $this->get(route('admin.activity-logs.index'))
            ->assertOk()
            ->assertSee('KEMEJA-01 · Kemeja')
            ->assertDontSee('KAOS-01 · Kaos Polos');

        $this->get(route('admin.products.show', $other))->assertSee('Riwayat');
    }

    public function test_login_rows_are_hidden_by_default_but_listed_under_account_history(): void
    {
        ActivityLog::record(ActivityLog::EVENT_LOGIN, $this->owner, user: $this->owner, label: 'Masuk-Test');

        $this->actingAs($this->owner)
            ->get(route('admin.activity-logs.index'))
            ->assertDontSee('Masuk-Test');

        $this->actingAs($this->owner)
            ->get(route('admin.activity-logs.index', ['aksi' => 'akun']))
            ->assertSee('Masuk-Test');
    }

    public function test_only_permitted_roles_can_open_page(): void
    {
        $admin = User::factory()->create(['role_id' => Role::where('slug', 'admin')->value('id')]);

        $this->actingAs($admin)->get(route('admin.activity-logs.index'))->assertForbidden();
        $this->actingAs($this->owner)->get(route('admin.activity-logs.index'))->assertOk();
    }

    public function test_logging_can_be_switched_off_temporarily(): void
    {
        $before = ActivityLog::count();

        ActivityLog::withoutLogging(fn () => $this->product());

        $this->assertSame($before, ActivityLog::count());
        $this->assertTrue(ActivityLog::enabled());
    }
}
