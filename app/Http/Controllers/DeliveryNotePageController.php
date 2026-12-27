<?php

namespace App\Http\Controllers;

use App\Models\FabricCutting;
use App\Models\FabricMovement;
use App\Models\SewingBatch;
use App\Support\DeliveryTimeline;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Halaman tujuan QR di surat jalan kain (ke Cutting) dan surat jalan ke
 * penjahit. Tanpa login supaya pemotong/penjahit bisa membukanya dari HP;
 * aman karena tautannya bertanda tangan (tidak bisa ditebak atau diubah)
 * dan hanya menampilkan isi surat jalan beserta statusnya, tanpa harga.
 */
class DeliveryNotePageController extends Controller
{
    protected const MOVEMENT_RELATIONS = ['roll:id,code,fabric_receipt_id', 'roll.receipt:id,code,date,supplier_id', 'roll.receipt.supplier:id,name', 'fabric', 'user:id,name'];

    public function cutting(FabricCutting $fabricCutting): View
    {
        $fabricCutting->load([
            'employee:id,name,position', 'product:id,sku,name', 'group:id,name',
            'movements' => fn ($query) => $query
                ->whereIn('type', [FabricMovement::TYPE_OUT, FabricMovement::TYPE_CANCEL, FabricMovement::TYPE_RETURN])
                ->with(self::MOVEMENT_RELATIONS)
                ->orderBy('moved_at')
                ->orderBy('id'),
            'batches' => fn ($query) => $query->with([
                'supplier:id,name', 'items:id,sewing_batch_id,product_id,quantity',
                'inbounds' => fn ($query) => $query->orderBy('inbounds.id'),
            ])->orderBy('id'),
        ]);

        // Pcs per penerimaan dihitung dari baris milik batch itu saja.
        SewingBatch::fillReceiptQuantities($fabricCutting->batches);

        $rolls = $fabricCutting->deliveryRolls();

        return view('delivery-notes.cutting', [
            'cutting' => $fabricCutting,
            'rolls' => $rolls,
            'totals' => FabricCutting::deliveryTotals($rolls),
            'received' => SewingBatch::receivedFor($fabricCutting->batches->pluck('id')),
            'timeline' => DeliveryTimeline::forCutting($fabricCutting),
        ]);
    }

    public function batch(SewingBatch $sewingBatch): View
    {
        $sewingBatch->load([
            'supplier:id,name', 'items.product:id,sku,name,unit',
            'cutting.employee:id,name', 'cutting.product:id,sku,name', 'cutting.group:id,name',
            'cutting.movements' => fn ($query) => $query
                ->whereIn('type', [FabricMovement::TYPE_OUT, FabricMovement::TYPE_CANCEL, FabricMovement::TYPE_RETURN])
                ->with(self::MOVEMENT_RELATIONS)
                ->orderBy('moved_at')
                ->orderBy('id'),
            'inbounds' => fn ($query) => $query->orderBy('inbounds.id'),
        ]);

        SewingBatch::fillReceiptQuantities([$sewingBatch]);

        $received = $sewingBatch->receivedByProduct();

        return view('delivery-notes.batch', [
            'batch' => $sewingBatch,
            'received' => $received,
            'outstanding' => $sewingBatch->outstanding($received),
            'timeline' => DeliveryTimeline::forBatch($sewingBatch),
        ]);
    }

    /** Tujuan QR surat jalan gabungan: ringkasan semua batch di surat jalan itu. */
    public function batches(Request $request): View
    {
        $ids = collect(explode(',', (string) $request->query('ids')))
            ->filter(fn ($value) => ctype_digit(trim($value)))
            ->map(fn ($value) => (int) $value)
            ->unique()
            ->take(100);

        $batches = SewingBatch::query()
            ->whereKey($ids)
            ->with(['supplier:id,name', 'items.product:id,sku,name,product_group_id', 'items.product.group:id,name', 'cutting.employee:id,name', 'cutting.product:id,sku,name', 'cutting.group:id,name'])
            ->orderBy('sent_at')
            ->orderBy('id')
            ->get();

        abort_if($batches->isEmpty(), 404);

        $received = SewingBatch::receivedFor($batches->pluck('id'));

        return view('delivery-notes.batches', [
            'batches' => $batches->map(function (SewingBatch $batch) use ($received) {
                $map = $received->get($batch->id, collect());
                $batch->setAttribute('handed_total', (int) $batch->items->sum('quantity'));
                $batch->setAttribute('received_total', (int) $batch->items->sum(fn ($item) => min($item->quantity, (int) ($map[$item->product_id] ?? 0))));
                $batch->setAttribute('outstanding_total', (int) $batch->outstanding($map)->sum());

                return $batch;
            }),
        ]);
    }
}
