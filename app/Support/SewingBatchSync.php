<?php

namespace App\Support;

use App\Models\ActivityLog;
use App\Models\Inbound;
use App\Models\InboundItem;
use App\Models\SewingBatch;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Sinkronkan status WIP Jahit dengan penerimaan barang yang sudah disetujui.
 *
 * Status batch dihitung dari baris penerimaan (posted) yang menunjuk batch
 * itu, per varian. Batch bisa tampak "belum selesai" padahal barangnya sudah
 * diterima bila baris penerimaannya:
 *
 *  1. tidak menunjuk batch mana pun (pemasok penjahit dipilih, batch tidak);
 *  2. menunjuk batch yang tidak punya varian itu (salah pilih batch);
 *  3. menunjuk batch yang variannya sudah lengkap, sehingga kelebihannya
 *     seharusnya milik batch lain dari penjahit yang sama.
 *
 * plan() hanya membaca dan menyusun usulan. apply() menautkan ulang baris
 * penerimaan ke batch yang masih menunggu varian itu (dari penjahit yang
 * sama, batch terlama dulu). Jumlah barang dan stok tidak berubah: baris
 * yang hanya sebagian dipindah dipecah dua dengan total yang sama.
 *
 * Sisa yang tidak bisa dijelaskan oleh baris mana pun dilaporkan saja;
 * batch yang jumlah diterimanya sudah cukup tetapi variannya berbeda bisa
 * ditutup dengan alasan bila dipilih.
 */
class SewingBatchSync
{
    /**
     * @return array{
     *     moves: list<array<string, mixed>>,
     *     mismatched: list<array<string, mixed>>,
     *     pending: list<array<string, mixed>>,
     *     unexplained: list<array<string, mixed>>,
     *     open_batches: int,
     * }
     */
    public function plan(): array
    {
        $batches = SewingBatch::query()
            ->notClosed()
            ->atTailor()
            ->with(['items.product:id,sku,name', 'supplier:id,name'])
            ->orderByRaw('COALESCE(sent_at, date)')
            ->orderBy('id')
            ->get();

        $received = SewingBatch::receivedFor($batches->pluck('id'));

        // Kebutuhan per batch per varian (sisa > 0).
        $needs = [];
        foreach ($batches as $batch) {
            foreach ($batch->outstanding($received->get($batch->id, collect())) as $productId => $left) {
                $needs[$batch->id][$productId] = $left;
            }
        }

        $open = $batches->filter(fn (SewingBatch $batch) => isset($needs[$batch->id]));
        $moves = [];

        foreach ($open->groupBy('supplier_id') as $supplierId => $supplierBatches) {
            $productIds = $supplierBatches->flatMap(fn (SewingBatch $batch) => array_keys($needs[$batch->id]))->unique()->values();
            $free = $this->freeLines((int) $supplierId, $productIds)->all();

            foreach ($supplierBatches as $batch) {
                $since = ($batch->sent_at ?? $batch->date)?->toDateString();

                foreach ($needs[$batch->id] as $productId => $left) {
                    foreach ($free[$productId] ?? [] as $key => $line) {
                        if ($left <= 0) {
                            break;
                        }
                        if ($line['available'] <= 0 || ($since && $line['date'] < $since) || $line['batch_id'] === $batch->id) {
                            continue;
                        }

                        $take = min($left, $line['available']);
                        $left -= $take;
                        $line['available'] -= $take;
                        $free[$productId][$key] = $line;
                        $needs[$batch->id][$productId] -= $take;

                        $moves[] = [
                            'item_id' => $line['item_id'],
                            'inbound_id' => $line['inbound_id'],
                            'inbound_code' => $line['inbound_code'],
                            'inbound_date' => $line['date'],
                            'product_id' => $productId,
                            'sku' => $batch->items->firstWhere('product_id', $productId)?->product?->sku,
                            'quantity' => $take,
                            'line_quantity' => $line['quantity'],
                            'from_batch_id' => $line['batch_id'],
                            'from_batch_code' => $line['batch_code'],
                            'reason' => $line['reason'],
                            'to_batch_id' => $batch->id,
                            'to_batch_code' => $batch->code,
                            'supplier' => $batch->supplier?->name,
                        ];
                    }
                }
            }
        }

        // Setelah tautan diperbaiki: apa yang masih tersisa?
        $incoming = collect($moves)->groupBy('to_batch_id');
        $outgoing = collect($moves)->filter(fn ($move) => $move['from_batch_id'])->groupBy('from_batch_id');
        $mismatched = [];
        $unexplained = [];

        foreach ($open as $batch) {
            $left = collect($needs[$batch->id])->filter(fn ($qty) => $qty > 0);
            if ($left->isEmpty()) {
                continue;
            }

            $sent = (int) $batch->items->sum('quantity');
            $got = (int) $received->get($batch->id, collect())->sum()
                + (int) ($incoming->get($batch->id)?->sum('quantity') ?? 0)
                - (int) ($outgoing->get($batch->id)?->sum('quantity') ?? 0);

            $row = [
                'batch_id' => $batch->id,
                'batch_code' => $batch->code,
                'supplier' => $batch->supplier?->name,
                'url' => $batch->url(),
                'sent' => $sent,
                'received' => $got,
                'left' => $left->map(fn ($qty, $productId) => [
                    'sku' => $batch->items->firstWhere('product_id', $productId)?->product?->sku,
                    'quantity' => $qty,
                ])->values()->all(),
                'left_total' => (int) $left->sum(),
            ];

            // Varian yang diterima untuk batch ini. "Samakan varian" hanya
            // ditawarkan bila totalnya pas dan batch tidak ikut dipindah.
            $map = $received->get($batch->id, collect());
            $row['received_lines'] = $map->map(fn ($qty, $productId) => [
                'product_id' => $productId,
                'sku' => $this->skuOf($productId),
                'quantity' => $qty,
            ])->values()->all();
            $row['can_match'] = $got === $sent && ! $incoming->has($batch->id) && ! $outgoing->has($batch->id);

            // Jumlah diterima sudah cukup, hanya variannya berbeda.
            if ($got >= $sent) {
                $mismatched[] = $row;
            } else {
                $unexplained[] = $row;
            }
        }

        // Penerimaan yang menunjuk batch terbuka tetapi belum disetujui.
        $pending = Inbound::query()
            ->where('status', '!=', Inbound::STATUS_POSTED)
            ->whereHas('items', fn ($query) => $query->whereIn('sewing_batch_id', $open->pluck('id')))
            ->with(['items' => fn ($query) => $query->whereIn('sewing_batch_id', $open->pluck('id'))->with('sewingBatch:id,code')])
            ->get()
            ->map(fn (Inbound $inbound) => [
                'inbound_id' => $inbound->id,
                'inbound_code' => $inbound->code,
                'status' => $inbound->status,
                'batches' => $inbound->items->pluck('sewingBatch.code')->filter()->unique()->values()->all(),
                'quantity' => (int) $inbound->items->sum('quantity'),
            ])
            ->values()
            ->all();

        return [
            'moves' => $moves,
            'mismatched' => $mismatched,
            'pending' => $pending,
            'unexplained' => $unexplained,
            'open_batches' => $open->count(),
        ];
    }

    protected function skuOf(int $productId): ?string
    {
        static $cache = [];

        return $cache[$productId] ??= \App\Models\Product::query()->whereKey($productId)->value('sku');
    }

    /**
     * Baris penerimaan (posted) dari penjahit ini yang boleh ditautkan ke
     * batch lain, per barang, urut tanggal penerimaan.
     *
     * @param  Collection<int, int>  $productIds
     * @return Collection<int, array<int, array<string, mixed>>>
     */
    protected function freeLines(int $supplierId, Collection $productIds): Collection
    {
        if ($productIds->isEmpty()) {
            return collect();
        }

        $lines = InboundItem::query()
            ->join('inbounds', 'inbounds.id', '=', 'inbound_items.inbound_id')
            ->where('inbounds.status', Inbound::STATUS_POSTED)
            ->whereRaw('COALESCE(inbound_items.supplier_id, inbounds.supplier_id) = ?', [$supplierId])
            ->whereIn('inbound_items.product_id', $productIds->all())
            ->orderBy('inbounds.date')
            ->orderBy('inbound_items.id')
            ->get([
                'inbound_items.id', 'inbound_items.inbound_id', 'inbound_items.product_id',
                'inbound_items.sewing_batch_id', 'inbound_items.quantity', 'inbounds.code AS inbound_code', 'inbounds.date AS inbound_date',
            ]);

        $linkedBatchIds = $lines->pluck('sewing_batch_id')->filter()->unique();
        $linked = SewingBatch::query()->whereIn('id', $linkedBatchIds)->with('items')->get()->keyBy('id');

        // Sisa kuota per batch-varian: penerimaan pertama mengisi kuota dulu,
        // yang datang belakangan dianggap kelebihan.
        $quota = [];
        foreach ($linked as $batch) {
            foreach ($batch->items as $item) {
                $quota[$batch->id][$item->product_id] = (int) $item->quantity;
            }
        }

        return $lines
            ->map(function ($line) use ($linked, &$quota) {
                $batchId = $line->sewing_batch_id;
                $quantity = (int) $line->quantity;
                $available = 0;
                $reason = null;

                if (! $batchId) {
                    $available = $quantity;
                    $reason = 'tanpa batch';
                } elseif (! isset($quota[$batchId][$line->product_id])) {
                    $available = $quantity;
                    $reason = 'varian tidak ada di batch '.$linked->get($batchId)?->code;
                } else {
                    $room = max(0, $quota[$batchId][$line->product_id]);
                    $quota[$batchId][$line->product_id] -= $quantity;
                    if ($quantity > $room) {
                        $available = $quantity - $room;
                        $reason = 'lebih dari jumlah di batch '.$linked->get($batchId)?->code;
                    }
                }

                return [
                    'item_id' => (int) $line->id,
                    'inbound_id' => (int) $line->inbound_id,
                    'inbound_code' => $line->inbound_code,
                    'date' => substr((string) $line->inbound_date, 0, 10),
                    'product_id' => (int) $line->product_id,
                    'batch_id' => $batchId ? (int) $batchId : null,
                    'batch_code' => $batchId ? $linked->get($batchId)?->code : null,
                    'quantity' => $quantity,
                    'available' => $available,
                    'reason' => $reason,
                ];
            })
            ->filter(fn ($line) => $line['available'] > 0)
            ->groupBy('product_id')
            ->map(fn ($rows) => $rows->values()->all());
    }

    /**
     * Jalankan usulan: tautkan ulang baris penerimaan, lalu (opsional) tutup
     * batch yang jumlahnya sudah cukup tetapi variannya berbeda.
     *
     * Per batch yang variannya berbeda: 'close' = tutup dengan alasan,
     * 'match' = ubah varian batch mengikuti yang diterima (data batch yang
     * salah, mis. dicatat Jumbo padahal dijahit Standar).
     *
     * @param  array<int, string>  $mismatchActions  batch id => close|match
     * @return array{moved: int, pcs: int, closed: int, matched: int}
     */
    public function apply(array $mismatchActions = []): array
    {
        $plan = $this->plan();

        return DB::transaction(function () use ($plan, $mismatchActions) {
            $touched = [];
            $pcs = 0;

            foreach ($plan['moves'] as $move) {
                /** @var InboundItem|null $item */
                $item = InboundItem::query()->lockForUpdate()->find($move['item_id']);
                if (! $item || (int) $item->sewing_batch_id === (int) $move['to_batch_id']) {
                    continue;
                }

                $take = min((int) $move['quantity'], (int) $item->quantity);
                if ($take <= 0) {
                    continue;
                }

                if ($take >= $item->quantity) {
                    $item->forceFill(['sewing_batch_id' => $move['to_batch_id']])->save();
                } else {
                    // Pecah baris: bagian yang dipindah menjadi baris baru.
                    $rest = $item->quantity - $take;
                    $damagedMoved = max(0, (int) $item->damaged_quantity - $rest);

                    InboundItem::query()->create([
                        'inbound_id' => $item->inbound_id,
                        'product_id' => $item->product_id,
                        'supplier_id' => $item->supplier_id ?? SewingBatch::query()->whereKey($move['to_batch_id'])->value('supplier_id'),
                        'sewing_batch_id' => $move['to_batch_id'],
                        'quantity' => $take,
                        'damaged_quantity' => $damagedMoved,
                        'expected_quantity' => null,
                        'note' => trim(($item->note ? $item->note.' · ' : '').'sinkron WIP Jahit'),
                    ]);

                    $item->forceFill([
                        'quantity' => $rest,
                        'damaged_quantity' => (int) $item->damaged_quantity - $damagedMoved,
                    ])->save();
                }

                $touched[$item->inbound_id] = true;
                $pcs += $take;

                ActivityLog::record(
                    ActivityLog::EVENT_UPDATED,
                    Inbound::query()->find($item->inbound_id),
                    description: "Sinkron WIP Jahit: {$take} pcs {$move['sku']} ditautkan ke {$move['to_batch_code']}"
                        .($move['from_batch_code'] ? " (sebelumnya {$move['from_batch_code']})" : ' (sebelumnya tanpa batch)'),
                );
            }

            // Header dokumen: batch/pemasok hanya terisi bila semua baris sama.
            foreach (array_keys($touched) as $inboundId) {
                $items = InboundItem::query()->where('inbound_id', $inboundId)->get(['supplier_id', 'sewing_batch_id']);
                $uniform = fn (string $key) => $items->pluck($key)->unique()->count() === 1 ? $items->first()->{$key} : null;

                Inbound::query()->whereKey($inboundId)->update([
                    'supplier_id' => $uniform('supplier_id'),
                    'sewing_batch_id' => $uniform('sewing_batch_id'),
                ]);
            }

            $closed = 0;
            $matched = 0;
            $allowed = collect($plan['mismatched'])->keyBy('batch_id');
            foreach ($mismatchActions as $batchId => $action) {
                $row = $allowed->get((int) $batchId);
                $batch = $row ? SewingBatch::query()->whereNull('closed_at')->with('items')->find((int) $batchId) : null;
                if (! $batch) {
                    continue;
                }

                $left = collect($row['left'])->map(fn ($line) => "{$line['sku']} {$line['quantity']}")->implode(', ');

                if ($action === 'match' && $row['can_match']) {
                    $before = $batch->items->map(fn ($item) => $this->skuOf($item->product_id).' '.$item->quantity)->implode(', ');
                    $batch->items()->delete();
                    foreach ($row['received_lines'] as $line) {
                        $batch->items()->create(['product_id' => $line['product_id'], 'quantity' => $line['quantity']]);
                    }
                    $after = collect($row['received_lines'])->map(fn ($line) => "{$line['sku']} {$line['quantity']}")->implode(', ');
                    ActivityLog::record(ActivityLog::EVENT_UPDATED, $batch,
                        description: "Sinkron WIP Jahit: varian batch disamakan dengan penerimaan ({$before} → {$after})");
                    $matched++;
                } elseif ($action === 'close') {
                    $batch->forceFill([
                        'closed_at' => now(),
                        'close_reason' => \Illuminate\Support\Str::limit("Sinkron: diterima {$row['received']}/{$row['sent']} pcs, beda varian (sisa {$left})", 250, '…'),
                    ])->save();
                    $closed++;
                }
            }

            return ['moved' => count($plan['moves']), 'pcs' => $pcs, 'closed' => $closed, 'matched' => $matched];
        });
    }
}
