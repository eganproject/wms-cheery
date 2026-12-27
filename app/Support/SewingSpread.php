<?php

namespace App\Support;

use App\Models\Inbound;
use App\Models\InboundItem;
use App\Models\Product;
use App\Models\SewingBatch;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Sebaran Hasil Jahit: hasil potong tiap batch tersebar ke mana (masih di
 * gudang, di penjahit mana), berapa yang sudah masuk Penerimaan Barang, dan
 * berapa yang tidak pernah masuk penerimaan.
 *
 * Per batch per barang:
 *   hasil potong = diterima (penerimaan disetujui, maks. sebanyak hasil potong)
 *                + masih di gudang / di penjahit (batch belum ditutup)
 *                + ditutup tanpa diterima (batch ditutup manual)
 *
 * Kelebihan terima dan barang di luar batch dicatat terpisah supaya hitungan
 * di atas tetap seimbang. Penerimaan yang belum disetujui (draft) belum
 * dihitung diterima, sama seperti sisa batch di WIP Jahit.
 *
 * "Perlu dicek" menandai batch yang angkanya tidak cocok dengan penerimaan:
 * ditutup padahal penerimaannya kurang/tidak ada, diterima melebihi yang
 * dikirim (biasanya penerimaan batch lain yang salah pilih), barang diterima
 * di luar isi batch, atau penerimaan yang masih menunggu persetujuan.
 */
class SewingSpread
{
    public const CONDITIONS = [
        'semua' => 'Semua batch',
        'belum' => 'Belum diterima lengkap',
        'cek' => 'Perlu dicek',
    ];

    /**
     * @param  Collection<int, array<string, mixed>>  $batches  per batch, berisi baris per barang
     * @param  Collection<int, array<string, mixed>>  $products  per SKU
     * @param  Collection<int, array<string, mixed>>  $tailors  per penjahit
     * @param  array<string, int>  $totals
     */
    public function __construct(
        public readonly Collection $batches,
        public readonly Collection $products,
        public readonly Collection $tailors,
        public readonly array $totals,
    ) {
    }

    public static function for(?int $supplierId = null, ?string $term = null, ?DateRange $range = null, string $condition = 'semua', ?int $productId = null): self
    {
        $term = $term !== null ? trim($term) : '';

        $batches = SewingBatch::query()
            ->when($supplierId, fn (Builder $query) => $query->where('supplier_id', $supplierId))
            ->when($productId, fn (Builder $query) => $query->whereHas('items', fn (Builder $query) => $query->where('product_id', $productId)))
            ->when($range && ! $range->isAll(), fn (Builder $query) => DateRange::constrain($query, 'date', $range->from, $range->to))
            ->when($term !== '', fn (Builder $query) => $query->where(fn (Builder $query) => $query
                ->where('code', 'like', "%{$term}%")
                ->orWhereHas('cutting', fn (Builder $query) => $query->where('code', 'like', "%{$term}%"))
                ->orWhereHas('inbounds', fn (Builder $query) => $query->where('code', 'like', "%{$term}%"))
                ->orWhereHas('items.product', fn (Builder $query) => $query->where('sku', 'like', "%{$term}%")->orWhere('name', 'like', "%{$term}%"))))
            ->with(['supplier:id,name', 'cutting:id,code,product_id,product_group_id', 'cutting.product:id,sku,name,product_group_id', 'cutting.group:id,name', 'items.product:id,sku,name,product_group_id', 'items.product.group:id,name'])
            ->orderByDesc('date')
            ->orderByDesc('id')
            ->get();

        // Semua penerimaan yang merujuk batch ini (disetujui maupun draft), per barang.
        $receipts = $batches->isEmpty() ? collect() : InboundItem::query()
            ->join('inbounds', 'inbounds.id', '=', 'inbound_items.inbound_id')
            ->whereIn('inbound_items.sewing_batch_id', $batches->pluck('id'))
            ->selectRaw('inbound_items.sewing_batch_id AS batch_id, inbounds.id AS inbound_id, inbounds.code, inbounds.date, inbounds.status, inbound_items.product_id, SUM(inbound_items.quantity) AS quantity')
            ->groupBy('inbound_items.sewing_batch_id', 'inbounds.id', 'inbounds.code', 'inbounds.date', 'inbounds.status', 'inbound_items.product_id')
            ->orderBy('inbounds.date')
            ->orderBy('inbounds.id')
            ->get()
            ->groupBy('batch_id');

        $productIds = $batches->flatMap(fn (SewingBatch $batch) => $batch->items->pluck('product_id'))
            ->merge($receipts->flatten(1)->pluck('product_id'))
            ->unique();
        $catalog = Product::query()->whereIn('id', $productIds)->with('group:id,name')
            ->get(['id', 'sku', 'name', 'image_path', 'product_group_id'])->keyBy('id');

        $rows = $batches->map(fn (SewingBatch $batch) => self::batchRow($batch, $receipts->get($batch->id, collect()), $catalog))
            ->filter(fn (array $row) => match ($condition) {
                'belum' => $row['open'] > 0,
                'cek' => $row['flags'] !== [],
                default => true,
            })
            ->values();

        return new self($rows, self::perProduct($rows), self::perTailor($rows), [
            'batches' => $rows->count(),
            'cut' => (int) $rows->sum('cut'),
            'warehouse' => (int) $rows->sum('warehouse'),
            'tailor' => (int) $rows->sum('tailor'),
            'received' => (int) $rows->sum('received'),
            'closed_short' => (int) $rows->sum('closed_short'),
            'over' => (int) $rows->sum('over'),
            'outside' => (int) $rows->sum('outside'),
            'pending' => (int) $rows->sum('pending'),
            'flagged' => $rows->filter(fn (array $row) => $row['flags'] !== [])->count(),
        ]);
    }

    /**
     * @param  Collection<int, object>  $receipts  baris penerimaan batch ini, per penerimaan per barang
     * @param  Collection<int, Product>  $catalog
     * @return array<string, mixed>
     */
    protected static function batchRow(SewingBatch $batch, Collection $receipts, Collection $catalog): array
    {
        $posted = $receipts->where('status', Inbound::STATUS_POSTED);
        $receivedBy = $posted->groupBy('product_id')->map(fn ($rows) => (int) $rows->sum('quantity'));
        $pendingBy = $receipts->where('status', '!=', Inbound::STATUS_POSTED)->groupBy('product_id')->map(fn ($rows) => (int) $rows->sum('quantity'));
        $closed = $batch->closed_at !== null;
        $warehouse = $batch->inWarehouse();

        $lines = $batch->items->map(function ($item) use ($receivedBy, $pendingBy, $closed, $warehouse, $catalog) {
            $got = (int) ($receivedBy[$item->product_id] ?? 0);
            $received = min($got, $item->quantity);
            $left = $item->quantity - $received;

            return [
                'product' => $catalog->get($item->product_id),
                'product_id' => $item->product_id,
                'cut' => $item->quantity,
                'received' => $received,
                'warehouse' => ! $closed && $warehouse ? $left : 0,
                'tailor' => ! $closed && ! $warehouse ? $left : 0,
                'closed_short' => $closed ? $left : 0,
                'over' => max(0, $got - $item->quantity),
                'pending' => (int) ($pendingBy[$item->product_id] ?? 0),
            ];
        })->values();

        $inBatch = $batch->items->pluck('product_id')->flip();
        $outside = $posted->reject(fn ($row) => $inBatch->has((int) $row->product_id))
            ->groupBy('product_id')
            ->map(fn ($rows, $productId) => ['product' => $catalog->get((int) $productId), 'quantity' => (int) $rows->sum('quantity')])
            ->values();

        $sum = fn (string $key) => (int) $lines->sum($key);
        $row = [
            'batch' => $batch,
            'lines' => $lines,
            'outside_lines' => $outside,
            'inbounds' => $receipts->groupBy('inbound_id')->map(fn ($rows) => [
                'id' => (int) $rows->first()->inbound_id,
                'code' => $rows->first()->code,
                'date' => \Illuminate\Support\Carbon::parse($rows->first()->date),
                'posted' => $rows->first()->status === Inbound::STATUS_POSTED,
                'quantity' => (int) $rows->sum('quantity'),
                'by_product' => $rows->groupBy('product_id')->map(fn ($items) => (int) $items->sum('quantity')),
            ])->values(),
            'cut' => $sum('cut'),
            'received' => $sum('received'),
            'warehouse' => $sum('warehouse'),
            'tailor' => $sum('tailor'),
            'closed_short' => $sum('closed_short'),
            'over' => $sum('over'),
            // Semua pcs di penerimaan yang belum disetujui, termasuk SKU di luar isi batch.
            'pending' => (int) $receipts->where('status', '!=', Inbound::STATUS_POSTED)->sum('quantity'),
            'outside' => (int) $outside->sum('quantity'),
        ];
        $row['open'] = $row['warehouse'] + $row['tailor'];
        $row['status'] = match (true) {
            $closed => 'Ditutup',
            $row['open'] === 0 => 'Selesai',
            $warehouse => 'Di Gudang',
            default => 'Di Penjahit',
        };
        $row['flags'] = self::flags($batch, $row);

        return $row;
    }

    /**
     * Alasan batch perlu dicek, dalam kalimat pendek.
     *
     * @param  array<string, mixed>  $row
     * @return array<int, string>
     */
    protected static function flags(SewingBatch $batch, array $row): array
    {
        $flags = [];
        $n = fn (int $value) => number_format($value, 0, ',', '.');

        if ($batch->closed_at && $row['received'] === 0 && $row['cut'] > 0) {
            $flags[] = 'Ditutup tanpa penerimaan sama sekali ('.$n($row['closed_short']).' pcs)';
        } elseif ($row['closed_short'] > 0) {
            $flags[] = 'Ditutup, '.$n($row['closed_short']).' pcs tidak pernah diterima';
        }
        if ($row['over'] > 0) {
            $flags[] = 'Diterima '.$n($row['over']).' pcs lebih dari yang dikirim; mungkin penerimaan batch lain salah pilih batch';
        }
        if ($row['outside'] > 0) {
            $flags[] = 'Ada '.$n($row['outside']).' pcs diterima dengan SKU di luar isi batch';
        }
        if ($row['pending'] > 0) {
            $flags[] = $n($row['pending']).' pcs ada di penerimaan yang belum disetujui, belum dihitung diterima';
        }

        return $flags;
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $rows
     * @return Collection<int, array<string, mixed>>
     */
    protected static function perProduct(Collection $rows): Collection
    {
        $products = [];

        foreach ($rows as $row) {
            $tailor = $row['batch']->supplier?->name;

            foreach ($row['lines'] as $line) {
                if (! $line['product']) {
                    continue;
                }

                $entry = &$products[$line['product_id']];
                $entry ??= ['product' => $line['product'], 'cut' => 0, 'received' => 0, 'warehouse' => 0, 'tailor' => 0, 'closed_short' => 0, 'over' => 0, 'pending' => 0, 'batches' => 0, 'spread' => []];
                foreach (['cut', 'received', 'warehouse', 'tailor', 'closed_short', 'over', 'pending'] as $key) {
                    $entry[$key] += $line[$key];
                }
                $entry['batches']++;

                // Ke mana hasil potongnya: gudang atau penjahit mana, berapa dikirim / diterima / masih di sana.
                $place = $tailor ?? 'Gudang';
                $entry['spread'][$place] ??= ['sent' => 0, 'received' => 0, 'open' => 0, 'closed_short' => 0];
                $entry['spread'][$place]['sent'] += $line['cut'];
                $entry['spread'][$place]['received'] += $line['received'];
                $entry['spread'][$place]['open'] += $line['warehouse'] + $line['tailor'];
                $entry['spread'][$place]['closed_short'] += $line['closed_short'];
                unset($entry);
            }
        }

        return collect($products)
            ->map(fn (array $entry) => $entry + ['open' => $entry['warehouse'] + $entry['tailor'], 'group' => $entry['product']->group?->name ?? $entry['product']->name])
            ->sortBy([['group', 'asc'], [fn ($a, $b) => strnatcasecmp($a['product']->sku, $b['product']->sku)]])
            ->values();
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $rows
     * @return Collection<int, array<string, mixed>>
     */
    protected static function perTailor(Collection $rows): Collection
    {
        return $rows->groupBy(fn (array $row) => $row['batch']->supplier?->name ?? 'Gudang (belum ke penjahit)')
            ->map(fn (Collection $rows, string $name) => [
                'name' => $name,
                'batches' => $rows->count(),
                'cut' => (int) $rows->sum('cut'),
                'received' => (int) $rows->sum('received'),
                'open' => (int) $rows->sum('open'),
                'closed_short' => (int) $rows->sum('closed_short'),
                'over' => (int) $rows->sum('over'),
                'flagged' => $rows->filter(fn (array $row) => $row['flags'] !== [])->count(),
            ])
            ->sortByDesc('cut')
            ->values();
    }
}
