<?php

namespace App\Services;

use App\Models\DamagedDisposal;
use App\Models\DamagedDisposalItem;
use App\Models\FabricLoss;
use App\Models\Inbound;
use App\Models\InboundItem;
use App\Models\ReturnReceipt;
use App\Models\ReturnReceiptItem;
use App\Support\DateRange;
use App\Support\SewingSpread;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Barang Sering Selisih > Kurang dari Pihak Luar.
 *
 * Selisih di tab lain terjadi di dalam gudang. Tab ini mengumpulkan barang
 * yang sudah kurang sejak datang dari luar, supaya bisa ditagih:
 * pemasok yang mengirim kurang dari surat jalannya, penjahit yang
 * mengembalikan lebih sedikit dari potongan yang dikirim, paket retur
 * marketplace yang isinya tidak lengkap, pengganti barang rusak yang belum
 * dikirim pemasok, dan kain reject/hilang. Semuanya dalam unit, tanpa harga.
 */
class ExternalShortageService
{
    public const SECTIONS = [
        'pemasok' => 'Pemasok',
        'penjahit' => 'Penjahit',
        'retur' => 'Retur Marketplace',
        'pengganti' => 'Pengganti Belum Datang',
        'kain' => 'Kain Reject & Hilang',
    ];

    /**
     * Baris penerimaan yang diterima kurang dari jumlah di surat jalan.
     *
     * @return Collection<int, object>
     */
    public function supplierLines(DateRange $range, ?string $search = null): Collection
    {
        return InboundItem::query()
            ->whereNotNull('expected_quantity')
            ->whereColumn('expected_quantity', '>', 'quantity')
            ->whereHas('inbound', fn (Builder $query) => $query
                ->where('status', Inbound::STATUS_POSTED)
                ->tap(fn (Builder $query) => DateRange::constrain($query, 'date', $range->from, $range->to)))
            // Pemasok dibaca per baris: satu dokumen bisa memuat beberapa pemasok.
            ->when($search, fn (Builder $query, string $term) => $query->where(fn (Builder $query) => $query
                ->whereHas('inbound', fn (Builder $query) => $query->where('code', 'like', "%{$term}%")->orWhere('reference', 'like', "%{$term}%"))
                ->orWhereHas('supplier', fn (Builder $query) => $query->where('name', 'like', "%{$term}%"))
                ->orWhereHas('product', fn (Builder $query) => $query->where('sku', 'like', "%{$term}%")->orWhere('name', 'like', "%{$term}%"))))
            ->with(['inbound:id,code,date,reference,supplier_id,sewing_batch_id', 'supplier:id,name', 'product:id,sku,name,image_path,product_group_id', 'product.group:id,name'])
            ->get()
            ->map(fn (InboundItem $item) => (object) [
                'inbound' => $item->inbound,
                'supplier' => $item->supplier?->name ?? 'Tanpa pemasok',
                'supplier_id' => $item->supplier_id,
                'product' => $item->product,
                'expected' => (int) $item->expected_quantity,
                'received' => (int) $item->quantity,
                'short' => $item->shortQuantity(),
            ])
            ->sortByDesc(fn ($line) => [$line->inbound->date->timestamp, $line->inbound->id])
            ->values();
    }

    /**
     * Rekap per pemasok: berapa kali kurang dan totalnya.
     *
     * @param  Collection<int, object>  $lines
     * @return Collection<int, object>
     */
    public function bySupplier(Collection $lines): Collection
    {
        return $lines->groupBy('supplier')
            ->map(fn (Collection $rows, string $name) => (object) [
                'name' => $name,
                'supplier_id' => $rows->first()->supplier_id,
                'documents' => $rows->pluck('inbound.id')->unique()->count(),
                'lines' => $rows->count(),
                'expected' => (int) $rows->sum('expected'),
                'received' => (int) $rows->sum('received'),
                'short' => (int) $rows->sum('short'),
            ])
            ->sortByDesc('short')
            ->values();
    }

    /**
     * Batch jahit yang hasilnya kurang: ditutup padahal belum lengkap, atau
     * sudah mulai diterima tetapi sisanya belum kembali.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function tailorBatches(DateRange $range, ?string $search = null): Collection
    {
        return SewingSpread::for(null, $search, $range)->batches
            ->filter(fn (array $row) => $row['batch']->supplier_id !== null
                && ($row['closed_short'] > 0 || ($row['received'] > 0 && $row['tailor'] > 0)))
            ->values();
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $batches
     * @return Collection<int, object>
     */
    public function byTailor(Collection $batches): Collection
    {
        return $batches->groupBy(fn (array $row) => $row['batch']->supplier?->name ?? '-')
            ->map(fn (Collection $rows, string $name) => (object) [
                'name' => $name,
                'supplier_id' => $rows->first()['batch']->supplier_id,
                'batches' => $rows->count(),
                'cut' => (int) $rows->sum('cut'),
                'received' => (int) $rows->sum('received'),
                'closed_short' => (int) $rows->sum('closed_short'),
                'waiting' => (int) $rows->sum('tailor'),
            ])
            ->sortByDesc(fn ($row) => [$row->closed_short, $row->waiting])
            ->values();
    }

    /**
     * Baris retur yang tercatat di resi tetapi barangnya tidak ada di paket.
     *
     * @return Collection<int, object>
     */
    public function returnLines(DateRange $range, ?string $search = null): Collection
    {
        return ReturnReceiptItem::query()
            ->whereRaw('quantity > good_quantity + damaged_quantity')
            ->whereHas('returnReceipt', fn (Builder $query) => $query
                ->where('status', ReturnReceipt::STATUS_POSTED)
                ->tap(fn (Builder $query) => DateRange::constrain($query, 'date', $range->from, $range->to))
                ->when($search, fn (Builder $query, string $term) => $query->where(fn (Builder $query) => $query
                    ->search($term)
                    ->orWhereHas('items.product', fn (Builder $query) => $query->where('sku', 'like', "%{$term}%")->orWhere('name', 'like', "%{$term}%")))))
            ->with(['returnReceipt:id,code,date,type,sender,marketplace,tracking_number', 'product:id,sku,name,image_path,product_group_id', 'product.group:id,name'])
            ->get()
            ->map(fn (ReturnReceiptItem $item) => (object) [
                'receipt' => $item->returnReceipt,
                'product' => $item->product,
                'expected' => (int) $item->quantity,
                'received' => (int) $item->good_quantity + (int) $item->damaged_quantity,
                'missing' => $item->missingQuantity(),
            ])
            ->sortByDesc(fn ($line) => [$line->receipt->date->timestamp, $line->receipt->id])
            ->values();
    }

    /**
     * Barang rusak yang dikirim balik ke pemasok dan penggantinya belum
     * datang. Ini keadaan saat ini, jadi tidak dibatasi periode.
     *
     * @return Collection<int, object>
     */
    public function replacementLines(?string $search = null): Collection
    {
        return DamagedDisposalItem::query()
            ->whereRaw('quantity > replaced_quantity + rejected_quantity + cancelled_quantity')
            ->whereHas('disposal', fn (Builder $query) => $query
                ->where('status', DamagedDisposal::STATUS_POSTED)
                ->where('action', DamagedDisposal::ACTION_RETURN)
                ->whereIn('return_status', DamagedDisposal::OPEN_RETURN_STATUSES)
                ->when($search, fn (Builder $query, string $term) => $query->where(fn (Builder $query) => $query
                    ->where('code', 'like', "%{$term}%")
                    ->orWhereHas('supplier', fn (Builder $query) => $query->where('name', 'like', "%{$term}%"))
                    ->orWhereHas('items.product', fn (Builder $query) => $query->where('sku', 'like', "%{$term}%")->orWhere('name', 'like', "%{$term}%")))))
            ->with(['disposal:id,code,date,supplier_id,return_status,shipped_at', 'disposal.supplier:id,name', 'product:id,sku,name,image_path,product_group_id', 'product.group:id,name'])
            ->get()
            ->map(fn (DamagedDisposalItem $item) => (object) [
                'disposal' => $item->disposal,
                'supplier' => $item->disposal->supplier?->name ?? 'Tanpa pemasok',
                'product' => $item->product,
                'quantity' => (int) $item->quantity,
                'replaced' => (int) $item->replaced_quantity,
                'outstanding' => $item->outstandingQuantity(),
                'days' => (int) ($item->disposal->shipped_at ?? $item->disposal->date)?->diffInDays(now()),
            ])
            ->sortByDesc('days')
            ->values();
    }

    /**
     * Kain reject atau hilang yang tidak dibatalkan pada periode ini.
     *
     * @return Collection<int, FabricLoss>
     */
    public function fabricLosses(DateRange $range, ?string $search = null): Collection
    {
        return FabricLoss::query()
            ->active()
            ->tap(fn (Builder $query) => DateRange::constrain($query, 'date', $range->from, $range->to))
            ->when($search, fn (Builder $query, string $term) => $query->where(fn (Builder $query) => $query
                ->where('code', 'like', "%{$term}%")
                ->orWhereHas('fabric', fn (Builder $query) => $query->where('name', 'like', "%{$term}%")->orWhere('color', 'like', "%{$term}%"))
                ->orWhereHas('supplier', fn (Builder $query) => $query->where('name', 'like', "%{$term}%"))))
            ->with(['fabric:id,name,color,unit', 'supplier:id,name', 'roll:id,code'])
            ->orderByDesc('date')
            ->orderByDesc('id')
            ->get();
    }

    /**
     * Semua bagian sekaligus, untuk halaman dan export.
     *
     * @return array<string, mixed>
     */
    public function report(DateRange $range, ?string $search = null): array
    {
        $supplierLines = $this->supplierLines($range, $search);
        $batches = $this->tailorBatches($range, $search);
        $returnLines = $this->returnLines($range, $search);
        $replacements = $this->replacementLines($search);
        $fabric = $this->fabricLosses($range, $search);

        return [
            'supplierLines' => $supplierLines,
            'suppliers' => $this->bySupplier($supplierLines),
            'batches' => $batches,
            'tailors' => $this->byTailor($batches),
            'returnLines' => $returnLines,
            'replacements' => $replacements,
            'fabric' => $fabric,
            'totals' => [
                'supplier' => (int) $supplierLines->sum('short'),
                'tailor' => (int) $batches->sum('closed_short'),
                'tailor_waiting' => (int) $batches->sum('tailor'),
                'return' => (int) $returnLines->sum('missing'),
                'return_receipts' => $returnLines->pluck('receipt.id')->unique()->count(),
                'replacement' => (int) $replacements->sum('outstanding'),
                'fabric' => $fabric->count(),
                // Kain beda satuan (meter, yard, kg), jadi dijumlah per satuan.
                'fabric_by_unit' => $fabric->groupBy(fn (FabricLoss $loss) => $loss->fabric?->unitShort() ?? '')
                    ->map(fn (Collection $rows) => (float) $rows->sum('quantity'))
                    ->all(),
            ],
        ];
    }
}
