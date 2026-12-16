<?php

namespace App\Services;

use App\Models\ShipmentOrder;
use Illuminate\Support\Facades\DB;

/**
 * Tandai satu resi batal: dipakai tombol Tandai batal per baris dan aksi
 * massal di halaman Pesanan, supaya aturannya sama persis.
 *
 * Pemanggil memeriksa cancellationBlocker() lebih dulu.
 */
class ShipmentOrderCanceller
{
    public function __construct(protected StockService $stock, protected ApprovalService $approvals)
    {
    }

    /**
     * @return bool true bila paketnya sudah diserahkan ke kurir dan stoknya dikembalikan
     *
     * @throws \Illuminate\Validation\ValidationException
     */
    public function cancel(ShipmentOrder $order, string $reason, int $userId): bool
    {
        $outbound = $order->outbound;
        $shipped = (bool) $outbound?->isPosted();

        DB::transaction(function () use ($order, $outbound, $userId, $reason) {
            if ($outbound?->isPosted()) {
                // Sudah serah terima hari ini: stoknya dikembalikan.
                $this->stock->reverseOutbound(
                    $outbound,
                    "Batal kirim {$outbound->code} · resi {$order->tracking_number} dibatalkan: {$reason}",
                );
            } elseif ($outbound?->isPending()) {
                // Jangan sampai pengajuannya disetujui setelah pesanannya batal.
                $this->approvals->withdraw($outbound);
            }

            $order->forceFill([
                'cancelled_at' => now(),
                'cancelled_by' => $userId,
                'cancellation_reason' => $reason,
            ])->save();
        });

        return $shipped;
    }

    /** Cabut tanda batal. */
    public function restore(ShipmentOrder $order): void
    {
        $order->forceFill([
            'cancelled_at' => null,
            'cancelled_by' => null,
            'cancellation_reason' => null,
        ])->save();
    }
}
