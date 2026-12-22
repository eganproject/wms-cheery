<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Fabric;
use App\Models\FabricCutting;
use App\Models\FabricLoss;
use App\Models\FabricRoll;
use App\Models\Supplier;
use App\Services\FabricStockService;
use App\Services\TableExport;
use App\Support\DateRange;
use App\Support\Listing;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Kain Reject & Hilang: kain cacat atau hilang dicatat terpisah dari
 * pemakaian normal (kain keluar) dan dari koreksi ukur ulang.
 */
class FabricLossController extends Controller implements HasMiddleware
{
    public static function middleware(): array
    {
        return [
            new Middleware('can:fabrics.view', only: ['index', 'show', 'export']),
            new Middleware('can:fabrics.loss', only: ['create', 'store', 'claim']),
            new Middleware('can:fabrics.adjust', only: ['cancel']),
        ];
    }

    public function index(Request $request): View
    {
        $base = $this->filtered($request);

        $losses = (clone $base)
            ->with(['roll:id,code', 'fabric:id,sku,name,color,unit,image_path', 'supplier:id,name', 'cutting:id,code', 'user:id,name'])
            ->tap(fn ($query) => Listing::sort($query, $request, [
                'date' => fn ($query, $dir) => $query->orderBy('date', $dir)->orderBy('id', $dir),
                'quantity' => 'quantity',
            ], ['date', 'desc']))
            ->paginate(Listing::perPage($request))
            ->withQueryString();

        // Satuan kain berbeda-beda, jadi total dijumlahkan per jenis kain.
        $perFabric = (clone $base)
            ->whereNull('cancelled_at')
            ->selectRaw('fabric_id, type, SUM(quantity) AS total, COUNT(*) AS entries')
            ->groupBy('fabric_id', 'type')
            ->get()
            ->groupBy('fabric_id')
            ->map(fn ($rows, $fabricId) => [
                'fabric' => Fabric::find($fabricId),
                'reject' => (float) $rows->firstWhere('type', FabricLoss::TYPE_REJECT)?->total,
                'lost' => (float) $rows->firstWhere('type', FabricLoss::TYPE_LOST)?->total,
                'entries' => (int) $rows->sum('entries'),
            ])
            ->filter(fn ($row) => $row['fabric'])
            ->sortByDesc(fn ($row) => $row['reject'] + $row['lost'])
            ->values();

        return view('admin.fabric-losses.index', [
            'losses' => $losses,
            'perFabric' => $perFabric,
            'pendingClaims' => FabricLoss::query()->active()->where('claim_status', FabricLoss::CLAIM_SUBMITTED)->count(),
            'fabrics' => Fabric::query()->orderBy('sku')->get(['id', 'sku', 'name', 'color']),
            'suppliers' => Supplier::query()->whereIn('id', FabricLoss::query()->whereNotNull('supplier_id')->select('supplier_id'))->orderBy('name')->get(['id', 'name']),
        ]);
    }

    /** Scan / ketik kode roll, lalu isi jenis, alasan, dan jumlahnya. */
    public function create(Request $request): View
    {
        $code = trim((string) $request->query('roll', ''));
        $roll = $code !== '' ? FabricRoll::query()->with(['fabric', 'receipt.supplier'])->where('code', $code)->first() : null;

        return view('admin.fabric-losses.create', [
            'code' => $code,
            'roll' => $roll,
            'recent' => $roll ? FabricLoss::query()->where('fabric_roll_id', $roll->id)->latest('id')->limit(5)->get() : collect(),
        ]);
    }

    public function store(Request $request, FabricStockService $stock): RedirectResponse
    {
        $type = $request->input('type');

        $data = $request->validate([
            'fabric_roll_id' => ['required', 'integer', 'exists:fabric_rolls,id'],
            'type' => ['required', Rule::in(array_keys(FabricLoss::TYPES))],
            'reason' => ['required', Rule::in(array_keys(FabricLoss::REASONS[$type] ?? []))],
            'stage' => ['required', Rule::in([FabricLoss::STAGE_WAREHOUSE, FabricLoss::STAGE_CUTTING])],
            'fabric_cutting_id' => ['nullable', 'required_if:stage,cutting', 'integer', 'exists:fabric_cuttings,id'],
            'all' => ['nullable', 'boolean'],
            'quantity' => ['nullable', 'required_unless:all,1', 'numeric', 'gt:0', 'max:999999'],
            'date' => ['required', 'date', 'before_or_equal:today'],
            'note' => ['nullable', 'string', 'max:255'],
            'image' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:4096'],
            'claim' => ['nullable', 'boolean'],
        ], [
            'reason.required' => 'Pilih alasan.',
            'reason.in' => 'Pilih alasan yang sesuai dengan jenisnya.',
            'quantity.required_unless' => 'Isi jumlah kain, atau centang semua sisa.',
            'quantity.gt' => 'Jumlah kain harus lebih dari 0.',
            'date.before_or_equal' => 'Tanggal tidak boleh di masa depan.',
        ], ['quantity' => 'jumlah kain', 'image' => 'foto', 'type' => 'jenis', 'fabric_cutting_id' => 'cutting']);

        $roll = FabricRoll::query()->findOrFail($data['fabric_roll_id']);
        $path = $request->hasFile('image') ? $request->file('image')->store(FabricLoss::IMAGE_DIR, FabricLoss::IMAGE_DISK) : null;

        try {
            $loss = $stock->recordLoss($roll, [
                'type' => $data['type'],
                'stage' => $data['stage'],
                'reason' => $data['reason'],
                'fabric_cutting_id' => $data['stage'] === FabricLoss::STAGE_CUTTING ? (int) $data['fabric_cutting_id'] : null,
                'quantity' => $data['quantity'] ?? null,
                'all' => (bool) ($data['all'] ?? false),
                'date' => $data['date'],
                'note' => $data['note'] ?? null,
                'image_path' => $path,
                'claim' => (bool) ($data['claim'] ?? false),
            ], $request->user());
        } catch (\Throwable $e) {
            if ($path) {
                Storage::disk(FabricLoss::IMAGE_DISK)->delete($path);
            }
            throw $e;
        }

        $loss->load(['roll', 'fabric']);
        $message = "{$loss->code}: {$loss->typeLabel()} {$loss->fabric->format($loss->quantity)} dari roll {$loss->roll->code} dicatat"
            .($loss->reducesRoll() ? '; sisa roll sekarang '.$loss->fabric->format($loss->roll->quantity).'.' : '.');

        if ($loss->stage === FabricLoss::STAGE_CUTTING) {
            return redirect()->route('admin.fabric-cuttings.show', $loss->fabric_cutting_id)->with('success', $message);
        }

        return redirect()->route('admin.fabric-losses.show', $loss)->with('success', $message);
    }

    public function show(FabricLoss $fabricLoss): View
    {
        return view('admin.fabric-losses.show', [
            'loss' => $fabricLoss->load(['roll.receipt', 'fabric', 'supplier', 'cutting.employee', 'movement', 'user:id,name', 'canceller:id,name']),
        ]);
    }

    /** Status klaim kain reject ke pemasok. */
    public function claim(Request $request, FabricLoss $fabricLoss): RedirectResponse
    {
        if (! $fabricLoss->isReject() || $fabricLoss->isCancelled()) {
            return back()->with('error', 'Klaim hanya untuk kain reject yang belum dibatalkan.');
        }

        $data = $request->validate([
            'claim_status' => ['nullable', Rule::in(array_keys(FabricLoss::CLAIMS))],
            'claim_note' => ['nullable', 'string', 'max:255'],
        ]);

        $fabricLoss->forceFill([
            'claim_status' => $data['claim_status'] ?? null,
            'claim_note' => $data['claim_note'] ?? null,
            'claim_updated_at' => now(),
        ])->save();

        return back()->with('success', "Status klaim {$fabricLoss->code}: {$fabricLoss->claimLabel()}.");
    }

    public function cancel(Request $request, FabricLoss $fabricLoss, FabricStockService $stock): RedirectResponse
    {
        $stock->cancelLoss($fabricLoss, $request->user());
        $fabricLoss->load('roll');

        return back()->with('success', "Catatan {$fabricLoss->code} dibatalkan".($fabricLoss->reducesRoll() ? "; jumlahnya kembali ke roll {$fabricLoss->roll->code}." : '.'));
    }

    public function export(Request $request): StreamedResponse
    {
        $range = DateRange::fromRequest($request);
        $rows = $this->filtered($request)
            ->with(['roll:id,code', 'fabric', 'supplier:id,name', 'cutting:id,code', 'user:id,name'])
            ->orderBy('date')->orderBy('id')
            ->get();

        return TableExport::make('Kain Reject & Hilang')
            ->note('Tanggal: '.$range->label())
            ->sheet('Reject & Hilang', [
                ['Tanggal', 'date'], ['Kode', 'text'], ['Jenis', 'text'], ['Alasan', 'text'], ['Ditemukan', 'text'], ['Cutting', 'text'],
                ['Kode Roll', 'text'], ['SKU Kain', 'text'], ['Nama Kain', 'text'], ['Satuan', 'text'], ['Jumlah', 'sum'],
                ['Pemasok Kain', 'text'], ['Klaim', 'text'], ['Catatan Klaim', 'text'], ['Catatan', 'text'], ['Dicatat oleh', 'text'], ['Status', 'text'],
            ], $rows->map(fn (FabricLoss $loss) => [
                $loss->date, $loss->code, $loss->typeLabel(), $loss->reasonLabel(), $loss->stageLabel(), $loss->cutting?->code,
                $loss->roll->code, $loss->fabric->sku, $loss->fabric->displayName(), $loss->fabric->unit, $loss->isCancelled() ? 0 : $loss->quantity,
                $loss->supplier?->name, $loss->isReject() ? $loss->claimLabel() : '—', $loss->claim_note, $loss->note, $loss->user?->name,
                $loss->isCancelled() ? 'Dibatalkan' : 'Aktif',
            ]))
            ->download('kain-reject-hilang-'.now()->format('Y-m-d').'.xlsx');
    }

    protected function filtered(Request $request): Builder
    {
        $range = DateRange::fromRequest($request);
        $term = $request->string('search')->trim()->value();
        $claim = $request->input('claim');

        return FabricLoss::query()
            ->when($term, fn (Builder $query) => $query->where(fn (Builder $query) => $query
                ->where('code', 'like', "%{$term}%")
                ->orWhere('note', 'like', "%{$term}%")
                ->orWhereHas('roll', fn (Builder $query) => $query->where('code', 'like', "%{$term}%"))
                ->orWhereHas('cutting', fn (Builder $query) => $query->where('code', 'like', "%{$term}%"))))
            ->when(array_key_exists((string) $request->input('type'), FabricLoss::TYPES), fn (Builder $query) => $query->where('type', $request->input('type')))
            ->when(array_key_exists((string) $request->input('stage'), FabricLoss::STAGES), fn (Builder $query) => $query->where('stage', $request->input('stage')))
            ->when($request->filled('reason'), fn (Builder $query) => $query->where('reason', $request->input('reason')))
            ->when($request->filled('fabric_id'), fn (Builder $query) => $query->where('fabric_id', $request->integer('fabric_id')))
            ->when($request->filled('supplier_id'), fn (Builder $query) => $query->where('supplier_id', $request->integer('supplier_id')))
            ->when($claim === 'none', fn (Builder $query) => $query->where('type', FabricLoss::TYPE_REJECT)->whereNull('claim_status'))
            ->when(array_key_exists((string) $claim, FabricLoss::CLAIMS), fn (Builder $query) => $query->where('claim_status', $claim))
            ->when($request->input('status') === 'batal', fn (Builder $query) => $query->whereNotNull('cancelled_at'))
            ->when($request->input('status') === 'aktif', fn (Builder $query) => $query->whereNull('cancelled_at'))
            // Klaim menunggu dipantau tanpa batas tanggal.
            ->when($claim !== FabricLoss::CLAIM_SUBMITTED, fn ($query) => DateRange::constrain($query, 'date', $range->from, $range->to));
    }
}
