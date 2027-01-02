<?php

namespace App\Support;

use App\Models\Employee;
use App\Models\Fabric;
use App\Models\FabricCutting;
use App\Models\FabricLoss;
use App\Models\FabricMovement;
use App\Models\FabricUsage;
use App\Models\Product;
use App\Models\SewingBatch;
use App\Models\Supplier;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Rekap Cutting & Jahit dalam satu periode.
 *
 * - Pemotong: kain yang diambil (tanggal scan keluar) dan pcs hasil potong
 *   (tanggal dicatat, termasuk yang disimpan di gudang), dibandingkan standar BOM.
 * - Penjahit: batch yang dikirim ke penjahit dalam periode, berapa yang sudah
 *   diterima (penerimaan disetujui), sisa di penjahit, dan selisih batch
 *   yang ditutup.
 */
class CuttingReport
{
    /** @var Collection<int, array<string, mixed>> */
    public Collection $cutters;

    /** @var Collection<int, array<string, mixed>> Pemotong × kain. */
    public Collection $fabrics;

    /** @var Collection<int, array<string, mixed>> Pemotong × barang. */
    public Collection $cutterProducts;

    /** @var Collection<int, array<string, mixed>> Pemotong × produk induk, berisi rincian varian. */
    public Collection $cutterGroups;

    /** @var Collection<int, array<string, mixed>> */
    public Collection $tailors;

    /** @var Collection<int, array<string, mixed>> Penjahit × produk induk, berisi rincian varian. */
    public Collection $tailorGroups;

    /** @var Collection<int, array<string, mixed>> Penjahit × barang. */
    public Collection $tailorProducts;

    public function __construct(public Carbon $from, public Carbon $to)
    {
        $this->build();
    }

    public static function for(Carbon $from, Carbon $to): self
    {
        return new self($from->copy()->startOfDay(), $to->copy()->endOfDay());
    }

    protected function build(): void
    {
        $movements = FabricMovement::query()
            ->whereNotNull('fabric_cutting_id')
            ->whereIn('type', [FabricMovement::TYPE_OUT, FabricMovement::TYPE_CANCEL, FabricMovement::TYPE_RETURN])
            ->whereBetween('moved_at', [$this->from, $this->to])
            ->get(['id', 'fabric_cutting_id', 'fabric_id', 'fabric_roll_id', 'type', 'quantity']);

        $batches = SewingBatch::query()
            ->where(fn ($query) => $query
                ->where(fn ($query) => $query->whereDate('date', '>=', $this->from->toDateString())->whereDate('date', '<=', $this->to->toDateString()))
                ->orWhere(fn ($query) => $query->whereDate('sent_at', '>=', $this->from->toDateString())->whereDate('sent_at', '<=', $this->to->toDateString())))
            ->with('items:id,sewing_batch_id,product_id,quantity')
            ->get(['id', 'fabric_cutting_id', 'supplier_id', 'date', 'sent_at', 'closed_at']);

        $inPeriod = fn ($date) => $date && $date->betweenIncluded($this->from->copy()->startOfDay(), $this->to);
        $tailorBatches = $batches->filter(fn ($batch) => $batch->supplier_id && $inPeriod($batch->sent_at ?? $batch->date));
        $batches = $batches->filter(fn ($batch) => $inPeriod($batch->date));

        $cuttingIds = $movements->pluck('fabric_cutting_id')->merge($batches->pluck('fabric_cutting_id'))->unique();

        $cuttings = FabricCutting::query()->whereIn('id', $cuttingIds)->get(['id', 'employee_id', 'created_at', 'status']);
        $cutterOf = $cuttings->pluck('employee_id', 'id');

        // Hasil potong per pemotong × barang.
        $pieces = [];
        foreach ($batches->whereNotNull('fabric_cutting_id') as $batch) {
            // Input manual (saldo awal) bukan hasil kerja pemotong pada periode ini.
            $cutter = (int) ($cutterOf[$batch->fabric_cutting_id] ?? 0);
            foreach ($batch->items as $item) {
                $pieces[$cutter][$item->product_id] = ($pieces[$cutter][$item->product_id] ?? 0) + (int) $item->quantity;
            }
        }

        // Kain terpakai per pemotong × kain.
        $used = [];
        $rolls = [];
        foreach ($movements as $movement) {
            $cutter = (int) ($cutterOf[$movement->fabric_cutting_id] ?? 0);
            $used[$cutter][$movement->fabric_id] = ($used[$cutter][$movement->fabric_id] ?? 0) - (float) $movement->quantity;
            if ($movement->type === FabricMovement::TYPE_OUT) {
                $rolls[$cutter][$movement->fabric_roll_id] = true;
            }
        }

        // Kain reject/hilang di cutting (tanggal ditemukan), dipisah dari kain terpakai.
        $lostRows = FabricLoss::query()->active()
            ->where('stage', FabricLoss::STAGE_CUTTING)
            ->whereNotNull('fabric_cutting_id')
            ->whereBetween('date', [$this->from->toDateString(), $this->to->toDateString().' 23:59:59'])
            ->get(['fabric_cutting_id', 'fabric_id', 'quantity']);
        $missingCuttings = $lostRows->pluck('fabric_cutting_id')->unique()->diff($cutterOf->keys());
        if ($missingCuttings->isNotEmpty()) {
            $cutterOf = $cutterOf->union(FabricCutting::query()->whereIn('id', $missingCuttings)->pluck('employee_id', 'id'));
        }
        $lost = [];
        foreach ($lostRows as $row) {
            $cutter = (int) ($cutterOf[$row->fabric_cutting_id] ?? 0);
            $lost[$cutter][$row->fabric_id] = ($lost[$cutter][$row->fabric_id] ?? 0) + (float) $row->quantity;
        }

        $productIds = collect($pieces)->flatMap(fn ($rows) => array_keys($rows))->unique();
        $products = static::products($productIds);
        $usages = FabricUsage::query()->whereIn('product_id', $productIds)->get(['product_id', 'fabric_id', 'quantity']);

        // Standar BOM = pcs hasil potong × pemakaian kain per pcs.
        $standard = [];
        foreach ($pieces as $cutter => $rows) {
            foreach ($rows as $productId => $quantity) {
                foreach ($usages->where('product_id', $productId) as $usage) {
                    $standard[$cutter][$usage->fabric_id] = ($standard[$cutter][$usage->fabric_id] ?? 0) + $quantity * (float) $usage->quantity;
                }
            }
        }

        $cutterIds = collect(array_keys($used))->merge(array_keys($pieces))->merge(array_keys($lost))->unique();
        $employees = Employee::query()->whereIn('id', $cutterIds->filter())->get(['id', 'name', 'position'])->keyBy('id');
        $fabricIds = collect($used)->merge($standard)->merge($lost)->flatMap(fn ($rows) => array_keys($rows))->unique();
        $fabrics = Fabric::query()->whereIn('id', $fabricIds)->get()->keyBy('id');
        $name = fn (int $id) => $id ? ($employees[$id]->name ?? '—') : 'Tanpa pemotong';

        $this->cutters = $cutterIds
            ->map(fn (int $id) => [
                'id' => $id,
                'name' => $name($id),
                'position' => $id ? ($employees[$id]->position ?? null) : null,
                'cuttings' => $cuttings->where('employee_id', $id ?: null)
                    ->filter(fn ($cutting) => $cutting->created_at->between($this->from, $this->to))->count(),
                'rolls' => count($rolls[$id] ?? []),
                'pieces' => array_sum($pieces[$id] ?? []),
                'products' => count($pieces[$id] ?? []),
                'groups' => collect(array_keys($pieces[$id] ?? []))->map(fn ($productId) => static::groupKey($products[$productId] ?? null, $productId))->unique()->count(),
            ])
            ->sortByDesc('pieces')
            ->values();

        $this->fabrics = $cutterIds
            ->flatMap(function (int $id) use ($used, $standard, $lost, $fabrics, $name) {
                $ids = array_unique(array_merge(array_keys($used[$id] ?? []), array_keys($standard[$id] ?? []), array_keys($lost[$id] ?? [])));

                return collect($ids)->map(function ($fabricId) use ($id, $used, $standard, $lost, $fabrics, $name) {
                    $actual = round($used[$id][$fabricId] ?? 0, 2);
                    $reject = round($lost[$id][$fabricId] ?? 0, 2);
                    $bom = isset($standard[$id][$fabricId]) ? round($standard[$id][$fabricId], 2) : null;

                    return [
                        'cutter' => $name($id),
                        'fabric' => $fabrics[$fabricId] ?? null,
                        'used' => $actual,
                        // Kain reject/hilang di cutting: termasuk dalam "used", tidak ikut dibandingkan dengan BOM.
                        'lost' => $reject,
                        'standard' => $bom,
                        'difference' => $bom === null ? null : round($actual - $reject - $bom, 2),
                    ];
                })->filter(fn ($row) => $row['fabric']);
            })
            ->values();

        $this->cutterProducts = collect($pieces)
            ->flatMap(fn ($rows, $id) => collect($rows)->map(fn ($quantity, $productId) => [
                'cutter' => $name((int) $id),
                'pieces' => $quantity,
            ] + static::productInfo($products[$productId] ?? null, $productId)))
            ->sortBy([['cutter', 'asc'], ['group', 'asc'], [fn ($a, $b) => strnatcasecmp($a['sku'], $b['sku'])]])
            ->values();

        $this->cutterGroups = static::groupLines($this->cutterProducts, 'cutter', ['pieces']);

        $this->buildTailors($tailorBatches->values(), $products);
    }

    protected function buildTailors(Collection $batches, Collection $products): void
    {
        $received = SewingBatch::receivedFor($batches->pluck('id'));
        $suppliers = Supplier::query()->whereIn('id', $batches->pluck('supplier_id')->unique())->get(['id', 'name'])->keyBy('id');
        $missing = $batches->flatMap(fn ($batch) => $batch->items->pluck('product_id'))->diff($products->keys());
        if ($missing->isNotEmpty()) {
            $products = $products->union(static::products($missing));
        }

        $lines = [];
        foreach ($batches as $batch) {
            $got = $received->get($batch->id, collect());
            foreach ($batch->items as $item) {
                $key = $batch->supplier_id.'-'.$item->product_id;
                $handed = (int) $item->quantity;
                $in = min($handed, (int) ($got[$item->product_id] ?? 0));
                $line = $lines[$key] ?? ['supplier_id' => $batch->supplier_id, 'product_id' => $item->product_id, 'handed' => 0, 'received' => 0, 'open' => 0, 'closed_short' => 0];
                $line['handed'] += $handed;
                $line['received'] += $in;
                $line[$batch->closed_at ? 'closed_short' : 'open'] += $handed - $in;
                $lines[$key] = $line;
            }
        }

        $this->tailorProducts = collect($lines)
            ->map(fn ($line) => $line + [
                'tailor' => $suppliers[$line['supplier_id']]->name ?? '—',
            ] + static::productInfo($products[$line['product_id']] ?? null, $line['product_id']))
            ->sortBy([['tailor', 'asc'], ['group', 'asc'], [fn ($a, $b) => strnatcasecmp($a['sku'], $b['sku'])]])
            ->values();

        $this->tailorGroups = static::groupLines($this->tailorProducts, 'tailor', ['handed', 'received', 'open', 'closed_short']);

        $this->tailors = $batches->groupBy('supplier_id')
            ->map(function ($rows, $supplierId) use ($suppliers) {
                $lines = $this->tailorProducts->where('supplier_id', $supplierId);

                return [
                    'name' => $suppliers[$supplierId]->name ?? '—',
                    'batches' => $rows->count(),
                    'handed' => $lines->sum('handed'),
                    'received' => $lines->sum('received'),
                    'open' => $lines->sum('open'),
                    'closed_short' => $lines->sum('closed_short'),
                    'groups' => $lines->pluck('group_key')->unique()->count(),
                ];
            })
            ->sortByDesc('handed')
            ->values();
    }

    /** @return Collection<int, Product> */
    protected static function products($ids): Collection
    {
        return Product::query()->whereIn('id', $ids)->with('group:id,name')
            ->get(['id', 'sku', 'name', 'product_group_id', 'option1', 'option2'])->keyBy('id');
    }

    /** Kunci produk induk; barang tanpa varian berdiri sendiri. */
    protected static function groupKey(?Product $product, int $productId): string
    {
        return $product?->product_group_id ? 'g'.$product->product_group_id : 'p'.$productId;
    }

    /** @return array<string, mixed> */
    protected static function productInfo(?Product $product, int $productId): array
    {
        $label = $product?->variantLabel() ?? '';

        return [
            'product_id' => $productId,
            'sku' => $product->sku ?? '—',
            'name' => $product->name ?? '—',
            'group_key' => static::groupKey($product, $productId),
            'group' => $product?->group?->name ?? ($product->name ?? '—'),
            'is_variant' => (bool) $product?->product_group_id,
            'variant' => $label !== '' ? $label : ($product->name ?? '—'),
        ];
    }

    /**
     * Satukan baris per SKU menjadi satu baris per pemilik (pemotong/penjahit)
     * × produk induk, dengan rincian varian di dalamnya.
     *
     * @param  array<int, string>  $sums
     */
    protected static function groupLines(Collection $lines, string $owner, array $sums): Collection
    {
        return $lines->groupBy(fn ($line) => $line[$owner].'|'.$line['group_key'])
            ->map(function (Collection $rows) use ($owner, $sums) {
                $first = $rows->first();
                $row = [
                    $owner => $first[$owner],
                    'group' => $first['group'],
                    'is_variant' => $first['is_variant'],
                    'sku' => $first['is_variant'] ? null : $first['sku'],
                    'variant_count' => $rows->count(),
                    'variants' => $rows->values(),
                ];
                foreach ($sums as $key) {
                    $row[$key] = (int) $rows->sum($key);
                }

                return $row;
            })
            ->sortBy([[$owner, 'asc'], [fn ($a, $b) => strnatcasecmp($a['group'], $b['group'])]])
            ->values();
    }
}
