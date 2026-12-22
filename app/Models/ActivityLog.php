<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Throwable;

/**
 * Satu baris riwayat perubahan: siapa melakukan apa, pada data apa, kapan.
 *
 * Dicatat otomatis oleh trait LogsActivity untuk data penting (barang, dokumen
 * stok, pengguna, pengaturan), ditambah catatan manual untuk hal yang tidak
 * lewat model, misalnya hak akses role atau ubah massal batas kirim.
 */
class ActivityLog extends Model
{
    public const UPDATED_AT = null;

    public const EVENT_CREATED = 'created';

    public const EVENT_UPDATED = 'updated';

    public const EVENT_DELETED = 'deleted';

    public const EVENT_PERMISSIONS = 'permissions';

    public const EVENT_BULK = 'bulk';

    public const EVENT_LOGIN = 'login';

    public const EVENT_LOGOUT = 'logout';

    public const EVENT_LOGIN_FAILED = 'login_failed';

    public const SOURCE_WEB = 'web';

    public const SOURCE_ANDROID = 'android';

    public const SOURCE_SYSTEM = 'sistem';

    /** Nilai sensitif tidak pernah disimpan, hanya ditandai berubah. */
    public const MASKED = '••••••';

    public const EVENTS = [
        self::EVENT_CREATED => ['label' => 'Tambah', 'variant' => 'success', 'icon' => 'plus'],
        self::EVENT_UPDATED => ['label' => 'Ubah', 'variant' => 'info', 'icon' => 'pencil'],
        self::EVENT_DELETED => ['label' => 'Hapus', 'variant' => 'danger', 'icon' => 'trash'],
        self::EVENT_PERMISSIONS => ['label' => 'Hak akses', 'variant' => 'warning', 'icon' => 'key'],
        self::EVENT_BULK => ['label' => 'Ubah massal', 'variant' => 'info', 'icon' => 'list'],
        self::EVENT_LOGIN => ['label' => 'Masuk', 'variant' => 'neutral', 'icon' => 'login'],
        self::EVENT_LOGOUT => ['label' => 'Keluar', 'variant' => 'neutral', 'icon' => 'logout'],
        self::EVENT_LOGIN_FAILED => ['label' => 'Gagal masuk', 'variant' => 'danger', 'icon' => 'lock'],
    ];

    /**
     * Nama jenis data dalam bahasa pengguna, plus halaman detailnya bila ada.
     *
     * @var array<class-string, array{label: string, route?: string}>
     */
    public const SUBJECTS = [
        Product::class => ['label' => 'Barang', 'route' => 'admin.products.show'],
        ProductGroup::class => ['label' => 'Induk Barang'],
        ProductBundleItem::class => ['label' => 'Isi Paket Bundling'],
        Supplier::class => ['label' => 'Pemasok'],
        Fabric::class => ['label' => 'Jenis Kain', 'route' => 'admin.fabrics.show'],
        Inbound::class => ['label' => 'Barang Masuk', 'route' => 'admin.inbounds.show'],
        Outbound::class => ['label' => 'Barang Keluar', 'route' => 'admin.outbounds.show'],
        ReturnReceipt::class => ['label' => 'Retur', 'route' => 'admin.returns.show'],
        StockOpname::class => ['label' => 'Stok Opname', 'route' => 'admin.opnames.show'],
        StockAdjustment::class => ['label' => 'Penyesuaian Stok', 'route' => 'admin.adjustments.show'],
        DamagedDisposal::class => ['label' => 'Barang Rusak', 'route' => 'admin.disposals.show'],
        FabricReceipt::class => ['label' => 'Kain Masuk', 'route' => 'admin.fabric-receipts.show'],
        FabricOpname::class => ['label' => 'Opname Kain', 'route' => 'admin.fabric-opnames.show'],
        FabricLoss::class => ['label' => 'Kain Reject/Hilang', 'route' => 'admin.fabric-losses.show'],
        FabricCutting::class => ['label' => 'Cutting'],
        SewingBatch::class => ['label' => 'Batch Jahit'],
        ShipmentImport::class => ['label' => 'Import Resi', 'route' => 'admin.imports.show'],
        ShipmentOrder::class => ['label' => 'Pesanan'],
        ProductPoPeriod::class => ['label' => 'Lama PO'],
        User::class => ['label' => 'Pengguna', 'route' => 'admin.users.show'],
        Role::class => ['label' => 'Role'],
        Employee::class => ['label' => 'Karyawan'],
        JobPosition::class => ['label' => 'Jabatan'],
        WorkShift::class => ['label' => 'Jam Kerja'],
        Holiday::class => ['label' => 'Hari Libur'],
        AttendanceLeave::class => ['label' => 'Izin, Sakit & Cuti'],
        AttendanceLocation::class => ['label' => 'Lokasi Absen'],
        AttendanceDevice::class => ['label' => 'Mesin Absen'],
        StockApiAllowedIp::class => ['label' => 'IP API Stok'],
        MobileAppRelease::class => ['label' => 'Versi Aplikasi Android'],
        AppSetting::class => ['label' => 'Pengaturan'],
    ];

    /** Nama kolom yang sering muncul, supaya tidak tampil sebagai nama teknis. */
    public const FIELD_LABELS = [
        'sku' => 'SKU',
        'barcode' => 'Barcode',
        'name' => 'Nama',
        'code' => 'Kode',
        'category' => 'Kategori',
        'unit' => 'Satuan',
        'location' => 'Lokasi Rak',
        'min_stock' => 'Stok Minimum',
        'cost' => 'Harga Modal',
        'is_active' => 'Aktif',
        'type' => 'Jenis',
        'product_group_id' => 'Induk Barang',
        'product_id' => 'Barang',
        'option1' => 'Varian 1',
        'option2' => 'Varian 2',
        'option1_name' => 'Nama Varian 1',
        'option2_name' => 'Nama Varian 2',
        'image_path' => 'Gambar',
        'description' => 'Keterangan',
        'quantity' => 'Jumlah',
        'email' => 'Email',
        'phone' => 'Telepon',
        'password' => 'Sandi',
        'role_id' => 'Role',
        'is_super_admin' => 'Super Admin',
        'slug' => 'Kode Role',
        'date' => 'Tanggal',
        'status' => 'Status',
        'note' => 'Catatan',
        'reference' => 'Referensi',
        'supplier_id' => 'Pemasok',
        'recipient' => 'Penerima',
        'sender' => 'Pengirim',
        'tracking_number' => 'No. Resi',
        'marketplace' => 'Marketplace',
        'reason' => 'Alasan',
        'sale_amount' => 'Nilai Penjualan',
        'posted_at' => 'Diposting',
        'submitted_at' => 'Diajukan',
        'approved_at' => 'Disetujui',
        'approved_by' => 'Disetujui oleh',
        'rejected_at' => 'Ditolak',
        'rejection_reason' => 'Alasan Ditolak',
        'reversed_at' => 'Dibatalkan',
        'cancelled_at' => 'Dibatalkan',
        'cancellation_reason' => 'Alasan Batal',
        'ship_by' => 'Batas Kirim',
        'ship_by_source' => 'Sumber Batas Kirim',
        'is_priority' => 'Prioritas',
        'is_preorder' => 'Pre Order',
        'filename' => 'Nama Berkas',
        'order_count' => 'Jumlah Resi',
        'contact_name' => 'Kontak',
        'address' => 'Alamat',
        'is_tailor' => 'Penjahit',
        'color' => 'Warna',
        'fabric_id' => 'Kain',
        'job_position_id' => 'Jabatan',
        'work_shift_id' => 'Jam Kerja',
        'user_id' => 'Pengguna',
        'machine_pin' => 'PIN Mesin',
        'attendance_method' => 'Metode Absen',
        'joined_at' => 'Tanggal Masuk',
        'position' => 'Posisi',
        'starts_at' => 'Mulai',
        'days' => 'Hari',
        'value' => 'Nilai',
        'key' => 'Pengaturan',
        'ip_address' => 'Alamat IP',
        'version_code' => 'Kode Versi',
        'version_name' => 'Versi',
        'is_required' => 'Wajib Update',
        'scope' => 'Cakupan',
        'action' => 'Tindakan',
        'start_date' => 'Mulai',
        'end_date' => 'Sampai',
        'start_time' => 'Jam Masuk',
        'end_time' => 'Jam Pulang',
    ];

    /** Kunci pengaturan aplikasi dalam bahasa pengguna. */
    public const SETTING_LABELS = [
        AppSetting::NORMAL_SHIP_DAYS => 'Batas kirim pesanan normal (hari)',
        AppSetting::ATTENDANCE_REQUIRE_SELFIE => 'Absen HP wajib selfie',
        AppSetting::ATTENDANCE_ALLOW_OUTSIDE => 'Absen di luar radius diterima',
        AppSetting::ATTENDANCE_DEFAULT_METHOD => 'Metode absen bawaan',
        AppSetting::MARKETPLACE_FEES => 'Potongan marketplace',
        AppSetting::SUPPLIER_RETURN_ALERT_DAYS => 'Batas hari retur ke pemasok',
    ];

    /** Dimatikan sementara lewat withoutLogging(), mis. saat reset data. */
    protected static bool $enabled = true;

    protected $fillable = [
        'user_id', 'user_name', 'event', 'subject_type', 'subject_id', 'subject_label',
        'description', 'changes', 'source', 'ip', 'created_at',
    ];

    protected function casts(): array
    {
        return [
            'changes' => 'array',
            'created_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Catat satu kejadian. Tidak pernah melempar galat: gagal mencatat
     * riwayat tidak boleh menggagalkan pekerjaan yang sebenarnya.
     *
     * @param  array<string, mixed>|null  $changes
     */
    public static function record(
        string $event,
        ?Model $subject = null,
        ?string $description = null,
        ?array $changes = null,
        ?User $user = null,
        ?string $label = null,
    ): ?self {
        if (! static::$enabled) {
            return null;
        }

        try {
            $user ??= static::currentUser();
            $request = app()->bound('request') ? request() : null;
            // Perintah artisan tidak punya rute; permintaan web/API selalu punya.
            $hasRequest = $request !== null && $request->route() !== null;

            return static::query()->create([
                'user_id' => $user?->getKey(),
                'user_name' => $user?->name,
                'event' => $event,
                'subject_type' => $subject ? $subject::class : null,
                // Pengaturan aplikasi berkunci teks; namanya sudah ada di label.
                'subject_id' => is_numeric($subject?->getKey()) ? (int) $subject->getKey() : null,
                'subject_label' => $label !== null ? Str::limit($label, 250, '') : ($subject ? static::labelFor($subject) : null),
                'description' => $description !== null ? Str::limit($description, 250, '…') : null,
                'changes' => $changes ?: null,
                'source' => match (true) {
                    ! $hasRequest => self::SOURCE_SYSTEM,
                    $request->is('api/mobile/*') => self::SOURCE_ANDROID,
                    default => self::SOURCE_WEB,
                },
                'ip' => $hasRequest ? $request->ip() : null,
                'created_at' => now(),
            ]);
        } catch (Throwable $e) {
            report($e);

            return null;
        }
    }

    /**
     * Catat hasil sync hak akses sebuah role: izin yang ditambah dan dicabut.
     *
     * @param  array{attached?: array<int>, detached?: array<int>}  $sync
     */
    public static function recordPermissionSync(Role $role, array $sync): void
    {
        $attached = $sync['attached'] ?? [];
        $detached = $sync['detached'] ?? [];

        if ($attached === [] && $detached === []) {
            return;
        }

        $names = Permission::query()->whereIn('id', [...$attached, ...$detached])->pluck('name', 'id');
        $list = fn (array $ids) => collect($ids)->map(fn ($id) => $names[$id] ?? '#'.$id)->values()->all();

        static::record(self::EVENT_PERMISSIONS, $role, changes: array_filter([
            'Ditambah' => $list($attached),
            'Dicabut' => $list($detached),
        ]), description: count($attached).' izin ditambah, '.count($detached).' izin dicabut');
    }

    /**
     * Jalankan tanpa mencatat riwayat (reset data, seeder, perbaikan massal).
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    public static function withoutLogging(callable $callback): mixed
    {
        $previous = static::$enabled;
        static::$enabled = false;

        try {
            return $callback();
        } finally {
            static::$enabled = $previous;
        }
    }

    public static function enabled(): bool
    {
        return static::$enabled;
    }

    protected static function currentUser(): ?User
    {
        try {
            $user = Auth::user();
        } catch (Throwable) {
            return null;
        }

        return $user instanceof User ? $user : null;
    }

    public static function labelFor(Model $model): string
    {
        if (method_exists($model, 'activityLabel')) {
            return (string) $model->activityLabel();
        }

        return '#'.$model->getKey();
    }

    public function eventMeta(): array
    {
        return self::EVENTS[$this->event] ?? ['label' => Str::headline($this->event), 'variant' => 'neutral', 'icon' => 'circle'];
    }

    public function subjectTypeLabel(): ?string
    {
        if ($this->subject_type === null) {
            return null;
        }

        return self::SUBJECTS[$this->subject_type]['label'] ?? Str::headline(class_basename($this->subject_type));
    }

    /** Tautan ke halaman data yang diubah, bila datanya masih ada halamannya. */
    public function subjectUrl(): ?string
    {
        $route = self::SUBJECTS[$this->subject_type ?? '']['route'] ?? null;

        if ($route === null || $this->subject_id === null || $this->event === self::EVENT_DELETED || ! Route::has($route)) {
            return null;
        }

        try {
            return route($route, $this->subject_id);
        } catch (Throwable) {
            return null;
        }
    }

    public static function fieldLabel(string $field, ?string $subjectType = null): string
    {
        return self::FIELD_LABELS[$field] ?? Str::of($field)->replace('_', ' ')->ucfirst()->value();
    }

    public function sourceLabel(): ?string
    {
        return match ($this->source) {
            self::SOURCE_ANDROID => 'Aplikasi Android',
            self::SOURCE_SYSTEM => 'Sistem',
            self::SOURCE_WEB => 'Web',
            default => null,
        };
    }
}
