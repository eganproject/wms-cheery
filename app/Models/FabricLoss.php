<?php

namespace App\Models;

use App\Models\Concerns\GeneratesDocumentCode;
use App\Models\Concerns\LogsActivity;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;

/**
 * Catatan kain reject (cacat) atau hilang.
 *
 * Tahap "gudang"/"opname": kain dikurangi dari sisa roll lewat mutasi
 * reject/lost (fabric_movement_id). Tahap "cutting": kain sudah keluar ke
 * cutting, stok roll tidak berubah; catatan ini memisahkan kain reject/hilang
 * dari kain terpakai cutting tersebut.
 */
class FabricLoss extends Model
{
    use GeneratesDocumentCode, LogsActivity;

    public const TYPE_REJECT = 'reject';

    public const TYPE_LOST = 'lost';

    public const TYPES = [
        self::TYPE_REJECT => 'Reject / Cacat',
        self::TYPE_LOST => 'Hilang',
    ];

    public const STAGE_WAREHOUSE = 'gudang';

    public const STAGE_CUTTING = 'cutting';

    public const STAGE_OPNAME = 'opname';

    public const STAGES = [
        self::STAGE_WAREHOUSE => 'Di gudang',
        self::STAGE_CUTTING => 'Di cutting',
        self::STAGE_OPNAME => 'Opname kain',
    ];

    /** Alasan per jenis. */
    public const REASONS = [
        self::TYPE_REJECT => [
            'cacat_tenun' => 'Cacat tenun / benang tarik',
            'noda' => 'Noda / kotor',
            'warna_belang' => 'Warna belang / luntur',
            'lubang' => 'Bolong / sobek',
            'salah_warna' => 'Salah warna / motif',
            'kurang_ukuran' => 'Panjang kurang dari label',
            'salah_potong' => 'Salah potong',
            'lainnya' => 'Lainnya',
        ],
        self::TYPE_LOST => [
            'tidak_ditemukan' => 'Roll tidak ditemukan',
            'hilang_cutting' => 'Hilang di cutting',
            'lainnya' => 'Lainnya',
        ],
    ];

    public const CLAIM_SUBMITTED = 'diajukan';

    public const CLAIMS = [
        self::CLAIM_SUBMITTED => 'Diklaim, menunggu pemasok',
        'diganti' => 'Diganti pemasok',
        'dipotong' => 'Potong tagihan',
        'ditolak' => 'Klaim ditolak',
    ];

    public const IMAGE_DISK = 'public';

    public const IMAGE_DIR = 'fabric-losses';

    protected $fillable = [
        'code', 'type', 'reason', 'stage', 'fabric_id', 'fabric_roll_id', 'fabric_cutting_id', 'fabric_movement_id',
        'supplier_id', 'quantity', 'date', 'note', 'image_path', 'claim_status', 'claim_note', 'claim_updated_at',
        'user_id', 'cancelled_at', 'cancelled_by',
    ];

    protected function casts(): array
    {
        return [
            'quantity' => 'float',
            'date' => 'date',
            'claim_updated_at' => 'datetime',
            'cancelled_at' => 'datetime',
        ];
    }

    /** KRH-202612-0001 */
    protected static function codePrefix(): string
    {
        return 'KRH-'.now()->format('Ym').'-';
    }

    public function fabric(): BelongsTo
    {
        return $this->belongsTo(Fabric::class);
    }

    public function roll(): BelongsTo
    {
        return $this->belongsTo(FabricRoll::class, 'fabric_roll_id');
    }

    public function cutting(): BelongsTo
    {
        return $this->belongsTo(FabricCutting::class, 'fabric_cutting_id');
    }

    public function movement(): BelongsTo
    {
        return $this->belongsTo(FabricMovement::class, 'fabric_movement_id');
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function canceller(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->whereNull('cancelled_at');
    }

    public function isCancelled(): bool
    {
        return $this->cancelled_at !== null;
    }

    public function isReject(): bool
    {
        return $this->type === self::TYPE_REJECT;
    }

    /** Mengurangi sisa roll (gudang/opname) atau hanya catatan di cutting. */
    public function reducesRoll(): bool
    {
        return $this->stage !== self::STAGE_CUTTING;
    }

    public function typeLabel(): string
    {
        return self::TYPES[$this->type] ?? $this->type;
    }

    public function stageLabel(): string
    {
        return self::STAGES[$this->stage] ?? $this->stage;
    }

    public function reasonLabel(): ?string
    {
        return $this->reason ? (self::REASONS[$this->type][$this->reason] ?? $this->reason) : null;
    }

    public function claimLabel(): string
    {
        return $this->claim_status ? (self::CLAIMS[$this->claim_status] ?? $this->claim_status) : 'Tidak diklaim';
    }

    public function claimVariant(): string
    {
        return match ($this->claim_status) {
            self::CLAIM_SUBMITTED => 'warning',
            'diganti', 'dipotong' => 'success',
            'ditolak' => 'danger',
            default => 'gray',
        };
    }

    public function getImageUrlAttribute(): ?string
    {
        return $this->image_path ? Storage::disk(self::IMAGE_DISK)->url($this->image_path) : null;
    }

    /** @return array<string, string> semua alasan, untuk filter. */
    public static function allReasons(): array
    {
        return collect(self::REASONS)->flatMap(fn ($reasons) => $reasons)->all();
    }
}
