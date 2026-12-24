<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\StockOpname;
use App\Services\ExternalShortageService;
use App\Services\StockVarianceService;
use App\Services\TableExport;
use App\Support\Listing;
use App\Support\StockVarianceFilters;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Laporan Stok > Barang Sering Selisih.
 *
 * Saldo Stok menjawab "berapa stoknya". Halaman ini menjawab "SKU mana yang
 * angkanya tidak bisa dipercaya": berkali-kali tidak cocok saat opname,
 * dikoreksi karena hilang atau salah input, atau raknya kosong saat QC
 * Kemas padahal sistem mengira masih ada. Semuanya dalam unit, tanpa harga.
 */
class StockVarianceController extends Controller implements HasMiddleware
{
    public const TABS = [
        'sku' => 'Per SKU',
        'tertukar' => 'Varian Tertukar',
        'rak' => 'Per Rak',
        'petugas' => 'Per Petugas',
        'luar' => 'Kurang dari Pihak Luar',
    ];

    public function __construct(
        protected StockVarianceService $variance,
        protected ExternalShortageService $external,
    ) {}

    public static function middleware(): array
    {
        return [
            new Middleware('can:reports.view', only: ['index', 'show']),
            new Middleware('can:reports.export', only: ['export', 'pdf']),
            new Middleware('can:opnames.create', only: ['opname']),
        ];
    }

    public function index(Request $request): View
    {
        $filters = StockVarianceFilters::fromRequest($request);
        $tab = array_key_exists($request->string('tab')->value(), self::TABS) ? $request->string('tab')->value() : 'sku';

        // Sumber pihak luar (penerimaan, penjahit, ...) ada di tab sendiri;
        // sumber di dalam gudang tidak berlaku di tab itu.
        if (StockVarianceFilters::externalSection($filters->source) !== null) {
            $tab = 'luar';
        } elseif ($filters->source !== null && $tab === 'luar') {
            $tab = 'sku';
        }

        $data = [
            'filters' => $filters,
            'tab' => $tab,
            'locations' => $tab === 'luar' ? [] : $this->locations(),
        ];

        // Tab pihak luar punya ringkasan sendiri; kartu selisih gudang tidak dihitung.
        if ($tab !== 'luar') {
            $data['summary'] = $this->variance->summary($filters);
        }

        $data += match ($tab) {
            'tertukar' => ['swaps' => Listing::collection($this->variance->swaps($filters), $request, [])],
            'rak' => ['locationRows' => Listing::collection($this->variance->byLocation($this->variance->rows($filters)), $request, [])],
            'petugas' => ['userRows' => Listing::collection($this->variance->byUser($filters), $request, [])],
            'luar' => $this->externalData($request, $filters),
            default => ['rows' => Listing::collection($this->variance->rows($filters), $request, [])],
        };

        // Judul kolom menjadi jalan pintas ke pilihan "Urut".
        Listing::presetSort($request, $filters->sort, [
            'kejadian' => 'desc', 'kurang' => 'desc', 'lebih' => 'desc', 'rasio' => 'desc', 'terbaru' => 'desc', 'sku' => 'asc',
        ]);

        return view('admin.reports.variance.index', $data);
    }

    public function show(Request $request, Product $product): View
    {
        $filters = StockVarianceFilters::fromRequest($request);

        return view('admin.reports.variance.show', [
            'product' => $product,
            'filters' => $filters,
            'detail' => $this->variance->product($product, $filters),
        ]);
    }

    public function export(Request $request): StreamedResponse
    {
        $filters = StockVarianceFilters::fromRequest($request);
        $rows = $this->variance->rows($filters);
        $summary = $this->variance->summary($filters);

        $export = TableExport::make('Barang Sering Selisih')
            ->note('Periode '.$filters->label().' · tampilan: '.StockVarianceFilters::VIEWS[$filters->view]
                .($filters->internalSource() ? ' · sumber: '.StockVarianceFilters::internalSources()[$filters->internalSource()] : ''))
            ->note('Akurasi opname: '.($summary['accuracy'] !== null ? str_replace('.', ',', (string) $summary['accuracy']).'% baris cocok' : 'belum ada opname').' · Rawan = selisih '.StockVarianceService::RAWAN.'× atau lebih.');

        $export->sheet('Per SKU', [
            ['SKU', 'text'], ['Nama Barang', 'text'], ['Lokasi Rak', 'text'], ['Kejadian', 'sum'], ['Unit Kurang', 'sum'],
            ['Unit Lebih', 'sum'], ['Bersih', 'sum'], ['Stok Habis di QC (kali)', 'sum'], ['Unit Terjual', 'sum'],
            ['Rasio Kurang (%)', 'number'], ['Rawan', 'text'], ['Sumber', 'text'], ['Selisih Terakhir', 'datetime'], ['Dicatat Oleh', 'text'],
        ], $rows->map(fn ($row) => [
            $row->product->sku, $row->product->name, $row->product->location, $row->events, $row->short,
            $row->surplus, $row->net, $row->phantom, $row->outgoing,
            $row->ratio, $row->rawan ? 'Ya' : '', $this->sourceText($row->sources), $row->last_at->toDateTime(), $row->last_by,
        ]));

        $export->sheet('Varian Tertukar', [
            ['Tanggal', 'date'], ['Opname', 'text'], ['SKU Kurang', 'text'], ['Kurang', 'number'], ['SKU Lebih', 'text'], ['Lebih', 'number'], ['Lokasi Rak', 'text'],
        ], $this->variance->swaps($filters)->map(fn ($pair) => [
            $pair->at->toDateTime(), $pair->opname, $pair->short->sku, $pair->short_qty, $pair->surplus->sku, $pair->surplus_qty,
            collect([$pair->short->location, $pair->surplus->location])->filter()->unique()->implode(' / '),
        ]));

        $export->sheet('Per Rak', [
            ['Lokasi Rak', 'text'], ['SKU Selisih', 'sum'], ['SKU Rawan', 'sum'], ['Kejadian', 'sum'], ['Unit Kurang', 'sum'], ['Unit Lebih', 'sum'],
        ], $this->variance->byLocation($rows)->map(fn ($row) => [
            $row->location ?? 'Belum ada lokasi', $row->products, $row->rawan, $row->events, $row->short, $row->surplus,
        ]));

        $export->sheet('Per Petugas', [
            ['Petugas', 'text'], ['Mencatat', 'sum'], ['Menyetujui', 'sum'], ['SKU', 'sum'], ['Unit Kurang', 'sum'], ['Unit Lebih', 'sum'], ['Stok Habis di QC', 'sum'],
        ], $this->variance->byUser($filters)->map(fn ($row) => [
            $row->name, $row->recorded, $row->approved, $row->products, $row->short, $row->surplus, $row->phantom,
        ]));

        $this->externalSheets($export, $this->external->report($filters->range(), $filters->search));

        return $export->download('barang-sering-selisih-'.now()->format('Y-m-d-Hi').'.xlsx');
    }

    public function pdf(Request $request): Response
    {
        $filters = StockVarianceFilters::fromRequest($request);

        return Pdf::loadView('admin.reports.variance.pdf', [
            'filters' => $filters,
            'rows' => $this->variance->rows($filters),
            'summary' => $this->variance->summary($filters),
            'swaps' => $this->variance->swaps($filters),
            'external' => $this->external->report($filters->range(), $filters->search),
        ])->setPaper('a4', 'landscape')
            ->download('barang-sering-selisih-'.now()->format('Y-m-d-Hi').'.pdf');
    }

    /**
     * SKU yang dicentang langsung jadi draft opname, supaya yang sering
     * selisih dihitung ulang tanpa harus membuka opname seluruh gudang.
     */
    public function opname(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'product_ids' => ['required', 'array', 'min:1', 'max:500'],
            'product_ids.*' => ['integer', 'exists:products,id'],
        ], [
            'product_ids.required' => 'Centang dulu barang yang mau dihitung ulang.',
        ]);

        $products = Product::query()
            ->whereIn('id', $data['product_ids'])
            ->singles()
            ->orderBy('name')
            ->get(['id', 'stock']);

        if ($products->isEmpty()) {
            return back()->with('error', 'Barang yang dipilih tidak bisa diopname (paket bundling tidak punya stok di rak).');
        }

        $opname = DB::transaction(function () use ($products) {
            $opname = StockOpname::create([
                'code' => StockOpname::nextCode(),
                'date' => now()->toDateString(),
                'scope' => StockOpname::SCOPE_SELECTION,
                'scope_value' => $products->count().' SKU dari Barang Sering Selisih',
                'note' => 'Hitung ulang barang yang sering selisih.',
                'status' => StockOpname::STATUS_DRAFT,
                'user_id' => auth()->id(),
            ]);

            $opname->items()->createMany($products->map(fn (Product $product) => [
                'product_id' => $product->id,
                'system_quantity' => $product->stock,
            ])->all());

            return $opname;
        });

        return redirect()
            ->route($request->user()->can('opnames.update') ? 'admin.opnames.station' : 'admin.opnames.show', $opname)
            ->with('success', "Sesi {$opname->code} dibuka dengan {$products->count()} barang yang sering selisih.");
    }

    /**
     * Tab "Kurang dari Pihak Luar": kartu per sumber, lalu daftar bagian yang dipilih.
     *
     * @return array<string, mixed>
     */
    protected function externalData(Request $request, StockVarianceFilters $filters): array
    {
        $report = $this->external->report($filters->range(), $filters->search);
        $section = StockVarianceFilters::externalSection($filters->source)
            ?? (array_key_exists($request->string('bagian')->value(), ExternalShortageService::SECTIONS)
                ? $request->string('bagian')->value()
                : 'pemasok');

        $list = match ($section) {
            'penjahit' => $report['batches'],
            'retur' => $report['returnLines'],
            'pengganti' => $report['replacements'],
            'kain' => $report['fabric'],
            default => $report['supplierLines'],
        };

        return [
            'external' => $report,
            'section' => $section,
            'sectionRows' => Listing::collection($list, $request, []),
        ];
    }

    /**
     * Sheet "Kurang dari Pihak Luar", satu per sumber. Semua dalam unit.
     *
     * @param  array<string, mixed>  $report
     */
    protected function externalSheets(TableExport $export, array $report): void
    {
        $export->sheet('Kurang Pemasok', [
            ['Tanggal', 'date'], ['Penerimaan', 'text'], ['No. Surat Jalan', 'text'], ['Pemasok', 'text'], ['SKU', 'text'], ['Nama Barang', 'text'],
            ['Qty Surat Jalan', 'sum'], ['Qty Diterima', 'sum'], ['Kurang', 'sum'],
        ], $report['supplierLines']->map(fn ($line) => [
            $line->inbound->date->toDateTime(), $line->inbound->code, $line->inbound->reference, $line->supplier,
            $line->product?->sku, $line->product?->name, $line->expected, $line->received, $line->short,
        ]));

        $export->sheet('Kurang Penjahit', [
            ['Tanggal', 'date'], ['Batch', 'text'], ['Penjahit', 'text'], ['Status', 'text'], ['SKU', 'text'], ['Nama Barang', 'text'],
            ['Dikirim', 'sum'], ['Diterima', 'sum'], ['Kurang (ditutup)', 'sum'], ['Masih Ditunggu', 'sum'],
        ], $report['batches']->flatMap(fn (array $row) => $row['lines']
            ->filter(fn (array $line) => $line['closed_short'] + $line['tailor'] > 0)
            ->map(fn (array $line) => [
                $row['batch']->date?->toDateTime(), $row['batch']->code, $row['batch']->supplier?->name, $row['status'],
                $line['product']?->sku, $line['product']?->name, $line['cut'], $line['received'], $line['closed_short'], $line['tailor'],
            ]))->values());

        $export->sheet('Retur Tidak Lengkap', [
            ['Tanggal', 'date'], ['Retur', 'text'], ['Marketplace / Pengirim', 'text'], ['No. Resi', 'text'], ['SKU', 'text'], ['Nama Barang', 'text'],
            ['Qty di Resi', 'sum'], ['Ada di Paket', 'sum'], ['Tidak Ada', 'sum'],
        ], $report['returnLines']->map(fn ($line) => [
            $line->receipt->date->toDateTime(), $line->receipt->code, $line->receipt->marketplace ?: $line->receipt->sender, $line->receipt->tracking_number,
            $line->product?->sku, $line->product?->name, $line->expected, $line->received, $line->missing,
        ]));

        $export->sheet('Pengganti Belum Datang', [
            ['Dokumen', 'text'], ['Pemasok', 'text'], ['Status', 'text'], ['SKU', 'text'], ['Nama Barang', 'text'],
            ['Dikembalikan', 'sum'], ['Sudah Diganti', 'sum'], ['Belum Datang', 'sum'], ['Menunggu (hari)', 'number'],
        ], $report['replacements']->map(fn ($line) => [
            $line->disposal->code, $line->supplier, $line->disposal->returnStatusLabel(), $line->product?->sku, $line->product?->name,
            $line->quantity, $line->replaced, $line->outstanding, $line->days,
        ]));

        $export->sheet('Kain Reject & Hilang', [
            ['Tanggal', 'date'], ['Catatan', 'text'], ['Kain', 'text'], ['Roll', 'text'], ['Jenis', 'text'], ['Alasan', 'text'], ['Tahap', 'text'],
            ['Pemasok', 'text'], ['Jumlah', 'number'], ['Satuan', 'text'], ['Klaim', 'text'],
        ], $report['fabric']->map(fn ($loss) => [
            $loss->date->toDateTime(), $loss->code, $loss->fabric?->displayName(), $loss->roll?->code, $loss->typeLabel(), $loss->reasonLabel(), $loss->stageLabel(),
            $loss->supplier?->name, (float) $loss->quantity, $loss->fabric?->unitShort(), $loss->claimLabel(),
        ]));
    }

    /** @param  array<string, int>  $sources */
    public function sourceText(array $sources): string
    {
        return collect($sources)
            ->map(fn ($count, $source) => (StockVarianceService::SOURCES[$source] ?? $source).' '.$count.'×')
            ->implode(', ');
    }

    /** @return array<int, string> */
    protected function locations(): array
    {
        return Product::query()
            ->whereNotNull('location')
            ->where('location', '!=', '')
            ->distinct()
            ->orderBy('location')
            ->pluck('location')
            ->all();
    }
}
