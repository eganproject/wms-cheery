<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class InboundItem extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'inbound_id',
        'product_id',
        // Asal baris ini. Satu dokumen bisa berisi beberapa pemasok/batch.
        'supplier_id',
        'sewing_batch_id',
        'quantity',
        'expected_quantity',
        'damaged_quantity',
        'note',
    ];

    /**
     * Baris tanpa asal mewarisi pemasok/batch dari header dokumennya. Header
     * hanya terisi bila semua baris sama asalnya, jadi pewarisan ini selalu
     * benar, dan baris yang dibuat dengan cara lama tetap tercatat asalnya.
     */
    protected static function booted(): void
    {
        static::creating(function (InboundItem $item) {
            if ($item->supplier_id !== null && $item->sewing_batch_id !== null) {
                return;
            }

            $header = Inbound::query()->select('id', 'supplier_id', 'sewing_batch_id')->find($item->inbound_id);

            $item->supplier_id ??= $header?->supplier_id;
            $item->sewing_batch_id ??= $header?->sewing_batch_id;
        });
    }

    protected function casts(): array
    {
        return [
            'quantity' => 'integer',
            'expected_quantity' => 'integer',
            'damaged_quantity' => 'integer',
        ];
    }

    /**
     * Unit yang benar-benar layak jual dari kiriman ini.
     *
     * quantity adalah jumlah yang diterima seluruhnya; yang rusak adalah bagian
     * darinya, bukan tambahan di luarnya — sama seperti pada penerimaan retur.
     */
    public function goodQuantity(): int
    {
        return max(0, $this->quantity - $this->damaged_quantity);
    }

    /**
     * Unit yang tertulis di surat jalan tetapi tidak datang. Nol bila surat
     * jalannya tidak diisi atau kirimannya pas/lebih.
     */
    public function shortQuantity(): int
    {
        return $this->expected_quantity === null ? 0 : max(0, $this->expected_quantity - $this->quantity);
    }

    /** Unit yang datang melebihi surat jalan. */
    public function surplusQuantity(): int
    {
        return $this->expected_quantity === null ? 0 : max(0, $this->quantity - $this->expected_quantity);
    }

    public function hasDamaged(): bool
    {
        return $this->damaged_quantity > 0;
    }

    public function inbound(): BelongsTo
    {
        return $this->belongsTo(Inbound::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    /** Batch WIP Jahit yang dikurangi oleh baris ini (opsional). */
    public function sewingBatch(): BelongsTo
    {
        return $this->belongsTo(SewingBatch::class);
    }
}
