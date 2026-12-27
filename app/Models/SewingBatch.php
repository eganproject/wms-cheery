<?php

namespace App\Models;

use App\Models\Concerns\GeneratesDocumentCode;
use App\Models\Concerns\LogsActivity;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;

/**
 * Batch hasil potong per varian. Tanpa penjahit = masih disimpan di gudang
 * ("Di Gudang"); setelah dikirim ke penjahit menjadi WIP Jahit. Berkurang
 * oleh penerimaan barang (yang sudah disetujui) yang merujuk batch ini;
 * selesai bila semua sudah diterima atau ditutup dengan alasan.
 */
class SewingBatch extends Model
{
    use GeneratesDocumentCode, LogsActivity;

    protected $fillable = [
        'code', 'fabric_cutting_id', 'supplier_id', 'date', 'sent_at', 'note', 'closed_at', 'close_reason', 'user_id',
    ];

    protected function casts(): array
    {
        return [
            'date' => 'date',
            'sent_at' => 'date',
            'closed_at' => 'datetime',
        ];
    }

    protected static function codePrefix(): string
    {
        return 'JHT-'.now()->format('Ym').'-';
    }

    public function cutting(): BelongsTo
    {
        return $this->belongsTo(FabricCutting::class, 'fabric_cutting_id');
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(SewingBatchItem::class);
    }

    /**
     * Penerimaan barang yang memuat batch ini. Dibaca dari baris penerimaan,
     * karena satu dokumen bisa menerima beberapa batch sekaligus.
     */
    public function inbounds(): BelongsToMany
    {
        return $this->belongsToMany(Inbound::class, 'inbound_items', 'sewing_batch_id', 'inbound_id')->distinct();
    }

    public function inboundItems(): HasMany
    {
        return $this->hasMany(InboundItem::class);
    }

    /**
     * Isi items_sum_quantity pada setiap penerimaan yang sudah dimuat lewat
     * inbounds, hanya menghitung baris milik batch itu (bukan seluruh dokumen).
     *
     * @param  iterable<SewingBatch>  $batches
     */
    public static function fillReceiptQuantities(iterable $batches): void
    {
        $batches = collect($batches);
        if ($batches->isEmpty()) {
            return;
        }

        $sums = InboundItem::query()
            ->whereIn('sewing_batch_id', $batches->pluck('id'))
            ->selectRaw('sewing_batch_id, inbound_id, SUM(quantity) AS total')
            ->groupBy('sewing_batch_id', 'inbound_id')
            ->get()
            ->mapWithKeys(fn ($row) => [$row->sewing_batch_id.':'.$row->inbound_id => (int) $row->total]);

        foreach ($batches as $batch) {
            foreach ($batch->inbounds as $inbound) {
                $inbound->setAttribute('items_sum_quantity', $sums[$batch->id.':'.$inbound->id] ?? 0);
            }
        }
    }

    /**
     * Pcs diterima per barang dari penerimaan yang sudah disetujui.
     *
     * @return Collection<int, int>
     */
    public function receivedByProduct(): Collection
    {
        return self::receivedFor([$this->id])->get($this->id, collect());
    }

    /**
     * Pcs diterima per batch per barang, untuk banyak batch sekaligus.
     *
     * @param  iterable<int>  $batchIds
     * @return Collection<int, Collection<int, int>>
     */
    public static function receivedFor(iterable $batchIds): Collection
    {
        return InboundItem::query()
            ->join('inbounds', 'inbounds.id', '=', 'inbound_items.inbound_id')
            ->whereIn('inbound_items.sewing_batch_id', collect($batchIds)->all())
            ->where('inbounds.status', Inbound::STATUS_POSTED)
            ->selectRaw('inbound_items.sewing_batch_id AS batch_id, inbound_items.product_id, SUM(inbound_items.quantity) AS received')
            ->groupBy('inbound_items.sewing_batch_id', 'inbound_items.product_id')
            ->get()
            ->groupBy('batch_id')
            ->map(fn ($rows) => $rows->mapWithKeys(fn ($row) => [(int) $row->product_id => (int) $row->received]));
    }

    /**
     * Sisa pcs per barang yang masih di penjahit (tidak pernah negatif).
     *
     * @param  Collection<int, int>|null  $received
     * @return Collection<int, int>
     */
    public function outstanding(?Collection $received = null): Collection
    {
        if ($this->closed_at) {
            return collect();
        }

        $received ??= $this->receivedByProduct();

        return $this->items
            ->mapWithKeys(fn (SewingBatchItem $item) => [$item->product_id => max(0, $item->quantity - (int) ($received[$item->product_id] ?? 0))])
            ->filter(fn (int $left) => $left > 0);
    }

    /** Diinput manual (saldo yang sudah berjalan), bukan dari Cutting. */
    public function isManual(): bool
    {
        return $this->fabric_cutting_id === null;
    }

    /** Nama barang induk dari cutting, atau dari barang pertama untuk batch manual. */
    public function productName(): string
    {
        if ($this->cutting) {
            return $this->cutting->productName();
        }

        $product = $this->items->first()?->product;

        return $product?->group?->name ?? $product?->name ?? 'Input manual';
    }

    /** Halaman untuk melihat batch: detail cutting-nya, atau daftar hasil potong. */
    public function url(): string
    {
        return $this->fabric_cutting_id
            ? route('admin.fabric-cuttings.show', $this->fabric_cutting_id).'#'.$this->code
            : route('admin.fabric-cuttings.index', ['lihat' => $this->inWarehouse() ? 'gudang' : 'jahit', 'status' => 'semua', 'search' => $this->code]);
    }

    /** Halaman info surat jalan ke penjahit (tanpa login, tautan bertanda tangan) untuk QR. */
    public function deliveryNoteUrl(): string
    {
        return \Illuminate\Support\Facades\URL::signedRoute('delivery-notes.batch', $this);
    }

    /** Hasil potong yang masih disimpan di gudang, belum ke penjahit. */
    public function inWarehouse(): bool
    {
        return $this->supplier_id === null;
    }

    public function scopeInWarehouse(Builder $query): Builder
    {
        return $query->whereNull('supplier_id');
    }

    public function scopeAtTailor(Builder $query): Builder
    {
        return $query->whereNotNull('supplier_id');
    }

    /** Batch yang belum ditutup manual (bisa saja sudah diterima lengkap). */
    public function scopeNotClosed(Builder $query): Builder
    {
        return $query->whereNull('closed_at');
    }
}
