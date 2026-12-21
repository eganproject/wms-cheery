<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\StockAdjustment;
use App\Models\StockMovement;
use App\Services\ApprovalService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Edit stok langsung dari Master Barang, khusus Super Admin.
 *
 * Angka stok tidak pernah ditimpa begitu saja. Setiap perubahan dibukukan
 * sebagai dokumen Penyesuaian Stok (ADJ-) yang langsung disetujui, jadi tetap
 * muncul di Mutasi Stok, Koreksi Stok, kartu stok, dan Riwayat Perubahan —
 * persis seperti penyesuaian yang dibuat lewat menunya sendiri.
 */
class ProductStockController extends Controller
{
    public const MAX_QUANTITY = 9_999_999;

    public function __construct(protected ApprovalService $approvals)
    {
    }

    public function update(Request $request, Product $product): RedirectResponse
    {
        abort_unless($request->user()?->isSuperAdmin(), 403);

        if ($product->isBundle()) {
            return back()->with('error', "{$product->sku} adalah paket bundling dan tidak punya stok sendiri. Ubah stok barang isinya.");
        }

        try {
            $data = $request->validate([
                'stock' => ['required', 'integer', 'min:0', 'max:'.self::MAX_QUANTITY],
                'damaged_stock' => ['required', 'integer', 'min:0', 'max:'.self::MAX_QUANTITY],
                // Angka yang terlihat saat dialog dibuka. Dipakai untuk menolak
                // penyimpanan bila stoknya keburu bergerak di tempat lain.
                'expected_stock' => ['required', 'integer', 'min:0'],
                'expected_damaged_stock' => ['required', 'integer', 'min:0'],
                'reason' => ['required', 'string', Rule::in(StockAdjustment::reasons())],
                'note' => ['nullable', 'string', 'max:500'],
            ], [
                'stock.required' => 'Stok layak jual wajib diisi.',
                'stock.integer' => 'Stok layak jual harus bilangan bulat.',
                'stock.min' => 'Stok layak jual tidak boleh minus.',
                'stock.max' => 'Stok layak jual terlalu besar.',
                'damaged_stock.required' => 'Stok rusak wajib diisi.',
                'damaged_stock.integer' => 'Stok rusak harus bilangan bulat.',
                'damaged_stock.min' => 'Stok rusak tidak boleh minus.',
                'damaged_stock.max' => 'Stok rusak terlalu besar.',
                'reason.required' => 'Pilih alasan perubahan stok.',
                'reason.in' => 'Alasan perubahan stok tidak dikenal.',
            ]);

            $documents = DB::transaction(fn () => $this->apply($product, $data));
        } catch (ValidationException $exception) {
            // Dialognya sudah tertutup setelah halaman dimuat ulang, jadi
            // pesannya dikirim sebagai notifikasi, bukan galat per kolom.
            return back()->with('error', collect($exception->errors())->flatten()->implode(' '));
        }

        if ($documents === []) {
            return back()->with('success', "Stok {$product->name} tidak berubah — angkanya sama dengan yang tercatat.");
        }

        $summary = collect($documents)
            ->map(fn (array $line) => sprintf(
                '%s %s → %s (%s) lewat %s',
                $line['label'],
                number_format($line['from'], 0, ',', '.'),
                number_format($line['to'], 0, ',', '.'),
                ($line['to'] > $line['from'] ? '+' : '').number_format($line['to'] - $line['from'], 0, ',', '.'),
                $line['code'],
            ))
            ->implode('; ');

        return back()->with('success', "Stok {$product->name} diperbarui: {$summary}.");
    }

    /**
     * Dijalankan di dalam satu transaksi dengan baris barang terkunci, jadi
     * tidak ada dokumen lain yang bisa menggeser saldonya di tengah jalan.
     *
     * @param  array<string, mixed>  $data
     * @return array<int, array<string, mixed>>
     */
    protected function apply(Product $product, array $data): array
    {
        $locked = Product::lockForUpdate()->findOrFail($product->id);

        $current = [
            StockMovement::BUCKET_GOOD => (int) $locked->stock,
            StockMovement::BUCKET_DAMAGED => (int) $locked->damaged_stock,
        ];

        $expected = [
            StockMovement::BUCKET_GOOD => (int) $data['expected_stock'],
            StockMovement::BUCKET_DAMAGED => (int) $data['expected_damaged_stock'],
        ];

        $target = [
            StockMovement::BUCKET_GOOD => (int) $data['stock'],
            StockMovement::BUCKET_DAMAGED => (int) $data['damaged_stock'],
        ];

        /*
            Stok yang diketik adalah angka akhir, bukan selisih. Bila saldonya
            sudah bergerak sejak dialog dibuka (paket diserahkan, barang masuk),
            angka akhir itu disusun dari angka yang sudah basi. Menyimpannya
            akan diam-diam menghapus atau menggandakan pergerakan tadi, jadi
            penyimpanan ditolak dan pengguna diminta melihat angka terbaru.
            Ini juga yang membuat klik ganda tidak menerapkan perubahan dua kali.
        */
        foreach ($current as $bucket => $value) {
            if ($value !== $expected[$bucket]) {
                $label = StockAdjustment::buckets()[$bucket];

                throw ValidationException::withMessages([
                    'stock' => "{$label} {$locked->name} baru saja berubah dari {$expected[$bucket]} menjadi {$value} {$locked->unit} sejak form dibuka. Tidak ada yang disimpan — buka lagi Edit Stok dan isi ulang dari angka terbaru.",
                ]);
            }
        }

        /*
            Unit yang sudah dikemas di QC Kemas masih termasuk stok sampai
            paketnya diserahkan ke kurir. Stok di bawah angka itu membuat paket
            yang sudah jadi tertahan di Serah Terima karena stoknya habis.
        */
        if ($target[StockMovement::BUCKET_GOOD] < $current[StockMovement::BUCKET_GOOD]) {
            $held = (int) (Product::unitsHeldInPackages([$locked->id])[$locked->id] ?? 0);

            if ($target[StockMovement::BUCKET_GOOD] < $held) {
                throw ValidationException::withMessages([
                    'stock' => "Stok layak jual {$locked->name} minimal {$held} {$locked->unit}: sebanyak itu sudah dikemas di QC Kemas dan menunggu serah terima. Tidak ada yang disimpan.",
                ]);
            }
        }

        $note = collect(['Edit stok langsung dari Master Barang', trim((string) ($data['note'] ?? ''))])
            ->filter()
            ->implode(' — ');

        $documents = [];

        foreach ($target as $bucket => $value) {
            if ($value === $current[$bucket]) {
                continue;
            }

            $adjustment = StockAdjustment::create([
                'code' => StockAdjustment::nextCode(),
                'date' => now()->toDateString(),
                'bucket' => $bucket,
                'reason' => $data['reason'],
                'note' => $note,
                'status' => StockAdjustment::STATUS_DRAFT,
                'user_id' => auth()->id(),
            ]);

            $adjustment->items()->create([
                'product_id' => $locked->id,
                'system_quantity' => $current[$bucket],
                'actual_quantity' => $value,
            ]);

            // Jalur yang sama dengan tombol "Simpan & Terapkan" di menu
            // Penyesuaian Stok: tercatat pengaju, penyetuju, dan mutasinya.
            $this->approvals->submitAndApprove($adjustment->load('items.product'));

            $documents[] = [
                'label' => StockAdjustment::buckets()[$bucket],
                'from' => $current[$bucket],
                'to' => $value,
                'code' => $adjustment->code,
            ];
        }

        return $documents;
    }
}
