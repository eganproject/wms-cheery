<?php

namespace App\Models\Concerns;

use App\Models\ActivityLog;
use BackedEnum;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Model;

/**
 * Catat otomatis setiap tambah, ubah, dan hapus data ke riwayat perubahan.
 *
 * Model yang memakainya bisa menimpa:
 * - activityLabel(): nama singkat data (bawaan: kode, SKU, atau nama).
 * - activityIgnored(): kolom yang tidak perlu dicatat (penghitung, jejak waktu).
 * - activityWatched(): bila diisi, hanya kolom ini yang dicatat saat diubah.
 * - shouldLogActivity(): lewati kejadian tertentu, mis. data hasil scan massal.
 *
 * Hanya perubahan lewat model yang tertangkap. Update langsung lewat query
 * (ubah massal) dicatat manual dengan ActivityLog::record().
 */
trait LogsActivity
{
    /** Kolom yang tidak pernah dicatat untuk model mana pun. */
    protected static array $activityAlwaysIgnored = ['created_at', 'updated_at', 'remember_token', 'last_login_at'];

    /** Nilainya rahasia: dicatat berubah, tapi isinya tidak disimpan. */
    protected static array $activityMasked = ['password', 'token', 'secret'];

    public static function bootLogsActivity(): void
    {
        static::created(function (Model $model): void {
            if ($model->shouldLogActivity(ActivityLog::EVENT_CREATED)) {
                ActivityLog::record(ActivityLog::EVENT_CREATED, $model, changes: $model->activitySnapshot(fromOriginal: false));
            }
        });

        static::updated(function (Model $model): void {
            if (! $model->shouldLogActivity(ActivityLog::EVENT_UPDATED)) {
                return;
            }

            $changes = $model->activityChanges();

            if ($changes !== []) {
                ActivityLog::record(ActivityLog::EVENT_UPDATED, $model, changes: $changes);
            }
        });

        static::deleted(function (Model $model): void {
            if ($model->shouldLogActivity(ActivityLog::EVENT_DELETED)) {
                ActivityLog::record(ActivityLog::EVENT_DELETED, $model, changes: $model->activitySnapshot(fromOriginal: true));
            }
        });
    }

    public function activityLabel(): string
    {
        foreach (['code', 'sku', 'tracking_number', 'name', 'filename', 'version_name'] as $column) {
            $value = $this->getAttribute($column);

            if (filled($value)) {
                $name = $this->getAttribute('name');

                return in_array($column, ['sku', 'code'], true) && filled($name) && $name !== $value
                    ? $value.' · '.$name
                    : (string) $value;
            }
        }

        return '#'.$this->getKey();
    }

    /** @return list<string> */
    public function activityIgnored(): array
    {
        return [];
    }

    /** @return list<string> */
    public function activityWatched(): array
    {
        return [];
    }

    public function shouldLogActivity(string $event): bool
    {
        return true;
    }

    /**
     * Perubahan dalam bentuk {kolom: [lama, baru]}.
     *
     * @return array<string, array{0: mixed, 1: mixed}>
     */
    public function activityChanges(): array
    {
        $changes = [];

        foreach (array_keys($this->getChanges()) as $column) {
            if (! $this->activityTracks($column)) {
                continue;
            }

            $old = $this->getRawOriginal($column);
            $new = $this->getAttributes()[$column] ?? null;

            if ($this->activityIsMasked($column)) {
                $changes[$column] = [ActivityLog::MASKED, ActivityLog::MASKED];

                continue;
            }

            $old = static::activityValue($old);
            $new = static::activityValue($new);

            // Angka 10 dan "10.00" dianggap sama: bukan perubahan sungguhan.
            if (is_numeric($old) && is_numeric($new) && (float) $old === (float) $new) {
                continue;
            }

            if ($old !== $new) {
                $changes[$column] = [$old, $new];
            }
        }

        return $changes;
    }

    /**
     * Isi data saat dibuat atau sebelum dihapus, tanpa kolom kosong.
     *
     * @return array<string, mixed>
     */
    public function activitySnapshot(bool $fromOriginal): array
    {
        $attributes = $fromOriginal ? $this->getRawOriginal() : $this->getAttributes();
        $snapshot = [];

        foreach ($attributes as $column => $value) {
            if ($column === $this->getKeyName() || ! $this->activityTracks($column) || $value === null || $value === '') {
                continue;
            }

            $snapshot[$column] = $this->activityIsMasked($column) ? ActivityLog::MASKED : static::activityValue($value);
        }

        return $snapshot;
    }

    protected function activityTracks(string $column): bool
    {
        if (in_array($column, static::$activityAlwaysIgnored, true) || in_array($column, $this->activityIgnored(), true)) {
            return false;
        }

        $watched = $this->activityWatched();

        return $watched === [] || in_array($column, $watched, true);
    }

    protected function activityIsMasked(string $column): bool
    {
        return in_array($column, static::$activityMasked, true) || in_array($column, $this->getHidden(), true);
    }

    protected static function activityValue(mixed $value): mixed
    {
        return match (true) {
            $value instanceof DateTimeInterface => $value->format('Y-m-d H:i:s'),
            $value instanceof BackedEnum => $value->value,
            is_bool($value) => $value ? 1 : 0,
            is_string($value) && mb_strlen($value) > 500 => mb_substr($value, 0, 500).'…',
            is_array($value), is_object($value) => json_encode($value, JSON_UNESCAPED_UNICODE),
            default => $value,
        };
    }
}
