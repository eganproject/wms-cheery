<?php

namespace App\Support;

use App\Models\ActivityLog;
use App\Models\Fabric;
use App\Models\JobPosition;
use App\Models\Product;
use App\Models\ProductGroup;
use App\Models\Role;
use App\Models\Supplier;
use App\Models\User;
use App\Models\WorkShift;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Throwable;

/**
 * Ubah nilai mentah di riwayat perubahan menjadi teks yang dimengerti orang:
 * id role/pemasok/barang menjadi namanya, 1/0 menjadi Ya/Tidak, tanggal
 * menjadi format Indonesia. Nama dimuat sekaligus untuk satu halaman.
 */
class ActivityValues
{
    /** @var array<string, array{0: class-string, 1: string}> */
    protected const REFERENCES = [
        'role_id' => [Role::class, 'name'],
        'supplier_id' => [Supplier::class, 'name'],
        'product_group_id' => [ProductGroup::class, 'name'],
        'product_id' => [Product::class, 'sku'],
        'bundle_id' => [Product::class, 'sku'],
        'component_id' => [Product::class, 'sku'],
        'fabric_id' => [Fabric::class, 'name'],
        'job_position_id' => [JobPosition::class, 'name'],
        'work_shift_id' => [WorkShift::class, 'name'],
        'user_id' => [User::class, 'name'],
        'approved_by' => [User::class, 'name'],
        'submitted_by' => [User::class, 'name'],
        'rejected_by' => [User::class, 'name'],
        'reversed_by' => [User::class, 'name'],
        'cancelled_by' => [User::class, 'name'],
        'closed_by' => [User::class, 'name'],
        'uploaded_by' => [User::class, 'name'],
        'created_by' => [User::class, 'name'],
        'ship_by_set_by' => [User::class, 'name'],
        'foreign_updated_by' => [User::class, 'name'],
        'applied_by' => [User::class, 'name'],
    ];

    /** @var array<class-string, array<int|string, string>> */
    protected array $names = [];

    /**
     * @param  iterable<ActivityLog>  $logs
     */
    public function __construct(iterable $logs)
    {
        $ids = [];

        foreach ($logs as $log) {
            foreach ((array) $log->changes as $field => $value) {
                if (! isset(self::REFERENCES[$field])) {
                    continue;
                }

                [$class] = self::REFERENCES[$field];
                foreach ($log->event === ActivityLog::EVENT_UPDATED ? (array) $value : [$value] as $id) {
                    if (is_numeric($id)) {
                        $ids[$class][(int) $id] = true;
                    }
                }
            }
        }

        foreach ($ids as $class => $set) {
            $column = collect(self::REFERENCES)->first(fn ($ref) => $ref[0] === $class)[1];
            $this->names[$class] = $class::query()->whereKey(array_keys($set))->pluck($column, 'id')->all();
        }
    }

    public function format(string $field, mixed $value): string
    {
        if ($value === null || $value === '') {
            return '—';
        }

        if ($value === ActivityLog::MASKED) {
            return 'diubah';
        }

        if (is_array($value)) {
            return implode(', ', array_map(fn ($item) => is_scalar($item) ? (string) $item : json_encode($item), $value));
        }

        if (isset(self::REFERENCES[$field]) && is_numeric($value)) {
            [$class] = self::REFERENCES[$field];

            return $this->names[$class][(int) $value] ?? '#'.$value.' (sudah dihapus)';
        }

        if ((str_starts_with($field, 'is_') || in_array($field, ['single'], true)) && in_array((string) $value, ['0', '1'], true)) {
            return $value == 1 ? 'Ya' : 'Tidak';
        }

        if (is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}( \d{2}:\d{2}(:\d{2})?)?$/', $value)) {
            try {
                $date = Carbon::parse($value);

                return strlen($value) > 10 && $date->format('H:i:s') !== '00:00:00'
                    ? $date->translatedFormat('d M Y H:i')
                    : $date->translatedFormat('d M Y');
            } catch (Throwable) {
                return $value;
            }
        }

        if ($field === 'cost' || $field === 'sale_amount') {
            return 'Rp '.number_format((float) $value, 0, ',', '.');
        }

        if (is_numeric($value) && str_contains((string) $value, '.')) {
            return rtrim(rtrim(number_format((float) $value, 2, ',', '.'), '0'), ',');
        }

        return (string) $value;
    }

    /**
     * Baris perubahan siap tampil: [label kolom, nilai lama, nilai baru].
     * Nilai lama null untuk data baru/terhapus dan daftar hak akses.
     *
     * @return Collection<int, array{label: string, old: ?string, new: string}>
     */
    public function rows(ActivityLog $log): Collection
    {
        return collect((array) $log->changes)->map(function ($value, $field) use ($log) {
            $label = ActivityLog::fieldLabel((string) $field, $log->subject_type);

            if ($log->event === ActivityLog::EVENT_UPDATED && is_array($value) && array_is_list($value) && count($value) === 2) {
                return ['label' => $label, 'old' => $this->format((string) $field, $value[0]), 'new' => $this->format((string) $field, $value[1])];
            }

            return ['label' => $label, 'old' => null, 'new' => $this->format((string) $field, $value)];
        })->values();
    }
}
