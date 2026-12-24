<?php

namespace App\Services;

use App\Models\Outbound;
use App\Models\Product;
use App\Models\StockAdjustment;
use App\Models\StockMovement;
use App\Models\StockOpname;
use App\Models\User;
use App\Support\StockVarianceFilters;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Barang Sering Selisih: SKU yang saldo sistemnya berkali-kali tidak cocok
 * dengan barang di rak.
 *
 * Hanya membaca data yang sudah ada, dan hanya dalam unit (tanpa harga):
 *  - opname yang sudah diterapkan: hasil hitung dibanding saldo sistem;
 *  - penyesuaian stok & edit stok di Master Barang, menurut alasannya;
 *  - substitusi di QC Kemas karena "stok habis": sistem mengira barangnya
 *    ada, tetapi raknya kosong (stok hantu). Tidak mengubah saldo, jadi
 *    dihitung sebagai kejadian, bukan sebagai unit kurang/lebih.
 *
 * Barang rusak tidak dihitung sebagai selisih: barangnya ada, hanya
 * pindah ke saldo rusak.
 */
class StockVarianceService
{
    /** Selisih sebanyak ini (atau lebih) dalam periode = Rawan. */
    public const RAWAN = 3;

    public const SOURCE_OPNAME = 'opname';

    public const SOURCE_LOST = 'hilang';

    public const SOURCE_WRONG_INPUT = 'salah_input';

    public const SOURCE_FOUND = 'ditemukan';

    public const SOURCE_OTHER = 'lainnya';

    public const SOURCE_PHANTOM = 'stok_hantu';

    public const SOURCES = [
        self::SOURCE_OPNAME => 'Opname',
        self::SOURCE_LOST => 'Barang hilang',
        self::SOURCE_WRONG_INPUT => 'Salah input',
        self::SOURCE_FOUND => 'Ditemukan kembali',
        self::SOURCE_OTHER => 'Lainnya',
        self::SOURCE_PHANTOM => 'Stok habis di QC',
    ];

    /** Alasan penyesuaian → sumber selisih. Alasan rusak sengaja tidak ada. */
    protected const ADJUSTMENT_REASONS = [
        'Stok opname' => self::SOURCE_OPNAME,
        'Barang hilang' => self::SOURCE_LOST,
        'Koreksi salah input' => self::SOURCE_WRONG_INPUT,
        'Barang ditemukan kembali' => self::SOURCE_FOUND,
        'Lainnya' => self::SOURCE_OTHER,
    ];

    /** Penanda catatan dokumen yang dibuat oleh Edit Stok di Master Barang. */
    public const EDIT_STOCK_NOTE = 'Edit stok langsung dari Master Barang';

    /** @var array<string, Collection<int, object>> */
    protected array $eventCache = [];

    /**
     * Semua kejadian selisih pada periode, satu baris per SKU per dokumen.
     *
     * @return Collection<int, object{product_id: int, at: string, source: string, quantity: int, phantom_units: int, document: string, document_id: int, document_type: string, user_id: ?int, approver_id: ?int, edit_stock: bool, opname_id: ?int, note: ?string}>
     */
    public function events(StockVarianceFilters $filters, ?int $productId = null): Collection
    {
        $events = $this->periodEvents($filters, $productId);

        return match ($source = $filters->internalSource()) {
            null => $events,
            StockVarianceFilters::EDIT_STOCK => $events->where('edit_stock', true)->values(),
            default => $events->where('source', $source)->values(),
        };
    }

    /** Semua kejadian pada periode tanpa saringan sumber (disimpan per permintaan). */
    protected function periodEvents(StockVarianceFilters $filters, ?int $productId = null): Collection
    {
        $key = $filters->from->toDateString().'|'.$filters->to->toDateString().'|'.$productId;

        return $this->eventCache[$key] ??= $this->opnameEvents($filters, $productId)
            ->concat($this->adjustmentEvents($filters, $productId))
            ->concat($this->phantomEvents($filters, $productId))
            ->sortByDesc('at')
            ->values();
    }

    protected function opnameEvents(StockVarianceFilters $filters, ?int $productId): Collection
    {
        return DB::table('stock_opname_items as i')
            ->join('stock_opnames as o', 'o.id', '=', 'i.stock_opname_id')
            ->where('o.status', StockOpname::STATUS_POSTED)
            ->whereBetween('o.date', [$filters->from->toDateString(), $filters->to->toDateString()])
            ->whereNotNull('i.applied_difference')
            ->where('i.applied_difference', '!=', 0)
            ->when($productId, fn ($query) => $query->where('i.product_id', $productId))
            ->get([
                'i.product_id', 'i.applied_difference', 'i.counted_by', 'i.counted_at', 'i.note',
                'o.id as opname_id', 'o.code', 'o.date', 'o.posted_at', 'o.approved_by',
            ])
            ->map(fn ($row) => (object) [
                'product_id' => (int) $row->product_id,
                'at' => (string) ($row->posted_at ?? $row->date),
                'source' => self::SOURCE_OPNAME,
                'quantity' => (int) $row->applied_difference,
                'phantom_units' => 0,
                'document' => $row->code,
                'document_id' => (int) $row->opname_id,
                'document_type' => 'opname',
                'user_id' => $row->counted_by ? (int) $row->counted_by : null,
                'approver_id' => $row->approved_by ? (int) $row->approved_by : null,
                'edit_stock' => false,
                'opname_id' => (int) $row->opname_id,
                'note' => $row->note,
            ]);
    }

    protected function adjustmentEvents(StockVarianceFilters $filters, ?int $productId): Collection
    {
        return DB::table('stock_adjustment_items as i')
            ->join('stock_adjustments as a', 'a.id', '=', 'i.stock_adjustment_id')
            ->where('a.status', StockAdjustment::STATUS_POSTED)
            ->where('a.bucket', StockMovement::BUCKET_GOOD)
            ->whereIn('a.reason', array_keys(self::ADJUSTMENT_REASONS))
            ->whereBetween('a.date', [$filters->from->toDateString(), $filters->to->toDateString()])
            ->whereNotNull('i.applied_difference')
            ->where('i.applied_difference', '!=', 0)
            ->when($productId, fn ($query) => $query->where('i.product_id', $productId))
            ->get([
                'i.product_id', 'i.applied_difference', 'i.note as line_note',
                'a.id as adjustment_id', 'a.code', 'a.date', 'a.posted_at', 'a.reason', 'a.note',
                'a.user_id', 'a.approved_by',
            ])
            ->map(fn ($row) => (object) [
                'product_id' => (int) $row->product_id,
                'at' => (string) ($row->posted_at ?? $row->date),
                'source' => self::ADJUSTMENT_REASONS[$row->reason],
                'quantity' => (int) $row->applied_difference,
                'phantom_units' => 0,
                'document' => $row->code,
                'document_id' => (int) $row->adjustment_id,
                'document_type' => 'adjustment',
                'user_id' => $row->user_id ? (int) $row->user_id : null,
                'approver_id' => $row->approved_by ? (int) $row->approved_by : null,
                'edit_stock' => str_starts_with((string) $row->note, self::EDIT_STOCK_NOTE),
                'opname_id' => null,
                'note' => $row->line_note ?: $row->note,
            ]);
    }

    protected function phantomEvents(StockVarianceFilters $filters, ?int $productId): Collection
    {
        return DB::table('outbound_items as i')
            ->join('outbounds as o', 'o.id', '=', 'i.outbound_id')
            ->where('i.substitution_reason', 'stok_habis')
            ->whereNotNull('i.substituted_from_id')
            ->where('i.substituted_at', '>=', $filters->from->startOfDay())
            ->where('i.substituted_at', '<', $filters->to->addDay()->startOfDay())
            ->when($productId, fn ($query) => $query->where('i.substituted_from_id', $productId))
            ->get([
                'i.substituted_from_id', 'i.quantity', 'i.substituted_by', 'i.substituted_at', 'i.substitution_note',
                'o.id as outbound_id', 'o.code', 'o.tracking_number',
            ])
            ->map(fn ($row) => (object) [
                'product_id' => (int) $row->substituted_from_id,
                'at' => (string) $row->substituted_at,
                'source' => self::SOURCE_PHANTOM,
                'quantity' => 0,
                'phantom_units' => (int) $row->quantity,
                'document' => $row->tracking_number ?: $row->code,
                'document_id' => (int) $row->outbound_id,
                'document_type' => 'outbound',
                'user_id' => $row->substituted_by ? (int) $row->substituted_by : null,
                'approver_id' => null,
                'edit_stock' => false,
                'opname_id' => null,
                'note' => $row->substitution_note,
            ]);
    }

    /**
     * Ringkasan per SKU, sudah disaring dan diurutkan.
     *
     * @return Collection<int, object>
     */
    public function rows(StockVarianceFilters $filters): Collection
    {
        $events = $this->events($filters);

        if ($events->isEmpty()) {
            return collect();
        }

        $products = Product::query()
            ->whereIn('id', $events->pluck('product_id')->unique())
            // Gambar varian jatuh ke gambar induknya bila kosong.
            ->with('group:id,name,image_path')
            ->get(['id', 'sku', 'name', 'unit', 'location', 'image_path', 'product_group_id', 'option1', 'option2', 'stock', 'category', 'type'])
            ->keyBy('id');

        $outgoing = $this->outgoingUnits($filters, $products->keys()->all());
        $users = $this->userNames($events);

        $rows = $events->groupBy('product_id')->map(function (Collection $group, $productId) use ($products, $outgoing, $users) {
            $product = $products->get($productId);

            if (! $product) {
                return null;
            }

            $short = (int) -$group->where('quantity', '<', 0)->sum('quantity');
            $surplus = (int) $group->where('quantity', '>', 0)->sum('quantity');
            $out = (int) ($outgoing[$productId] ?? 0);
            $last = $group->sortByDesc('at')->first();

            return (object) [
                'product' => $product,
                'events' => $group->count(),
                'short' => $short,
                'surplus' => $surplus,
                'net' => $surplus - $short,
                'phantom' => $group->where('source', self::SOURCE_PHANTOM)->count(),
                'phantom_units' => (int) $group->sum('phantom_units'),
                'sources' => $group->countBy('source')->sortDesc()->all(),
                'edit_stock' => $group->where('edit_stock', true)->count(),
                'outgoing' => $out,
                // Unit kurang dibanding unit yang keluar: 5% berarti dari
                // setiap 100 unit yang terjual, 5 hilang dari catatan.
                'ratio' => $out > 0 ? round($short / $out * 100, 1) : null,
                'last_at' => CarbonImmutable::parse($last->at),
                'last_by' => $users[$last->user_id] ?? null,
                'rawan' => $group->count() >= self::RAWAN,
            ];
        })->filter()->values();

        return $this->filterAndSort($rows, $filters);
    }

    protected function filterAndSort(Collection $rows, StockVarianceFilters $filters): Collection
    {
        $search = mb_strtolower((string) $filters->search);

        $rows = $rows
            ->when($search !== '', fn (Collection $rows) => $rows->filter(fn ($row) => str_contains(mb_strtolower($row->product->sku.' '.$row->product->name.' '.$row->product->location), $search)))
            ->when($filters->location !== null, fn (Collection $rows) => $rows->filter(fn ($row) => $filters->location === StockVarianceFilters::NO_LOCATION
                ? blank($row->product->location)
                : $row->product->location === $filters->location))
            ->when($filters->view === 'rawan', fn (Collection $rows) => $rows->where('rawan', true))
            ->when($filters->view === 'kurang', fn (Collection $rows) => $rows->where('short', '>', 0))
            ->when($filters->view === 'lebih', fn (Collection $rows) => $rows->where('surplus', '>', 0))
            ->when($filters->view === 'hantu', fn (Collection $rows) => $rows->where('phantom', '>', 0));

        $sorted = match ($filters->sort) {
            'kurang' => $rows->sortBy([['short', 'desc'], ['events', 'desc']]),
            'lebih' => $rows->sortBy([['surplus', 'desc'], ['events', 'desc']]),
            'rasio' => $rows->sortBy([[fn ($a, $b) => ($b->ratio ?? -1) <=> ($a->ratio ?? -1)], ['short', 'desc']]),
            'terbaru' => $rows->sortByDesc(fn ($row) => $row->last_at->timestamp),
            'sku' => $rows->sortBy(fn ($row) => $row->product->sku),
            default => $rows->sortBy([['events', 'desc'], ['short', 'desc'], ['surplus', 'desc']]),
        };

        return $sorted->values();
    }

    /**
     * @return array{products: int, rawan: int, short: int, surplus: int, phantom: int, accuracy: ?float, counted_lines: int, matched_lines: int}
     */
    public function summary(StockVarianceFilters $filters, ?Collection $rows = null): array
    {
        $all = $this->rows($filters->withoutRowFilters());

        $lines = DB::table('stock_opname_items as i')
            ->join('stock_opnames as o', 'o.id', '=', 'i.stock_opname_id')
            ->where('o.status', StockOpname::STATUS_POSTED)
            ->whereBetween('o.date', [$filters->from->toDateString(), $filters->to->toDateString()])
            ->whereNotNull('i.applied_difference')
            ->selectRaw('COUNT(*) as counted')
            ->selectRaw('SUM(CASE WHEN i.applied_difference = 0 THEN 1 ELSE 0 END) as matched')
            ->first();

        $counted = (int) ($lines->counted ?? 0);
        $matched = (int) ($lines->matched ?? 0);

        return [
            'products' => $all->count(),
            'rawan' => $all->where('rawan', true)->count(),
            'short' => (int) $all->sum('short'),
            'surplus' => (int) $all->sum('surplus'),
            'phantom' => (int) $all->sum('phantom'),
            'accuracy' => $counted > 0 ? round($matched / $counted * 100, 1) : null,
            'counted_lines' => $counted,
            'matched_lines' => $matched,
        ];
    }

    /**
     * Varian satu induk yang dalam opname yang sama berselisih berlawanan
     * dengan jumlah mirip (M −3, L +3): kemungkinan tertukar saat diambil
     * atau ditaruh, bukan hilang.
     *
     * @return Collection<int, object{opname: string, opname_id: int, at: CarbonImmutable, short: Product, short_qty: int, surplus: Product, surplus_qty: int}>
     */
    public function swaps(StockVarianceFilters $filters): Collection
    {
        // Pasangan tertukar selalu dari opname, apa pun sumber yang dipilih.
        $events = $this->periodEvents($filters)->where('source', self::SOURCE_OPNAME)->whereNotNull('opname_id');

        if ($events->isEmpty()) {
            return collect();
        }

        $products = Product::query()
            ->whereIn('id', $events->pluck('product_id')->unique())
            ->whereNotNull('product_group_id')
            ->get(['id', 'sku', 'name', 'unit', 'location', 'product_group_id', 'option1', 'option2'])
            ->keyBy('id');

        $pairs = collect();

        foreach ($events->groupBy('opname_id') as $opnameEvents) {
            $byGroup = $opnameEvents
                ->filter(fn ($event) => $products->has($event->product_id))
                ->groupBy(fn ($event) => $products[$event->product_id]->product_group_id);

            foreach ($byGroup as $groupEvents) {
                $shorts = $groupEvents->where('quantity', '<', 0)->sortBy('quantity')->values();
                $surpluses = $groupEvents->where('quantity', '>', 0)->sortByDesc('quantity')->values()->all();

                foreach ($shorts as $short) {
                    foreach ($surpluses as $index => $surplus) {
                        $a = abs($short->quantity);
                        $b = $surplus->quantity;

                        // "Mirip": selisih kedua angka paling banyak seperempat
                        // dari yang lebih besar (minimal 1 unit).
                        if (abs($a - $b) <= max(1, intdiv(max($a, $b), 4))) {
                            $pairs->push((object) [
                                'opname' => $short->document,
                                'opname_id' => $short->opname_id,
                                'at' => CarbonImmutable::parse($short->at),
                                'short' => $products[$short->product_id],
                                'short_qty' => $a,
                                'surplus' => $products[$surplus->product_id],
                                'surplus_qty' => $b,
                            ]);
                            unset($surpluses[$index]);

                            break;
                        }
                    }
                }
            }
        }

        return $pairs->sortByDesc(fn ($pair) => $pair->at->timestamp)->values();
    }

    /**
     * Rak mana yang paling sering selisih (menurut lokasi rak barang saat ini).
     *
     * @param  Collection<int, object>  $rows
     * @return Collection<int, object{location: ?string, products: int, events: int, short: int, surplus: int, rawan: int}>
     */
    public function byLocation(Collection $rows): Collection
    {
        return $rows->groupBy(fn ($row) => $row->product->location ?: '')
            ->map(fn (Collection $group, $location) => (object) [
                'location' => $location !== '' ? $location : null,
                'products' => $group->count(),
                'events' => (int) $group->sum('events'),
                'short' => (int) $group->sum('short'),
                'surplus' => (int) $group->sum('surplus'),
                'rawan' => $group->where('rawan', true)->count(),
            ])
            ->sortBy([['events', 'desc'], ['short', 'desc']])
            ->values();
    }

    /**
     * Siapa yang paling sering mencatat dan menyetujui selisih. Untuk melihat
     * siapa yang perlu dibimbing cara menghitung atau mencatat, bukan untuk
     * menyalahkan: selisih paling sering ditemukan oleh yang paling rajin
     * menghitung.
     *
     * @return Collection<int, object{name: string, recorded: int, approved: int, short: int, surplus: int, products: int}>
     */
    public function byUser(StockVarianceFilters $filters): Collection
    {
        $events = $this->events($filters);
        $names = $this->userNames($events);

        $recorded = $events->whereNotNull('user_id')->groupBy('user_id');
        $approved = $events->whereNotNull('approver_id')->groupBy('approver_id');

        return collect(array_unique([...$recorded->keys()->all(), ...$approved->keys()->all()]))
            ->map(function ($userId) use ($recorded, $approved, $names) {
                $mine = $recorded->get($userId, collect());

                return (object) [
                    'name' => $names[$userId] ?? 'Pengguna #'.$userId,
                    'recorded' => $mine->count(),
                    'approved' => $approved->get($userId, collect())->count(),
                    'short' => (int) -$mine->where('quantity', '<', 0)->sum('quantity'),
                    'surplus' => (int) $mine->where('quantity', '>', 0)->sum('quantity'),
                    'phantom' => $mine->where('source', self::SOURCE_PHANTOM)->count(),
                    'products' => $mine->pluck('product_id')->unique()->count(),
                ];
            })
            ->sortBy([['recorded', 'desc'], ['approved', 'desc']])
            ->values();
    }

    /**
     * Satu SKU: ringkasan plus seluruh kejadiannya untuk halaman detail.
     */
    public function product(Product $product, StockVarianceFilters $filters): array
    {
        $events = $this->events($filters, $product->id);
        $users = $this->userNames($events);
        $outgoing = (int) ($this->outgoingUnits($filters, [$product->id])[$product->id] ?? 0);
        $short = (int) -$events->where('quantity', '<', 0)->sum('quantity');

        return [
            'events' => $events->map(fn ($event) => (object) [
                ...(array) $event,
                'at' => CarbonImmutable::parse($event->at),
                'user' => $users[$event->user_id] ?? null,
                'approver' => $users[$event->approver_id] ?? null,
                'url' => $this->documentUrl($event),
            ]),
            'short' => $short,
            'surplus' => (int) $events->where('quantity', '>', 0)->sum('quantity'),
            'phantom' => $events->where('source', self::SOURCE_PHANTOM)->count(),
            'count' => $events->count(),
            'outgoing' => $outgoing,
            'ratio' => $outgoing > 0 ? round($short / $outgoing * 100, 1) : null,
            'rawan' => $events->count() >= self::RAWAN,
        ];
    }

    /**
     * Jumlah SKU Rawan yang selisih terakhirnya dalam beberapa hari ini, untuk
     * peringatan di Beranda.
     */
    public function recentRawanCount(int $days = 7): int
    {
        $filters = StockVarianceFilters::default();
        $since = now()->subDays($days);

        return $this->rows($filters)
            ->filter(fn ($row) => $row->rawan && $row->last_at->greaterThanOrEqualTo($since))
            ->count();
    }

    public function documentUrl(object $event): ?string
    {
        return match ($event->document_type) {
            'opname' => route('admin.opnames.show', $event->document_id),
            'adjustment' => route('admin.adjustments.show', $event->document_id),
            'outbound' => route('admin.outbounds.show', $event->document_id),
            default => null,
        };
    }

    /**
     * Unit yang keluar karena terjual (dokumen penjualan) pada periode.
     *
     * @param  array<int>  $productIds
     * @return array<int, int>
     */
    protected function outgoingUnits(StockVarianceFilters $filters, array $productIds): array
    {
        if ($productIds === []) {
            return [];
        }

        $units = [];

        foreach (array_chunk($productIds, 500) as $chunk) {
            $rows = DB::table('stock_movements')
                ->whereIn('product_id', $chunk)
                ->where('type', 'out')
                ->where('bucket', StockMovement::BUCKET_GOOD)
                ->where('reference_type', Outbound::class)
                ->where('created_at', '>=', $filters->from->startOfDay())
                ->where('created_at', '<', $filters->to->addDay()->startOfDay())
                ->groupBy('product_id')
                ->selectRaw('product_id, SUM(quantity) as units')
                ->get();

            foreach ($rows as $row) {
                $units[(int) $row->product_id] = (int) $row->units;
            }
        }

        return $units;
    }

    /** @return array<int, string> */
    protected function userNames(Collection $events): array
    {
        $ids = $events->pluck('user_id')->concat($events->pluck('approver_id'))->filter()->unique()->values();

        return $ids->isEmpty() ? [] : User::query()->whereIn('id', $ids)->pluck('name', 'id')->all();
    }
}
