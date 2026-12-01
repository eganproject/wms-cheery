<?php

namespace App\Support;

use App\Models\FabricCutting;
use App\Models\Product;
use App\Models\SewingBatch;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Ringkasan WIP per barang: berapa pcs tiap SKU yang masih dalam proses,
 * dipecah menurut posisinya (hasil potong di gudang / di penjahit), lengkap
 * dengan penjahit yang memegangnya dan batch tertua.
 *
 * Dihitung dari batch yang belum ditutup, dikurangi penerimaan barang yang
 * sudah disetujui (sama seperti sisa batch). Cutting yang masih berjalan
 * belum punya pcs per varian, jadi hanya dihitung per barang induk.
 */
class WipSummary
{
    /**
     * @param  Collection<int, array<string, mixed>>  $groups  per barang induk, berisi baris per SKU
     * @param  array<string, int>  $totals
     */
    public function __construct(
        public readonly Collection $groups,
        public readonly array $totals,
    ) {
    }

    public static function for(?int $supplierId = null, ?string $term = null): self
    {
        $batches = SewingBatch::query()
            ->notClosed()
            ->when($supplierId, fn (Builder $query) => $query->where('supplier_id', $supplierId))
            ->with(['supplier:id,name', 'items'])
            ->get();

        $received = SewingBatch::receivedFor($batches->pluck('id'));
        $today = now()->startOfDay();
        $lines = [];

        foreach ($batches as $batch) {
            $outstanding = $batch->outstanding($received->get($batch->id, collect()));

            foreach ($outstanding as $productId => $quantity) {
                $line = &$lines[$productId];
                $line ??= ['warehouse' => 0, 'tailor' => 0, 'batches' => [], 'tailors' => [], 'oldest' => null];
                $line['batches'][$batch->id] = true;

                if ($batch->inWarehouse()) {
                    $line['warehouse'] += $quantity;
                } else {
                    $line['tailor'] += $quantity;
                    $name = $batch->supplier?->name ?? '—';
                    $line['tailors'][$name] = ($line['tailors'][$name] ?? 0) + $quantity;
                    $sent = ($batch->sent_at ?? $batch->date)->copy()->startOfDay();
                    if ($line['oldest'] === null || $sent->lt($line['oldest'])) {
                        $line['oldest'] = $sent;
                    }
                }
                unset($line);
            }
        }

        $products = Product::query()
            ->whereIn('id', array_keys($lines))
            ->with('group:id,name')
            ->get(['id', 'sku', 'name', 'image_path', 'product_group_id'])
            ->keyBy('id');

        // Cutting yang masih berjalan, per barang induk (belum ada pcs per varian).
        $cuttings = $supplierId ? collect() : FabricCutting::query()->open()->get(['id', 'product_id', 'product_group_id']);
        $cuttingProducts = Product::query()->whereIn('id', $cuttings->pluck('product_id')->unique())->with('group:id,name')
            ->get(['id', 'sku', 'name', 'image_path', 'product_group_id'])->keyBy('id');

        $groupKey = fn (?int $groupId, int $productId) => $groupId ? 'g'.$groupId : 'p'.$productId;
        $groups = [];

        foreach ($lines as $productId => $line) {
            $product = $products->get($productId);
            if (! $product) {
                continue;
            }

            $key = $groupKey($product->product_group_id, $product->id);
            $groups[$key] ??= ['name' => $product->group?->name ?? $product->name, 'product' => $product, 'cuttings' => 0, 'rows' => []];
            $groups[$key]['rows'][] = [
                'product' => $product,
                'warehouse' => $line['warehouse'],
                'tailor' => $line['tailor'],
                'total' => $line['warehouse'] + $line['tailor'],
                'batches' => count($line['batches']),
                'tailors' => collect($line['tailors'])->sortDesc()->all(),
                'oldest' => $line['oldest'],
                'age' => $line['oldest'] ? (int) $line['oldest']->diffInDays($today) : null,
            ];
        }

        foreach ($cuttings as $cutting) {
            $product = $cuttingProducts->get($cutting->product_id);
            if (! $product) {
                continue;
            }

            $key = $groupKey($cutting->product_group_id, $product->id);
            $groups[$key] ??= ['name' => $product->group?->name ?? $product->name, 'product' => $product, 'cuttings' => 0, 'rows' => []];
            $groups[$key]['cuttings']++;
        }

        $term = $term !== null ? mb_strtolower(trim($term)) : '';

        $groups = collect($groups)
            ->map(function (array $group) {
                $rows = collect($group['rows'])->sortBy(fn (array $row) => $row['product']->sku, SORT_NATURAL)->values();

                return array_merge($group, [
                    'rows' => $rows,
                    'warehouse' => (int) $rows->sum('warehouse'),
                    'tailor' => (int) $rows->sum('tailor'),
                    'total' => (int) $rows->sum('total'),
                    'oldest' => $rows->pluck('oldest')->filter()->sortBy(fn (Carbon $date) => $date->timestamp)->first(),
                ]);
            })
            ->when($term !== '', fn (Collection $groups) => $groups
                ->map(function (array $group) use ($term) {
                    if (str_contains(mb_strtolower($group['name']), $term)) {
                        return $group;
                    }

                    $group['rows'] = $group['rows']->filter(fn (array $row) => str_contains(mb_strtolower($row['product']->sku), $term)
                        || str_contains(mb_strtolower($row['product']->name), $term))->values();
                    $group['warehouse'] = (int) $group['rows']->sum('warehouse');
                    $group['tailor'] = (int) $group['rows']->sum('tailor');
                    $group['total'] = (int) $group['rows']->sum('total');
                    $group['oldest'] = $group['rows']->pluck('oldest')->filter()->sortBy(fn (Carbon $date) => $date->timestamp)->first();

                    return $group['rows']->isEmpty() ? null : $group;
                })
                ->filter())
            ->sortBy([['total', 'desc'], ['name', 'asc']])
            ->values();

        return new self($groups, [
            'products' => $groups->count(),
            'skus' => (int) $groups->sum(fn (array $group) => $group['rows']->count()),
            'warehouse' => (int) $groups->sum('warehouse'),
            'tailor' => (int) $groups->sum('tailor'),
            'total' => (int) $groups->sum('total'),
            'cuttings' => (int) $groups->sum('cuttings'),
        ]);
    }

    /**
     * Baris datar per SKU untuk ekspor.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function flatRows(): Collection
    {
        return $this->groups->flatMap(fn (array $group) => $group['rows']->map(fn (array $row) => $row + ['group' => $group['name']]));
    }
}
