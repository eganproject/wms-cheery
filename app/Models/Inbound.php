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

    /** Dokumen yang memuat barang dari pemasok ini (di baris mana pun). */
    public function scopeFromSupplier(Builder $query, int $supplierId): Builder
    {
        return $query->whereHas('items', fn (Builder $items) => $items->where('supplier_id', $supplierId));
    }

    /**
     * Baris dari lebih dari satu pemasok atau batch WIP Jahit. Butuh items.
     */
    public function isMixedSource(): bool
    {
        return $this->items
            ->map(fn (InboundItem $item) => ($item->supplier_id ?? '-').':'.($item->sewing_batch_id ?? '-'))
            ->unique()
            ->count() > 1;
    }

    /**
     * Baris dikelompokkan per asal (pemasok + batch), urut kemunculan.
     * Butuh items.supplier dan items.sewingBatch.
     *
     * @return \Illuminate\Support\Collection<int, array{supplier: ?Supplier, batch: ?SewingBatch, items: \Illuminate\Support\Collection<int, InboundItem>}>
     */
    public function sourceGroups(): \Illuminate\Support\Collection
    {
        return $this->items
            ->groupBy(fn (InboundItem $item) => ($item->supplier_id ?? '-').':'.($item->sewing_batch_id ?? '-'))
            ->map(fn ($items) => [
                'supplier' => $items->first()->supplier,
                'batch' => $items->first()->sewingBatch,
                'items' => $items->values(),
            ])
            ->values();
    }

    /**
     * Nama pemasok di dokumen ini, dari baris (dokumen campuran) atau header.
     * Butuh items.supplier bila sudah dimuat; selain itu memakai header.
     *
     * @return \Illuminate\Support\Collection<int, string>
     */
    public function supplierNames(): \Illuminate\Support\Collection
    {
        if ($this->relationLoaded('items') && $this->items->isNotEmpty() && $this->items->first()->relationLoaded('supplier')) {
            return $this->items->map(fn (InboundItem $item) => $item->supplier?->name)->filter()->unique()->values();
        }

        return collect([$this->supplier?->name])->filter()->values();
    }

    /**
     * Batch WIP Jahit di dokumen ini, dari baris (dokumen campuran) atau
     * header. Butuh items.sewingBatch bila sudah dimuat.
     *
     * @return \Illuminate\Support\Collection<int, SewingBatch>
     */
    public function batchList(): \Illuminate\Support\Collection
    {
        if ($this->relationLoaded('items') && $this->items->isNotEmpty() && $this->items->first()->relationLoaded('sewingBatch')) {
            return $this->items->pluck('sewingBatch')->filter()->unique('id')->values();
        }

        return collect([$this->sewingBatch])->filter()->values();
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
                        ->orWhereHas('cutting', fn (Builder $cutting) => $cutting->where('code', 'like', "%{$term}%")))
                    // Dokumen campuran: pemasok dan batch dicatat per baris.
                    ->orWhereHas('items', fn (Builder $items) => $items
                        ->whereHas('supplier', fn (Builder $supplier) => $supplier->where('name', 'like', "%{$term}%"))
                        ->orWhereHas('sewingBatch', fn (Builder $batch) => $batch->where('code', 'like', "%{$term}%")
                            ->orWhereHas('cutting', fn (Builder $cutting) => $cutting->where('code', 'like', "%{$term}%"))));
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
