<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Fabric;
use App\Models\Product;
use App\Models\ShipmentOrder;
use App\Models\Supplier;
use App\Services\OrderPlanner;
use App\Services\TableExport;
use App\Support\FabricNeeds;
use App\Support\PackingList;
use App\Support\ProductionPlan;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Carbon;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Kebutuhan Kain: dari Rencana Produksi (barang yang harus diproduksi karena
 * stok barang jadi tidak cukup untuk pesanan) dikalikan pemakaian kain per
 * barang, dibandingkan dengan sisa roll kain.
 */
class FabricNeedController extends Controller implements HasMiddleware
{
    /** Saringan status per jenis kain. */
    public const STATUSES = [
        'kurang' => 'Kurang',
        'cukup' => 'Cukup',
        'menipis' => 'Cukup, sisa di bawah minimum',
        'cutting' => 'Ada yang masih di Cutting',
    ];

    public const SORTS = [
        '' => 'Kurang terbanyak',
        'kebutuhan' => 'Kebutuhan terbesar',
        'diproduksi' => 'Sisa diproduksi terbanyak',
        'stok' => 'Stok kain tersedikit',
        'sisa' => 'Sisa setelahnya terkecil',
        'sku' => 'SKU kain A–Z',
        'nama' => 'Nama kain A–Z',
    ];

    /** Semua saringan halaman ini, untuk tombol reset dan tautan. */
    public const FILTER_KEYS = [
        'jenis', 'tahap', 'dari', 'sampai', 'store', 'courier',
        'barang', 'kategori', 'kain', 'pemasok', 'satuan', 'status', 'urut',
    ];

    public static function middleware(): array
    {
        return [new Middleware('can:fabrics.view')];
    }

    public function index(Request $request, OrderPlanner $planner): View
    {
        $planner->refresh();

        return view('admin.fabric-needs.index', $this->data($request) + [
            'kinds' => PoDeadlineController::KINDS,
            'stages' => PoDeadlineController::STAGES,
            'stores' => ShipmentOrder::filterOptions('store_name'),
            'couriers' => ShipmentOrder::filterOptions('courier'),
            'categories' => Product::query()->whereNotNull('category')->where('category', '!=', '')->distinct()->orderBy('category')->pluck('category'),
            'suppliers' => Supplier::query()->whereIn('id', Fabric::query()->whereNotNull('supplier_id')->select('supplier_id'))->orderBy('name')->get(['id', 'name']),
            'units' => Fabric::query()->whereNotNull('unit')->distinct()->orderBy('unit')->pluck('unit'),
        ]);
    }

    public function export(Request $request, OrderPlanner $planner): StreamedResponse
    {
        $planner->refresh();
        $data = $this->data($request);
        /** @var FabricNeeds $needs */
        $needs = $data['needs'];

        $export = TableExport::make('Kebutuhan Kain')
            ->note($data['description'])
            ->note('Kebutuhan = (harus diproduksi − hasil potong di gudang & penjahit) × pemakaian kain per unit, dikurangi kain yang masih di Cutting.');

        $export->sheet('Per Jenis Kain', [
            ['SKU Kain', 'text'], ['Nama Kain', 'text'], ['Satuan', 'text'], ['Unit Harus Diproduksi', 'sum'],
            ['Kebutuhan', 'number'], ['Masih di Cutting', 'number'], ['Sisa Kebutuhan', 'number'], ['Stok Kain', 'number'], ['Roll Berisi', 'number'], ['Kurang', 'number'],
        ], $needs->rows->map(fn (array $row) => [
            $row['fabric']->sku, $row['fabric']->displayName(), $row['fabric']->unit, $row['units'],
            $row['need'], $row['in_cutting'], $row['remaining'], $row['stock'], $row['open_rolls'], $row['short'],
        ]));

        $export->sheet('Rincian per Barang', [
            ['SKU Kain', 'text'], ['Nama Kain', 'text'], ['SKU Barang', 'text'], ['Nama Barang', 'text'],
            ['Harus Diproduksi', 'sum'], ['Sudah Dipotong (Gudang & Penjahit)', 'sum'], ['Sisa Diproduksi', 'sum'], ['Pemakaian / Unit', 'number'], ['Kebutuhan Kain', 'number'], ['Satuan', 'text'],
        ], $needs->rows->flatMap(fn (array $row) => $row['products']->map(fn (array $product) => [
            $row['fabric']->sku, $row['fabric']->displayName(), $product['sku'], $product['name'],
            $product['short'], $product['wip'], $product['net'], $product['usage'], $product['need'], $row['fabric']->unit,
        ])));

        if ($needs->missing->isNotEmpty()) {
            $export->sheet('Belum Ada Pemakaian Kain', [
                ['SKU Barang', 'text'], ['Nama Barang', 'text'], ['Harus Diproduksi', 'sum'],
            ], $needs->missing->map(fn (array $row) => [$row['sku'], $row['name'], $row['short']]));
        }

        return $export->download('kebutuhan-kain-'.$data['from']->format('Y-m-d').'-sd-'.$data['to']->format('Y-m-d').'.xlsx');
    }

    /** @return array<string, mixed> */
    protected function data(Request $request): array
    {
        $kind = array_key_exists((string) $request->input('jenis'), PoDeadlineController::KINDS) ? (string) $request->input('jenis') : 'po';
        $stage = array_key_exists((string) $request->input('tahap'), PoDeadlineController::STAGES) ? (string) $request->input('tahap') : '';
        $deadlines = app(PoDeadlineController::class);
        $base = fn () => $deadlines->base($request, $kind, $stage);

        [$from, $to] = $this->period($request, $base);
        $dates = ProductionPlan::datesFrom(null, $from->format('Y-m-d'), $to->format('Y-m-d'));
        $plan = ProductionPlan::for($base, $dates, PackingList::BY_PRODUCT);

        $needs = FabricNeeds::from($plan, $this->productIds($request));
        $needs = $this->filterFabrics($needs, $request)
            ->sortBy(array_key_exists((string) $request->input('urut'), self::SORTS) ? (string) $request->input('urut') : '');

        $description = collect([
            'Jenis: '.PoDeadlineController::KINDS[$kind],
            $stage !== '' ? 'Tahap: '.PoDeadlineController::STAGES[$stage] : null,
            'Batas kirim: '.PoDeadlineController::describeDates($dates),
            $request->filled('store') ? 'Toko: '.$request->string('store') : null,
            $request->filled('courier') ? 'Kurir: '.$request->string('courier') : null,
            $request->filled('barang') ? 'Barang: '.$request->string('barang') : null,
            $request->filled('kategori') ? 'Kategori: '.$request->string('kategori') : null,
            $request->filled('kain') ? 'Kain: '.$request->string('kain') : null,
            $request->filled('pemasok') ? 'Pemasok: '.(Supplier::query()->whereKey((int) $request->input('pemasok'))->value('name') ?? '—') : null,
            $request->filled('satuan') ? 'Satuan: '.$request->string('satuan') : null,
            isset(self::STATUSES[(string) $request->input('status')]) ? 'Status: '.self::STATUSES[(string) $request->input('status')] : null,
            'Dikurangi hasil potong (gudang & penjahit) & kain di Cutting',
        ])->filter()->implode(' · ');

        return [
            'needs' => $needs,
            'plan' => $plan,
            'kind' => $kind,
            'stage' => $stage,
            'from' => $from,
            'to' => $to,
            'description' => $description,
            'activeFilters' => collect(self::FILTER_KEYS)->filter(fn (string $key) => $request->filled($key))->count(),
            'productionUrl' => route('admin.orders.deadlines.production', array_filter([
                'dari' => $from->format('Y-m-d'),
                'sampai' => $to->format('Y-m-d'),
                'jenis' => $kind,
                'tahap' => $stage,
                'store' => $request->input('store'),
                'courier' => $request->input('courier'),
            ], fn ($value) => filled($value))),
        ];
    }

    /**
     * Saringan barang (cari SKU / nama, kategori). Null bila tidak disaring.
     *
     * @return \Illuminate\Support\Collection<int, int>|null
     */
    protected function productIds(Request $request): ?\Illuminate\Support\Collection
    {
        if (! $request->filled('barang') && ! $request->filled('kategori')) {
            return null;
        }

        return Product::query()
            ->when($request->filled('barang'), fn ($query) => $query->search(trim((string) $request->input('barang'))))
            ->when($request->filled('kategori'), fn ($query) => $query->where('category', (string) $request->input('kategori')))
            ->pluck('id');
    }

    /** Saringan per jenis kain: cari kain, pemasok, satuan, status. */
    protected function filterFabrics(FabricNeeds $needs, Request $request): FabricNeeds
    {
        $term = mb_strtolower(trim((string) $request->input('kain')));
        $supplier = $request->filled('pemasok') ? (int) $request->input('pemasok') : null;
        $unit = (string) $request->input('satuan');
        $status = (string) $request->input('status');

        if ($term === '' && $supplier === null && $unit === '' && ! isset(self::STATUSES[$status])) {
            return $needs;
        }

        return $needs->filter(function (array $row) use ($term, $supplier, $unit, $status) {
            /** @var Fabric $fabric */
            $fabric = $row['fabric'];

            if ($term !== '' && ! str_contains(mb_strtolower($fabric->sku.' '.$fabric->name.' '.$fabric->color), $term)) {
                return false;
            }

            if ($supplier !== null && (int) $fabric->supplier_id !== $supplier) {
                return false;
            }

            if ($unit !== '' && $fabric->unit !== $unit) {
                return false;
            }

            return match ($status) {
                'kurang' => $row['short'] > 0,
                'cukup' => $row['short'] <= 0,
                'menipis' => $row['short'] <= 0 && $row['after'] < (float) $fabric->min_stock,
                'cutting' => $row['in_cutting'] > 0,
                default => true,
            };
        });
    }

    /**
     * Rentang batas kirim. Bawaannya: dari batas kirim terlama yang belum
     * dikirim (paling jauh 30 hari ke belakang) sampai 30 hari ke depan.
     * Paling panjang 62 hari, sama dengan Rencana Produksi.
     *
     * @return array{0: Carbon, 1: Carbon}
     */
    protected function period(Request $request, \Closure $base): array
    {
        $today = Carbon::today();
        $from = $this->date($request->input('dari'));
        $to = $this->date($request->input('sampai'));

        if (! $from) {
            $earliest = $base()->toBase()->whereNotNull('shipment_orders.ship_by')->min('shipment_orders.ship_by');
            $from = $earliest ? Carbon::parse($earliest)->startOfDay() : $today->copy();
            $from = $from->max($today->copy()->subDays(30))->min($today->copy());
        }

        $to ??= $today->copy()->addDays(30);

        if ($to->lt($from)) {
            [$from, $to] = [$to, $from];
        }

        if ($from->diffInDays($to) >= ProductionPlan::MAX_DATES) {
            $to = $from->copy()->addDays(ProductionPlan::MAX_DATES - 1);
        }

        return [$from, $to];
    }

    protected function date(mixed $value): ?Carbon
    {
        return is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) && strtotime($value)
            ? Carbon::parse($value)->startOfDay()
            : null;
    }
}
