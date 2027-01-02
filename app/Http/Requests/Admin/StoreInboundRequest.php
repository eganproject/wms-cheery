<?php

namespace App\Http\Requests\Admin;

use App\Http\Requests\Admin\Concerns\RejectsBundleLines;
use Illuminate\Foundation\Http\FormRequest;

class StoreInboundRequest extends FormRequest
{
    use RejectsBundleLines;

    protected function bundleLineAction(): string
    {
        return 'penerimaan barang';
    }

    public function authorize(): bool
    {
        return $this->user()->can('inbounds.create');
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'date' => ['required', 'date'],
            'supplier_id' => ['nullable', 'integer', 'exists:suppliers,id'],
            'sewing_batch_id' => ['nullable', 'integer', 'exists:sewing_batches,id'],
            'reference' => ['nullable', 'string', 'max:100'],
            'note' => ['nullable', 'string', 'max:1000'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.product_id' => ['required', 'integer', 'exists:products,id'],
            // Asal per baris (mode banyak pemasok / batch).
            'items.*.supplier_id' => ['nullable', 'integer', 'exists:suppliers,id'],
            'items.*.sewing_batch_id' => ['nullable', 'integer', 'exists:sewing_batches,id'],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:1000000'],
            'items.*.damaged_quantity' => ['nullable', 'integer', 'min:0', 'max:1000000'],
            // Jumlah di surat jalan pemasok; kosong = tidak dicatat.
            'items.*.expected_quantity' => ['nullable', 'integer', 'min:0', 'max:1000000'],
            'items.*.note' => ['nullable', 'string', 'max:255'],
        ];
    }

    /**
     * Yang rusak adalah bagian dari yang diterima, bukan tambahan di luarnya.
     *
     * Diperiksa di sini, bukan lewat aturan lte: pesannya jadi menyebut baris
     * yang mana, dan aturan bawaan tidak menangani rujukan antar baris berindeks
     * dengan andal.
     */
    public function withValidator($validator): void
    {
        $validator->after(function ($validator) {
            $this->rejectBundleLines($validator);

            // Batch WIP Jahit harus milik penjahit (pemasok) yang dipilih.
            $multi = $this->boolean('multi_source');
            $batchIds = collect($this->input('items', []))->pluck('sewing_batch_id')->filter()->unique();
            $owners = \App\Models\SewingBatch::whereIn('id', $batchIds)->pluck('supplier_id', 'id');

            foreach ($this->input('items', []) as $index => $item) {
                $batchId = $item['sewing_batch_id'] ?? null;

                if ($batchId && $owners->has($batchId) && (int) $owners[$batchId] !== (int) ($item['supplier_id'] ?? 0)) {
                    $multi
                        ? $validator->errors()->add("items.{$index}.sewing_batch_id", 'Batch WIP Jahit pada baris '.($index + 1).' bukan milik pemasok baris itu.')
                        : $validator->errors()->add('sewing_batch_id', 'Batch WIP Jahit ini bukan milik pemasok yang dipilih.');

                    if (! $multi) {
                        break;
                    }
                }
            }

            /*
                Varian baris harus ada di batch yang dipilih. Tanpa ini, batch
                yang isinya Jumbo bisa "diterima" dengan barang Standar: stok
                Standar bertambah, sedangkan batchnya tetap menunggu Jumbo.
            */
            $batchProducts = \App\Models\SewingBatchItem::whereIn('sewing_batch_id', $batchIds)
                ->get(['sewing_batch_id', 'product_id'])
                ->groupBy('sewing_batch_id')
                ->map(fn ($rows) => $rows->pluck('product_id')->map(fn ($id) => (int) $id)->all());
            $batchCodes = \App\Models\SewingBatch::whereIn('id', $batchIds)->pluck('code', 'id');

            foreach ($this->input('items', []) as $index => $item) {
                $batchId = (int) ($item['sewing_batch_id'] ?? 0);
                $productId = (int) ($item['product_id'] ?? 0);

                if ($batchId && $productId && $batchCodes->has($batchId) && ! in_array($productId, $batchProducts->get($batchId, []), true)) {
                    $sku = \App\Models\Product::whereKey($productId)->value('sku');
                    $validator->errors()->add(
                        'items',
                        'Baris '.($index + 1).": {$sku} tidak ada di batch WIP Jahit {$batchCodes[$batchId]}. Ganti barangnya sesuai batch, atau pilih \"Bukan dari batch jahit\".",
                    );
                }
            }

            foreach ($this->input('items', []) as $index => $item) {
                $damaged = (int) ($item['damaged_quantity'] ?? 0);

                if ($damaged > (int) ($item['quantity'] ?? 0)) {
                    $validator->errors()->add(
                        "items.{$index}.damaged_quantity",
                        'Jumlah rusak tidak boleh melebihi jumlah yang diterima.',
                    );
                }
            }
        });
    }

    /**
     * Baris kosong dari form dinamis dibuang sebelum divalidasi.
     */
    protected function prepareForValidation(): void
    {
        $items = collect($this->input('items', []))
            ->filter(fn ($item) => filled($item['product_id'] ?? null))
            ->values();

        if ($this->boolean('multi_source')) {
            /*
                Banyak pemasok / batch: asal dicatat per baris. Baris yang
                memilih batch tanpa pemasok memakai penjahit batch itu.
                Header diisi hanya bila semua baris sama asalnya.
            */
            $owners = \App\Models\SewingBatch::whereIn('id', $items->pluck('sewing_batch_id')->filter()->unique())->pluck('supplier_id', 'id');

            $items = $items->map(function ($item) use ($owners) {
                $batchId = filled($item['sewing_batch_id'] ?? null) ? (int) $item['sewing_batch_id'] : null;
                $supplierId = filled($item['supplier_id'] ?? null) ? (int) $item['supplier_id'] : null;

                if ($batchId && ! $supplierId && $owners->has($batchId)) {
                    $supplierId = (int) $owners[$batchId];
                }

                return ['supplier_id' => $supplierId, 'sewing_batch_id' => $batchId] + $item;
            });

            $uniform = fn (string $key) => $items->pluck($key)->unique()->count() === 1 ? $items->first()[$key] : null;

            $this->merge([
                'supplier_id' => $items->isEmpty() ? null : $uniform('supplier_id'),
                'sewing_batch_id' => $items->isEmpty() ? null : $uniform('sewing_batch_id'),
            ]);
        } else {
            // Satu pemasok / batch untuk seluruh dokumen, seperti sebelumnya.
            $supplierId = $this->filled('supplier_id') ? $this->input('supplier_id') : null;
            $batchId = $this->filled('sewing_batch_id') ? $this->input('sewing_batch_id') : null;

            $items = $items->map(fn ($item) => ['supplier_id' => $supplierId, 'sewing_batch_id' => $batchId] + $item);
        }

        $this->merge(['items' => $items->values()->all()]);
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'items.required' => 'Tambahkan minimal satu baris barang.',
            'items.min' => 'Tambahkan minimal satu baris barang.',
            'items.*.product_id.required' => 'Barang pada salah satu baris belum dipilih.',
            'items.*.quantity.min' => 'Jumlah pada setiap baris minimal 1.',
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'date' => 'tanggal',
            'supplier_id' => 'pemasok',
            'reference' => 'nomor referensi',
            'note' => 'catatan',
        ];
    }
}
