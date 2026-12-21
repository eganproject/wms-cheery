<?php

namespace App\Models;

use App\Models\Concerns\GeneratesDocumentCode;
use App\Models\Concerns\FiltersByDate;
use App\Models\Concerns\HasApprovalWorkflow;
use App\Models\Concerns\LogsActivity;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Inbound extends Model
{
    use FiltersByDate, GeneratesDocumentCode, HasApprovalWorkflow, LogsActivity;

    public const STATUS_DRAFT = 'draft';

    public const STATUS_POSTED = 'posted';

    protected $fillable = [
        'code',
        'date',
        'supplier_id',
        'sewing_batch_id',
        'reference',
        'note',
        'status',
        'posted_at',
        'user_id',
        'submitted_at',
        'submitted_by',
        'approved_at',
        'approved_by',
        'rejected_at',
        'rejected_by',
        'rejection_reason',
    ];

    protected function casts(): array
    {
        return [
            'date' => 'date',
            'posted_at' => 'datetime',
            'submitted_at' => 'datetime',
            'approved_at' => 'datetime',
            'rejected_at' => 'datetime',
        ];
    }

    public function items(): HasMany
    {
        return $this->hasMany(InboundItem::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    /** Batch WIP Jahit yang diterima lewat dokumen ini (opsional). */
    public function sewingBatch(): BelongsTo
    {
        return $this->belongsTo(SewingBatch::class);
    }

    public function isDraft(): bool
    {
        return $this->status === self::STATUS_DRAFT;
    }

    public function isPosted(): bool
    {
        return $this->status === self::STATUS_POSTED;
    }

    public function totalQuantity(): int
    {
        return (int) $this->items->sum('quantity');
    }

    public function scopeSearch(Builder $query, ?string $term): Builder
    {
        return $query->when($term, function (Builder $query, string $term) {
            $query->where(function (Builder $query) use ($term) {
                $query->where('code', 'like', "%{$term}%")
                    ->orWhere('reference', 'like', "%{$term}%")
                    ->orWhereHas('supplier', fn (Builder $supplier) => $supplier->where('name', 'like', "%{$term}%"))
                    // Kode jahit (JHT-) atau kode cutting (CT-) dari batch penjahit.
                    ->orWhereHas('sewingBatch', fn (Builder $batch) => $batch->where('code', 'like', "%{$term}%")
                        ->orWhereHas('cutting', fn (Builder $cutting) => $cutting->where('code', 'like', "%{$term}%")));
            });
        });
    }

    /**
     * Nomor dokumen berikutnya, contoh: IN-202608-0007.
     */
    protected static function codePrefix(): string
    {
        return 'IN-'.now()->format('Ym').'-';
    }

    protected function postedLabel(): string
    {
        return 'Diposting';
    }
}
