<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\User;
use App\Support\ActivityValues;
use App\Support\DateRange;
use App\Support\Listing;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\View\View;

/**
 * Riwayat Perubahan: siapa menambah, mengubah, atau menghapus data apa, kapan,
 * dan dari mana (web, aplikasi Android, atau sistem). Hanya bisa dibaca.
 */
class ActivityLogController extends Controller implements HasMiddleware
{
    public static function middleware(): array
    {
        return [new Middleware('can:activity-logs.view')];
    }

    public function index(Request $request): View
    {
        $subjectType = $this->subjectType($request->string('jenis')->value());
        $subjectId = $request->integer('id') ?: null;

        // Riwayat satu data dibuka dari halamannya: tampilkan semua tanggal.
        $range = $subjectId && ! $request->hasAny(['from', 'to', 'range'])
            ? new DateRange(null, null)
            : DateRange::fromRequest($request);

        $logs = ActivityLog::query()
            ->tap(fn ($query) => DateRange::constrain($query, 'created_at', $range->from, $range->to))
            ->when($subjectType, fn ($query, string $type) => $query->where('subject_type', $type))
            ->when($subjectType && $subjectId, fn ($query) => $query->where('subject_id', $subjectId))
            ->when($request->filled('pengguna'), fn ($query) => $query->where('user_id', $request->integer('pengguna')))
            ->when($request->filled('aksi'), function ($query) use ($request) {
                $event = $request->string('aksi')->value();

                // "Riwayat masuk" = masuk, keluar, dan gagal masuk sekaligus,
                // untuk memeriksa siapa memakai akun apa dan kapan.
                $event === 'akun'
                    ? $query->whereIn('event', [ActivityLog::EVENT_LOGIN, ActivityLog::EVENT_LOGOUT, ActivityLog::EVENT_LOGIN_FAILED])
                    : $query->where('event', $event);
            }, function ($query) {
                // Masuk/keluar biasa terjadi puluhan kali sehari dan menenggelamkan
                // perubahan data; tampil lewat pilihan "Riwayat masuk". Gagal
                // masuk tetap tampil karena itu yang patut dicurigai.
                $query->whereNotIn('event', [ActivityLog::EVENT_LOGIN, ActivityLog::EVENT_LOGOUT]);
            })
            ->when($request->string('search')->trim()->value(), function ($query, string $search) {
                $query->where(function ($query) use ($search) {
                    $query->where('subject_label', 'like', "%{$search}%")
                        ->orWhere('description', 'like', "%{$search}%")
                        ->orWhere('user_name', 'like', "%{$search}%")
                        ->orWhere('ip', 'like', "%{$search}%");
                });
            })
            ->tap(fn ($query) => Listing::sort($query, $request, [
                'time' => 'created_at',
                'user' => 'user_name',
                'event' => 'event',
            ], ['time', 'desc']))
            ->orderByDesc('id')
            ->paginate(Listing::perPage($request))
            ->withQueryString();

        return view('admin.activity-logs.index', [
            'logs' => $logs,
            'values' => new ActivityValues($logs->items()),
            'range' => $range,
            'users' => User::query()->orderBy('name')->get(['id', 'name']),
            'subjects' => collect(ActivityLog::SUBJECTS)
                ->mapWithKeys(fn ($meta, $class) => [class_basename($class) => $meta['label']])
                ->sort(),
            'subjectType' => $subjectType,
            'subjectId' => $subjectId,
            'subjectLabel' => $subjectType && $subjectId
                ? ActivityLog::query()->where('subject_type', $subjectType)->where('subject_id', $subjectId)->latest('id')->value('subject_label')
                : null,
        ]);
    }

    /** Terima nama pendek (Product), bukan nama kelas lengkap, dari alamat. */
    protected function subjectType(?string $short): ?string
    {
        if (blank($short)) {
            return null;
        }

        foreach (array_keys(ActivityLog::SUBJECTS) as $class) {
            if (class_basename($class) === $short) {
                return $class;
            }
        }

        return null;
    }
}
