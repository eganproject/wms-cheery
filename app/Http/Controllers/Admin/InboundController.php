<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Support\DateRange;
use App\Http\Requests\Admin\StoreInboundRequest;
use App\Http\Requests\Admin\UpdateInboundRequest;
use App\Models\Inbound;
use App\Models\Product;
use App\Models\Supplier;
use App\Services\ApprovalService;
use App\Services\InboundExportService;
use App\Support\Listing;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class InboundController extends Controller implements HasMiddleware
{
    public function __construct(protected ApprovalService $approvals)
    {
    }

    public static function middleware(): array
    {
        return [
            new Middleware('can:inbounds.view', only: ['index', 'show']),
            new Middleware('can:inbounds.export', only: ['export']),
            new Middleware('can:inbounds.create', only: ['create', 'store']),
            new Middleware('can:inbounds.update', only: ['edit', 'update']),
            new Middleware('can:inbounds.delete', only: ['destroy']),
            new Middleware('can:inbounds.post', only: ['submit', 'withdraw']),
            new Middleware('can:inbounds.approve', only: ['approve']),
        ];
    }

    public function index(Request $request): View
    {
        $inbounds = $this->filtered($request)
            // Nama pemasok tampil di setiap baris tabel.
            ->with([
                'user', 'supplier', 'sewingBatch:id,code,fabric_cutting_id,supplier_id',
                // Ringkasan "SKU (qty)" di kolom Barang.
                'items' => fn ($query) => $query->select('id', 'inbound_id', 'product_id', 'supplier_id', 'sewing_batch_id', 'quantity')->orderBy('id'),
                'items.product:id,sku',
                // Dokumen campuran: pemasok dan batch dibaca per baris.
                'items.supplier:id,name',
                'items.sewingBatch:id,code,fabric_cutting_id,supplier_id',
            ])
            ->withCount('items')
            ->withSum('items', 'quantity')
            ->latest('date')
            ->latest('id')
            ->tap(fn ($query) => Listing::sort($query, $request, [
                'code' => 'code',
                'date' => fn ($query, $dir) => $query->orderBy('date', $dir)->orderBy('id', $dir),
                'supplier' => fn ($query, $dir) => $query->orderBy(
                    Supplier::select('name')->whereColumn('suppliers.id', 'inbounds.supplier_id'), $dir
                )->orderBy('supplier', $dir),
                'items' => 'items_count',
                'quantity' => 'items_sum_quantity',
                'status' => 'status',
            ], ['date', 'desc']))
            ->paginate(Listing::perPage($request))
            ->withQueryString();

        return view('admin.inbounds.index', compact('inbounds'));
    }

    /**
     * Unduh daftar penerimaan barang beserta ringkasannya sebagai Excel.
     */
    public function export(Request $request, InboundExportService $exporter): StreamedResponse
    {
        return $exporter->download(
            $this->filtered($request),
            [
                'search' => $request->string('search')->trim()->value() ?: null,
                'status' => $request->string('status')->value() ?: null,
                'range' => DateRange::fromRequest($request),
            ],
            'penerimaan-barang-'.now()->format('Y-m-d-Hi').'.xlsx',
        );
    }

    /**
     * Filter yang sama dipakai tabel di layar maupun berkas export, supaya
     * keduanya tidak pernah bercerita beda.
     */
    protected function filtered(Request $request): Builder
    {
        return Inbound::query()
            ->search($request->string('search')->trim()->value())
            ->when($request->filled('status'), fn ($query) => $query->where('status', $request->string('status')))
            ->dateBetween(DateRange::fromRequest($request));
    }

    public function create(): View
    {
        return view('admin.inbounds.create', [
            'inbound' => null,
            'code' => Inbound::nextCode(),
            'products' => $this->products(),
            'suppliers' => $this->suppliers(),
            'openReturns' => $this->openSupplierReturns(),
            'sewingBatches' => $this->openSewingBatches(),
        ]);
    }

    public function store(StoreInboundRequest $request): RedirectResponse
    {
        $data = $request->validated();

        $inbound = DB::transaction(function () use ($data) {
            $inbound = Inbound::create([
                'code' => Inbound::nextCode(),
                'date' => $data['date'],
                'supplier_id' => $data['supplier_id'] ?? null,
                'sewing_batch_id' => $data['sewing_batch_id'] ?? null,
                'reference' => $data['reference'] ?? null,
                'note' => $data['note'] ?? null,
                'status' => Inbound::STATUS_DRAFT,
                'user_id' => auth()->id(),
            ]);

            $inbound->items()->createMany($this->mergeLines($data['items'] ?? []));

            return $inbound;
        });

        // Tombol "Simpan & Ajukan" langsung memasukkan dokumen ke alur persetujuan.
        if ($request->boolean('submit')) {
            return $this->submit($request, $inbound)
                ->setTargetUrl(route('admin.inbounds.show', $inbound));
        }

        return redirect()
            ->route('admin.inbounds.show', $inbound)
            ->with('success', "Draft {$inbound->code} berhasil disimpan.");
    }

    public function show(Inbound $inbound): View
    {
        $inbound->load(['items.product', 'items.supplier', 'items.sewingBatch.cutting', 'user', 'sewingBatch.cutting']);

        return view('admin.inbounds.show', compact('inbound'));
    }

    public function edit(Inbound $inbound): View|RedirectResponse
    {
        if (! $inbound->isEditable()) {
            return redirect()
                ->route('admin.inbounds.show', $inbound)
                ->with('error', $inbound->isPending()
                    ? 'Dokumen sedang menunggu persetujuan. Tarik kembali pengajuan untuk mengubahnya.'
                    : 'Dokumen yang sudah disetujui bersifat final dan tidak dapat diubah.');
        }

        return view('admin.inbounds.edit', [
            'inbound' => $inbound->load('items.product'),
            'sewingBatches' => $this->openSewingBatches($inbound->items->pluck('sewing_batch_id')->push($inbound->sewing_batch_id)->filter()->unique()->all()),
            'code' => $inbound->code,
            'products' => $this->products(),
            'suppliers' => $this->suppliers(),
            'openReturns' => $this->openSupplierReturns(),
        ]);
    }

    public function update(UpdateInboundRequest $request, Inbound $inbound): RedirectResponse
    {
        if (! $inbound->isEditable()) {
            return back()->with('error', $inbound->isPending()
                    ? 'Dokumen sedang menunggu persetujuan. Tarik kembali pengajuan untuk mengubahnya.'
                    : 'Dokumen yang sudah disetujui bersifat final dan tidak dapat diubah.');
        }

        $data = $request->validated();

        $saved = DB::transaction(function () use ($inbound, $data) {
            if (! $inbound->lockForEditing()) {
                return false;
            }

            $inbound->update([
                'date' => $data['date'],
                'supplier_id' => $data['supplier_id'] ?? null,
                'sewing_batch_id' => $data['sewing_batch_id'] ?? null,
                'reference' => $data['reference'] ?? null,
                'note' => $data['note'] ?? null,
            ]);

            $inbound->items()->delete();
            $inbound->items()->createMany($this->mergeLines($data['items'] ?? []));

            return true;
        });

        if (! $saved) {
            return back()->with('error', $inbound::staleEditMessage());
        }

        if ($request->boolean('submit')) {
            return $this->submit($request, $inbound->refresh())
                ->setTargetUrl(route('admin.inbounds.show', $inbound));
        }

        return redirect()
            ->route('admin.inbounds.show', $inbound)
            ->with('success', "Dokumen {$inbound->code} berhasil diperbarui.");
    }

    /**
     * Ajukan dokumen untuk disetujui. Pengguna yang berwenang menyetujui
     * langsung diproses tanpa perlu antre.
     */
    public function submit(Request $request, Inbound $inbound): RedirectResponse
    {
        $inbound->load('items.product');

        $selfApprove = $request->user()->can('inbounds.approve');

        try {
            $selfApprove
                ? $this->approvals->submitAndApprove($inbound)
                : $this->approvals->submit($inbound);
        } catch (ValidationException $exception) {
            return back()->with('error', collect($exception->errors())->flatten()->implode(' '));
        }

        return back()->with('success', $selfApprove
            ? "Penerimaan barang {$inbound->code} disetujui. Stok telah bertambah."
            : "Penerimaan barang {$inbound->code} diajukan dan menunggu persetujuan.");
    }

    /**
     * Setujui dokumen yang sedang diajukan.
     */
    public function approve(Inbound $inbound): RedirectResponse
    {
        $inbound->load('items.product');

        try {
            $this->approvals->approve($inbound);
        } catch (ValidationException $exception) {
            return back()->with('error', collect($exception->errors())->flatten()->implode(' '));
        }

        return back()->with('success', "Penerimaan barang {$inbound->code} disetujui. Stok telah bertambah.");
    }

    /**
     * Tarik kembali pengajuan menjadi draft.
     */
    public function withdraw(Inbound $inbound): RedirectResponse
    {
        try {
            $this->approvals->withdraw($inbound);
        } catch (ValidationException $exception) {
            return back()->with('error', collect($exception->errors())->flatten()->implode(' '));
        }

        return back()->with('success', "Pengajuan {$inbound->code} ditarik kembali ke draft.");
    }

    public function destroy(Inbound $inbound): RedirectResponse
    {
        if (! $inbound->isEditable()) {
            return back()->with('error', $inbound->isPending()
                ? 'Dokumen sedang menunggu persetujuan dan tidak dapat dihapus.'
                : 'Dokumen yang sudah disetujui bersifat final dan tidak dapat dihapus.');
        }

        $deleted = DB::transaction(fn () => $inbound->lockForEditing() && $inbound->delete());

        if (! $deleted) {
            return back()->with('error', $inbound::staleEditMessage());
        }

        return redirect()
            ->route('admin.inbounds.index')
            ->with('success', 'Dokumen penerimaan barang berhasil dihapus.');
    }

    /**
     * Gabungkan baris dengan barang dan asal (pemasok + batch) yang sama agar
     * tidak dobel. Barang sama dari pemasok/batch berbeda tetap terpisah.
     *
     * @param  array<int, array<string, mixed>>  $lines
     * @return array<int, array<string, mixed>>
     */
    protected function mergeLines(array $lines): array
    {
        return collect($lines)
            ->groupBy(fn ($line) => $line['product_id'].':'.($line['supplier_id'] ?? '-').':'.($line['sewing_batch_id'] ?? '-'))
            ->map(fn ($group) => [
                'product_id' => (int) $group->first()['product_id'],
                'supplier_id' => $group->first()['supplier_id'] ?? null,
                'sewing_batch_id' => $group->first()['sewing_batch_id'] ?? null,
                'quantity' => (int) $group->sum('quantity'),
                'damaged_quantity' => (int) $group->sum('damaged_quantity'),
                // Kosong di semua baris = surat jalan tidak dicatat (bukan nol).
                'expected_quantity' => $group->pluck('expected_quantity')->filter(fn ($value) => $value !== null && $value !== '')->isEmpty()
                    ? null
                    : (int) $group->sum(fn ($line) => (int) ($line['expected_quantity'] ?? 0)),
                'note' => $group->pluck('note')->filter()->implode(', ') ?: null,
            ])
            ->values()
            ->all();
    }

    /**
     * Katalog barang untuk editor baris.
     *
     * Paket bundling tidak ikut: tidak ada wujudnya yang bisa diterima dari
     * pemasok. Disaring di sini, bukan hanya ditolak validasi, supaya pilihan
     * yang mustahil tidak pernah muncul di layar.
     */
    protected function products()
    {
        return Product::singles()->where('is_active', true)->orderBy('name')->get();
    }

    /**
     * Retur ke pemasok yang masih ditunggu, dikelompokkan per pemasok.
     * Ditampilkan di form saat pemasoknya dipilih, supaya barang pengganti
     * dicatat di dokumen returnya, bukan sebagai barang masuk biasa.
     *
     * @return array<int, array<int, array<string, mixed>>>
     */
    protected function openSupplierReturns(): array
    {
        return \App\Models\DamagedDisposal::openSupplierReturns()
            ->whereNotNull('supplier_id')
            ->with('items')
            ->oldest('date')
            ->get()
            ->groupBy('supplier_id')
            ->map(fn ($returns) => $returns->map(fn ($return) => [
                'code' => $return->code,
                'url' => route('admin.disposals.show', $return),
                'status' => $return->returnStatusLabel(),
                'units' => $return->outstandingQuantity(),
            ])->values()->all())
            ->all();
    }

    /**
     * Batch WIP Jahit yang masih ditunggu, per penjahit (pemasok). Dipilih di
     * form supaya penerimaan barang jadi mengurangi batchnya.
     *
     * @return array<int, array<int, array<string, mixed>>>
     */
    protected function openSewingBatches(array $include = []): array
    {
        $batches = \App\Models\SewingBatch::query()
            ->where(fn ($query) => $query->where(fn ($query) => $query->notClosed()->atTailor())->when($include, fn ($query) => $query->orWhereIn('id', $include)))
            ->with(['items.product.group', 'cutting.group', 'cutting.product'])
            ->oldest('date')
            ->oldest('id')
            ->get();

        $received = \App\Models\SewingBatch::receivedFor($batches->pluck('id'));

        return $batches
            ->map(function ($batch) use ($received, $include) {
                $left = $batch->outstanding($received->get($batch->id, collect()));
                if ($left->isEmpty() && ! in_array($batch->id, $include)) {
                    return null;
                }

                // Label tanpa kode batch: tanggal ke penjahit · sisa pcs · SKU · nama barang.
                $products = $batch->items->pluck('product', 'product_id');
                $skus = $left->keys()->map(fn ($productId) => $products[$productId]?->sku)->filter()->values();
                $skuText = $skus->take(3)->implode(', ').($skus->count() > 3 ? ' +'.($skus->count() - 3).' SKU' : '');
                $sentAt = ($batch->sent_at ?? $batch->date)?->translatedFormat('d M Y');

                return [
                    'id' => $batch->id,
                    'code' => $batch->code,
                    'supplier_id' => $batch->supplier_id,
                    'label' => collect([$sentAt, "{$left->sum()} pcs", $skuText, $batch->productName()])->filter()->implode(' · '),
                    'sent_at' => $sentAt,
                    'skus' => $left->map(fn ($quantity, $productId) => ['sku' => $products[$productId]?->sku, 'name' => $products[$productId]?->name, 'quantity' => $quantity])->values()->all(),
                    'items' => $left->map(fn ($quantity, $productId) => ['product_id' => $productId, 'quantity' => $quantity])->values()->all(),
                    'product_ids' => $batch->items->pluck('product_id')->values()->all(),
                ];
            })
            ->filter()
            ->groupBy('supplier_id')
            ->map(fn ($rows) => $rows->values()->all())
            ->all();
    }

    protected function suppliers()
    {
        return Supplier::where('is_active', true)->orderBy('name')->get();
    }
}
