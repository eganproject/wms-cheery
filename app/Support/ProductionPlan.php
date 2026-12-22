<?php

namespace App\Support;

use App\Models\Product;
use App\Models\SewingBatch;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Rencana produksi untuk beberapa tanggal batas kirim yang dipilih: berapa
 * unit tiap barang yang dibutuhkan, dan berapa yang harus diproduksi karena
 * stok gudang tidak cukup.
 *
 * Stok dibagi menurut urutan batas kirim, sama seperti packing: resi yang
 * batasnya lebih awal (termasuk tanggal yang tidak dipilih dan yang sudah
 * lewat) memakai stok lebih dulu. Jadi kekurangan di tanggal yang dipilih
 * tidak terlalu optimis.
 *
 * Setelah stok barang jadi, kekurangan ditutup dengan barang yang sudah dalam
 * proses (WIP): hasil potong yang disimpan di gudang lalu pcs di penjahit,
 * dengan urutan batas kirim yang sama. "Harus diproduksi" = sisa setelah
 * keduanya; "short_stock" = kekurangan sebelum WIP (dipakai Kebutuhan Kain,
 * yang mengurangi WIP sendiri).
 */
class ProductionPlan
{
    /** Paling banyak tanggal yang bisa dipilih sekaligus. */
    public const MAX_DATES = 62;

    /**
     * @param  Collection<int, Carbon>  $dates  tanggal yang dipilih, urut
     * @param  Collection<int, array<string, mixed>>  $rows
     * @param  array<string, int>  $totals
     */
    public function __construct(
        public readonly Collection $dates,
        public readonly Collection $rows,
        public readonly array $totals,
    ) {
    }

    /**
     * @param  \Closure(): Builder  $base  resi yang belum dikirim (sudah tersaring)
     * @param  Collection<int, Carbon>  $dates
     */
    public static function for(\Closure $base, Collection $dates, string $mode = PackingList::BY_PRODUCT, ?string $sku = null): self
    {
        $dates = $dates->sortBy(fn (Carbon $date) => $date->timestamp)->values();
        $selected = $dates->map(fn (Carbon $date) => $date->format('Y-m-d'))->flip();

        if ($dates->isEmpty()) {
            return new self($dates, collect(), self::emptyTotals());
        }

        // Semua tanggal batas kirim sampai tanggal terakhir yang dipilih, karena
        // tanggal yang tidak dipilih di antaranya juga memakai stok.
        $lists = PackingList::perShipDate(
            $base()
                ->whereNotNull('shipment_orders.ship_by')
                ->where('shipment_orders.ship_by', '<=', $dates->last()->copy()->endOfDay()),
            $mode,
        );
        $allDays = collect(array_keys($lists))->filter()->values();

        $lines = [];
        $orders = 0;

        // Satu kali baca resi untuk semua tanggal, lalu digabung per tanggal urut.
        foreach ($allDays as $day) {
            $list = $lists[$day];
            $isSelected = $selected->has($day);

            if ($isSelected) {
                $orders += $list->totals['orders'];
            }

            foreach ($list->rows as $row) {
                $key = $row['product_id'] !== null ? 'p'.$row['product_id'] : 's'.$row['sku'];
                $lines[$key] ??= [
                    'product_id' => $row['product_id'],
                    'sku' => $row['sku'],
                    'name' => $row['name'],
                    'image_url' => $row['image_url'] ?? null,
                    'image_path' => $row['image_path'] ?? null,
                    'matched' => $row['matched'],
                    'from_bundle' => $row['from_bundle'],
                    'days' => [],
                    'earlier' => 0,
                    'scanned' => 0,
                ];
                $lines[$key]['from_bundle'] = $lines[$key]['from_bundle'] || $row['from_bundle'];
                $lines[$key]['scanned'] += $row['scanned'];

                if ($isSelected) {
                    $lines[$key]['days'][$day] = ($lines[$key]['days'][$day] ?? 0) + $row['remaining'];
                } else {
                    $lines[$key]['earlier_days'][$day] = ($lines[$key]['earlier_days'][$day] ?? 0) + $row['remaining'];
                }
            }
        }

        $stocks = Product::query()
            ->whereIn('id', collect($lines)->pluck('product_id')->filter()->unique())
            ->pluck('stock', 'id');

        $wip = self::wipByProduct(collect($lines)->pluck('product_id')->filter()->unique());

        $rows = collect($lines)
            ->map(function (array $line) use ($stocks, $allDays, $wip) {
                $stock = $line['product_id'] !== null && $stocks->has($line['product_id']) ? (int) $stocks[$line['product_id']] : null;
                // Barang yang sudah discan sudah turun dari rak meskipun stoknya
                // baru dipotong saat serah terima.
                $available = $stock === null ? 0 : max(0, $stock - $line['scanned']);
                $left = $available;
                $inProcess = $line['product_id'] !== null ? ($wip[$line['product_id']] ?? ['warehouse' => 0, 'tailor' => 0]) : ['warehouse' => 0, 'tailor' => 0];
                $warehouseLeft = $inProcess['warehouse'];
                $tailorLeft = $inProcess['tailor'];
                $earlier = 0;
                $earlierShort = 0;
                $shortStock = 0;
                $fromWip = 0;
                $fromWarehouse = 0;
                $fromTailor = 0;
                $short = 0;
                $shortDays = [];

                foreach ($allDays as $day) {
                    $need = $line['days'][$day] ?? $line['earlier_days'][$day] ?? 0;
                    $take = min($left, $need);
                    $left -= $take;
                    // Hasil potong di gudang dipakai dulu (lebih dekat), baru pcs di penjahit.
                    $takeWarehouse = min($warehouseLeft, $need - $take);
                    $warehouseLeft -= $takeWarehouse;
                    $takeTailor = min($tailorLeft, $need - $take - $takeWarehouse);
                    $tailorLeft -= $takeTailor;
                    $takeWip = $takeWarehouse + $takeTailor;
                    $missing = $need - $take - $takeWip;

                    if (isset($line['days'][$day])) {
                        $shortStock += $need - $take;
                        $fromWip += $takeWip;
                        $fromWarehouse += $takeWarehouse;
                        $fromTailor += $takeTailor;
                        $short += $missing;
                        $shortDays[$day] = $missing;
                    } else {
                        $earlier += $need;
                        $earlierShort += $missing;
                    }
                }

                $needed = array_sum($line['days']);

                return [
                    'product_id' => $line['product_id'],
                    'sku' => $line['sku'],
                    'name' => $line['name'],
                    'image_url' => $line['image_url'],
                    'image_path' => $line['image_path'],
                    'matched' => $line['matched'],
                    'from_bundle' => $line['from_bundle'],
                    'days' => $line['days'],
                    'short_days' => $shortDays,
                    'needed' => $needed,
                    'stock' => $stock,
                    'available' => $available,
                    'earlier' => $earlier,
                    'earlier_short' => $earlierShort,
                    'covered' => $needed - $shortStock,
                    'wip_warehouse' => $inProcess['warehouse'],
                    'wip_tailor' => $inProcess['tailor'],
                    'wip' => $inProcess['warehouse'] + $inProcess['tailor'],
                    'from_wip' => $fromWip,
                    'from_warehouse' => $fromWarehouse,
                    'from_tailor' => $fromTailor,
                    'short_stock' => $shortStock,
                    'short' => $short,
                ];
            })
            ->filter(fn (array $row) => $row['needed'] > 0)
            // Pencarian SKU: hanya barang yang dicari, bukan SKU lain yang
            // kebetulan satu resi (hitungannya tidak lengkap).
            ->filter(fn (array $row) => $sku === null || str_contains(mb_strtolower((string) $row['sku']), mb_strtolower($sku)))
            ->sortBy([['short', 'desc'], ['needed', 'desc'], ['sku', 'asc']])
            ->values();

        return new self($dates, $rows, [
            'orders' => $orders,
            'products' => $rows->count(),
            'needed' => (int) $rows->sum('needed'),
            'covered' => (int) $rows->sum('covered'),
            'from_wip' => (int) $rows->sum('from_wip'),
            'from_warehouse' => (int) $rows->sum('from_warehouse'),
            'from_tailor' => (int) $rows->sum('from_tailor'),
            'short_stock' => (int) $rows->sum('short_stock'),
            'short' => (int) $rows->sum('short'),
            'short_products' => $rows->where('short', '>', 0)->count(),
            'earlier_short' => (int) $rows->sum('earlier_short'),
            'unmatched' => $rows->where('matched', false)->count(),
        ]);
    }

    /**
     * Pcs dalam proses per barang dari batch yang belum ditutup, dikurangi
     * penerimaan yang sudah disetujui: hasil potong di gudang dan di penjahit.
     *
     * @param  Collection<int, int>  $productIds
     * @return array<int, array{warehouse: int, tailor: int}>
     */
    public static function wipByProduct(Collection $productIds): array
    {
        if ($productIds->isEmpty()) {
            return [];
        }

        $batches = SewingBatch::query()
            ->notClosed()
            ->whereHas('items', fn (Builder $query) => $query->whereIn('product_id', $productIds->all()))
            ->with('items')
            ->get();
        $received = SewingBatch::receivedFor($batches->pluck('id'));
        $wip = [];

        foreach ($batches as $batch) {
            foreach ($batch->outstanding($received->get($batch->id, collect())) as $productId => $quantity) {
                $wip[$productId] ??= ['warehouse' => 0, 'tailor' => 0];
                $wip[$productId][$batch->inWarehouse() ? 'warehouse' : 'tailor'] += $quantity;
            }
        }

        return $wip;
    }

    /**
     * Tanggal dari ?tanggal=2026-11-05,2026-11-06 atau ?dari=..&sampai=..
     *
     * @return Collection<int, Carbon>
     */
    public static function datesFrom(?string $list, ?string $from, ?string $to): Collection
    {
        $parse = function (?string $value): ?Carbon {
            if (! is_string($value) || ! preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m) || ! checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
                return null;
            }

            return Carbon::create((int) $m[1], (int) $m[2], (int) $m[3])->startOfDay();
        };

        $dates = collect();
        $start = $parse($from);
        $end = $parse($to);

        if ($start && $end) {
            if ($end->lt($start)) {
                [$start, $end] = [$end, $start];
            }

            for ($day = $start->copy(); $day->lte($end) && $dates->count() < self::MAX_DATES; $day->addDay()) {
                $dates->push($day->copy());
            }
        }

        foreach (explode(',', (string) $list) as $value) {
            if ($date = $parse(trim($value))) {
                $dates->push($date);
            }
        }

        return $dates
            ->unique(fn (Carbon $date) => $date->format('Y-m-d'))
            ->sortBy(fn (Carbon $date) => $date->timestamp)
            ->take(self::MAX_DATES)
            ->values();
    }

    /** @return array<string, int> */
    protected static function emptyTotals(): array
    {
        return ['orders' => 0, 'products' => 0, 'needed' => 0, 'covered' => 0, 'from_wip' => 0, 'from_warehouse' => 0, 'from_tailor' => 0, 'short_stock' => 0, 'short' => 0, 'short_products' => 0, 'earlier_short' => 0, 'unmatched' => 0];
    }
}
