<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\ShipmentOrder;
use App\Models\ShipmentOrderItem;
use App\Services\OrderPlanner;
use App\Services\ShipmentOrderCanceller;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * Aksi massal di halaman Pesanan: pesanan yang dicentang, atau seluruh hasil
 * tab + saringan yang sedang aktif.
 *
 * Aksinya hanya aksi per baris yang sudah ada, dijalankan untuk banyak resi
 * sekaligus dengan aturan yang sama: ubah batas kirim, kembalikan batas kirim
 * ke hitungan sistem, tandai batal, dan cabut batal. Export Excel lewat
 * OrderController::export.
 */
class OrderBulkController extends Controller implements HasMiddleware
{
    /** Paling banyak resi yang diubah sekali jalan. */
    public const MAX = 2000;

    public const ACTIONS = [
        'deadline' => 'Ubah batas kirim',
        'deadline_reset' => 'Kembalikan batas kirim ke hitungan sistem',
        'cancel' => 'Tandai batal',
        'restore' => 'Cabut pembatalan',
    ];

    public static function middleware(): array
    {
        return [
            new Middleware('can:imports.view'),
        ];
    }

    /**
     * Ringkasan pilihan "seluruh hasil saringan": jumlah pesanan, unit, SKU,
     * dan sebarannya per tahap. Dipanggil hanya saat pilihan itu dibuat,
     * bukan pada setiap buka halaman.
     */
    public function summary(Request $request, OrderController $orders): JsonResponse
    {
        $target = fn () => $this->target($request, $orders);
        $items = ShipmentOrderItem::query()->whereIn('shipment_order_id', $target()->select('shipment_orders.id'));

        $stage = OrderController::stageFrom($request);
        $stages = collect($stage === '' ? array_keys(OrderController::STAGE_LABELS) : [$stage])
            ->mapWithKeys(fn (string $value) => [OrderController::STAGE_LABELS[$value] => $target()->atStage($value)->count()])
            ->filter();

        return response()->json([
            'orders' => $target()->count(),
            'units' => (int) (clone $items)->sum('quantity'),
            'skus' => (clone $items)->distinct()->count('sku'),
            'stages' => $stages,
        ]);
    }

    public function store(Request $request, OrderController $orders, OrderPlanner $planner, ShipmentOrderCanceller $canceller): RedirectResponse
    {
        $data = $request->validate([
            'action' => ['required', 'in:'.implode(',', array_keys(self::ACTIONS))],
            'scope' => ['required', 'in:selected,filtered'],
            'ids' => ['required_if:scope,selected', 'array'],
            'ids.*' => ['integer'],
            'ship_by' => ['required_if:action,deadline', 'nullable', 'date'],
            'cancellation_reason' => ['required_if:action,cancel', 'nullable', 'string', 'max:255'],
        ], [
            'ship_by.required_if' => 'Isi batas kirim yang baru.',
            'cancellation_reason.required_if' => 'Isi alasan pembatalan.',
        ], [
            'ids' => 'pesanan yang dipilih',
            'ship_by' => 'batas kirim',
            'cancellation_reason' => 'alasan pembatalan',
        ]);

        $action = $data['action'];
        abort_unless($request->user()->can(in_array($action, ['cancel', 'restore'], true) ? 'imports.cancel' : 'imports.create'), 403);

        // Sasaran ditentukan ulang di server (bukan dipercaya dari layar),
        // lalu dikunci menjadi daftar id supaya setiap langkah memakai resi
        // yang sama.
        $ids = $this->target($request, $orders)->limit(self::MAX + 1)->pluck('shipment_orders.id');
        $total = $ids->count();
        $target = ShipmentOrder::query()->whereIn('shipment_orders.id', $ids);

        if ($total === 0) {
            return $this->back($request)->with('error', 'Tidak ada pesanan yang cocok. Mungkin sudah berubah; muat ulang halamannya.');
        }

        if ($total > self::MAX) {
            return $this->back($request)->with('error', 'Terlalu banyak pesanan dipilih: paling banyak '.number_format(self::MAX, 0, ',', '.').' sekali jalan. Persempit saringannya dulu.');
        }

        $message = match ($action) {
            'deadline' => $this->deadline($request, $target, $total, Carbon::parse($data['ship_by'])->startOfMinute()),
            'deadline_reset' => $this->deadlineReset($target, $total),
            'cancel' => $this->cancel($request, $target, $total, $data['cancellation_reason'], $canceller),
            'restore' => $this->restore($target, $total, $canceller),
        };

        if (in_array($action, ['deadline', 'deadline_reset'], true)) {
            // Dipaksa, sama seperti ubah batas kirim satu resi: urutan dan
            // kesiapan stok harus langsung ikut berubah.
            $planner->refresh(force: true);
        }

        [$type, $text] = $message;

        return $this->back($request)->with($type, $text);
    }

    /** @return array{0: string, 1: string} */
    protected function deadline(Request $request, Builder $target, int $total, Carbon $shipBy): array
    {
        $changed = (clone $target)->open()->update([
            'ship_by' => $shipBy,
            'ship_by_source' => OrderPlanner::SOURCE_MANUAL,
            'ship_by_set_by' => $request->user()->id,
            'ship_by_set_at' => now(),
            'updated_at' => now(),
        ]);

        $this->logBulk($changed, "Batas kirim {$changed} resi diubah ke {$shipBy->translatedFormat('d M Y H:i')}");

        return $this->report($changed, $total, "Batas kirim {$changed} resi diubah ke {$shipBy->translatedFormat('d M Y H:i')}.", 'sudah dikirim atau batal');
    }

    /** @return array{0: string, 1: string} */
    protected function deadlineReset(Builder $target, int $total): array
    {
        $changed = (clone $target)->open()->update([
            'ship_by' => \Illuminate\Support\Facades\DB::raw('computed_ship_by'),
            'ship_by_source' => null,
            'ship_by_set_by' => null,
            'ship_by_set_at' => null,
            'updated_at' => now(),
        ]);

        $this->logBulk($changed, "Batas kirim {$changed} resi kembali mengikuti hitungan sistem");

        return $this->report($changed, $total, "Batas kirim {$changed} resi kembali mengikuti hitungan sistem.", 'sudah dikirim atau batal');
    }

    /** Ubah massal lewat query tidak melewati model, jadi dicatat di sini. */
    protected function logBulk(int $changed, string $description): void
    {
        if ($changed > 0) {
            ActivityLog::record(ActivityLog::EVENT_BULK, new ShipmentOrder, $description, label: "{$changed} resi");
        }
    }

    /**
     * Tandai batal satu per satu dengan aturan yang sama seperti tombol per
     * baris. Paket yang sudah diserahkan ke kurir sengaja dilewati di aksi
     * massal: membatalkannya mengembalikan stok dan paketnya harus diambil
     * kembali dari kurir, jadi dikerjakan satu per satu dari barisnya.
     *
     * @return array{0: string, 1: string}
     */
    protected function cancel(Request $request, Builder $target, int $total, string $reason, ShipmentOrderCanceller $canceller): array
    {
        $done = 0;
        $skipped = ['sudah batal' => 0, 'sudah diserahkan ke kurir' => 0, 'lewat hari QC kemas' => 0, 'gagal' => 0];

        foreach ((clone $target)->with('outbound.items')->lazyById(200, 'shipment_orders.id', 'id') as $order) {
            if ($order->isCancelled()) {
                $skipped['sudah batal']++;
            } elseif ($order->outbound?->isPosted()) {
                $skipped['sudah diserahkan ke kurir']++;
            } elseif ($order->cancellationBlocker()) {
                $skipped['lewat hari QC kemas']++;
            } else {
                try {
                    $canceller->cancel($order, $reason, $request->user()->id);
                    $done++;
                } catch (ValidationException) {
                    $skipped['gagal']++;
                }
            }
        }

        $text = $done > 0
            ? "{$done} resi ditandai batal. Paketnya tidak bisa lagi discan maupun dikirim."
            : 'Tidak ada resi yang ditandai batal.';
        $notes = collect($skipped)->filter()->map(fn (int $count, string $why) => "{$count} {$why}")->implode(', ');

        if ($notes !== '') {
            $text .= " Dilewati: {$notes}.";
        }

        if ($skipped['sudah diserahkan ke kurir'] > 0) {
            $text .= ' Paket yang sudah diserahkan ke kurir dibatalkan satu per satu dari barisnya.';
        }

        return [$done > 0 ? 'success' : 'error', $text];
    }

    /** @return array{0: string, 1: string} */
    protected function restore(Builder $target, int $total, ShipmentOrderCanceller $canceller): array
    {
        $done = 0;

        foreach ((clone $target)->whereNotNull('shipment_orders.cancelled_at')->lazyById(200, 'shipment_orders.id', 'id') as $order) {
            $canceller->restore($order);
            $done++;
        }

        return $this->report($done, $total, "Pembatalan {$done} resi dicabut.", 'tidak sedang batal');
    }

    /** @return array{0: string, 1: string} */
    protected function report(int $changed, int $total, string $text, string $skipReason): array
    {
        if ($changed === 0) {
            return ['error', "Tidak ada yang diubah: {$total} resi yang dipilih {$skipReason}."];
        }

        $skipped = $total - $changed;

        return ['success', $text.($skipped > 0 ? " {$skipped} resi dilewati karena {$skipReason}." : '')];
    }

    protected function target(Request $request, OrderController $orders): Builder
    {
        $ids = OrderController::selectedIds($request);

        return $ids !== null
            ? ShipmentOrder::query()->whereIn('shipment_orders.id', $ids)
            : $orders->selection($request);
    }

    protected function back(Request $request): RedirectResponse
    {
        return redirect()->route('admin.orders.index', array_filter(
            $request->only([...OrderController::FILTER_KEYS, 'page']),
            fn ($value) => filled($value),
        ));
    }
}
