<?php

namespace App\Console\Commands;

use App\Support\SewingBatchSync;
use Illuminate\Console\Command;

/**
 * Sinkron WIP Jahit dari terminal (sama dengan tombol Sinkronkan WIP Jahit).
 *
 * Tanpa --apply hanya menampilkan usulan. Dengan --apply, baris penerimaan
 * ditautkan ulang ke batch yang benar. Batch yang variannya berbeda tidak
 * diubah di sini: pilih tindakannya lewat halaman Sinkron WIP Jahit.
 */
class SyncSewingBatches extends Command
{
    protected $signature = 'wip-jahit:sinkron
                            {--apply : Tulis perubahannya. Tanpa ini hanya ditampilkan.}';

    protected $description = 'Cocokkan batch WIP Jahit dengan Penerimaan Barang yang sudah disetujui';

    public function handle(SewingBatchSync $sync): int
    {
        $plan = $sync->plan();

        $this->info("Batch WIP Jahit terbuka: {$plan['open_batches']}");

        if ($plan['moves']) {
            $this->table(['Penerimaan', 'SKU', 'Pcs', 'Dari', 'Ke', 'Alasan'], collect($plan['moves'])->map(fn ($move) => [
                $move['inbound_code'], $move['sku'], $move['quantity'], $move['from_batch_code'] ?? '-', $move['to_batch_code'], $move['reason'],
            ])->all());
        } else {
            $this->line('Tidak ada baris penerimaan yang perlu ditautkan ulang.');
        }

        foreach ($plan['mismatched'] as $row) {
            $this->warn("{$row['batch_code']} ({$row['supplier']}): diterima {$row['received']}/{$row['sent']} pcs tetapi beda varian. Selesaikan di halaman Sinkron WIP Jahit.");
        }
        foreach ($plan['pending'] as $row) {
            $this->line("Belum disetujui: {$row['inbound_code']} (".implode(', ', $row['batches']).')');
        }

        if (! $this->option('apply')) {
            if ($plan['moves']) {
                $this->comment('Jalankan lagi dengan --apply untuk menyimpan.');
            }

            return self::SUCCESS;
        }

        $result = $sync->apply();
        $this->info("Selesai: {$result['pcs']} pcs dari {$result['moved']} baris ditautkan ulang.");

        return self::SUCCESS;
    }
}
