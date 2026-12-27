<?php

namespace App\Models;

use App\Models\Concerns\GeneratesDocumentCode;
use App\Models\Concerns\LogsActivity;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Supplier extends Model
{
    use GeneratesDocumentCode, LogsActivity;

    protected $fillable = [
        'code',
        'name',
        'contact_name',
        'phone',
        'email',
        'address',
        'note',
        'is_active',
        'is_tailor',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'is_tailor' => 'boolean',
        ];
    }

    /**
     * Penerimaan barang yang memuat pemasok ini. Dibaca dari baris
     * penerimaan, karena satu dokumen bisa menerima dari beberapa pemasok.
     */
    public function inbounds(): \Illuminate\Database\Eloquent\Relations\BelongsToMany
    {
        return $this->belongsToMany(Inbound::class, 'inbound_items', 'supplier_id', 'inbound_id')->distinct();
    }

    /** Dokumen barang rusak, termasuk retur ke pemasok yang masih ditunggu. */
    public function disposals(): HasMany
    {
        return $this->hasMany(DamagedDisposal::class);
    }

    /** Dokumen kain masuk dari pemasok ini. */
    public function fabricReceipts(): HasMany
    {
        return $this->hasMany(FabricReceipt::class);
    }

    public function scopeSearch(Builder $query, ?string $term): Builder
    {
        return $query->when($term, function (Builder $query, string $term) {
            $query->where(function (Builder $query) use ($term) {
                $query->where('name', 'like', "%{$term}%")
                    ->orWhere('code', 'like', "%{$term}%")
                    ->orWhere('contact_name', 'like', "%{$term}%")
                    ->orWhere('phone', 'like', "%{$term}%");
            });
        });
    }

    /**
     * Kode pemasok berikutnya, contoh: SUP-0007.
     */
    protected static function codePrefix(): string
    {
        return 'SUP-';
    }
}
