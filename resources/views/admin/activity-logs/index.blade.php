<x-app-layout title="Riwayat Perubahan">
    <x-ui.page-header title="Riwayat Perubahan" icon="history"
                      subtitle="Siapa menambah, mengubah, atau menghapus data apa, kapan, dan dari mana. Catatan ini tidak bisa diubah atau dihapus.">
    </x-ui.page-header>

    @if ($subjectType && $subjectId)
        <div class="mb-4 flex flex-wrap items-center justify-between gap-2 rounded-2xl border border-sky-100 bg-sky-50 px-4 py-3 text-sm text-sky-800">
            <span>
                Menampilkan riwayat
                <strong>{{ \App\Models\ActivityLog::SUBJECTS[$subjectType]['label'] ?? 'data' }}
                    {{ $subjectLabel ?? '#'.$subjectId }}</strong>
                saja.
            </span>
            <x-ui.button :href="route('admin.activity-logs.index')" variant="secondary" size="sm" icon="close">Lihat semua data</x-ui.button>
        </div>
    @endif

    {{-- Toolbar --}}
    <form method="GET" action="{{ route('admin.activity-logs.index') }}" data-auto-submit
          class="mb-5 flex flex-col gap-3 rounded-2xl border border-ink-100 bg-white p-4">
        @if ($subjectType && $subjectId)
            <input type="hidden" name="jenis" value="{{ request('jenis') }}">
            <input type="hidden" name="id" value="{{ $subjectId }}">
        @endif

        <div class="flex flex-col gap-3 sm:flex-row sm:items-center">
            <div class="relative flex-1">
                <span class="pointer-events-none absolute inset-y-0 left-0 flex w-8 items-center justify-center text-ink-500">
                    <x-icon name="search" class="h-4 w-4" />
                </span>
                <x-text-input type="search" name="search" :value="request('search')"
                              placeholder="Cari SKU, kode dokumen, nama, atau IP..." class="pl-8" />
            </div>

            <div class="grid grid-cols-2 gap-3 sm:flex sm:items-center">
                <x-ui.select name="pengguna" class="sm:w-44">
                    <option value="">Semua pengguna</option>
                    @foreach ($users as $user)
                        <option value="{{ $user->id }}" @selected(request('pengguna') == $user->id)>{{ $user->name }}</option>
                    @endforeach
                </x-ui.select>

                @unless ($subjectType && $subjectId)
                    <x-ui.select name="jenis" class="sm:w-44">
                        <option value="">Semua jenis data</option>
                        @foreach ($subjects as $key => $label)
                            <option value="{{ $key }}" @selected(request('jenis') === $key)>{{ $label }}</option>
                        @endforeach
                    </x-ui.select>
                @endunless

                <x-ui.select name="aksi" class="sm:w-44">
                    <option value="">Semua perubahan</option>
                    @foreach (['created', 'updated', 'deleted', 'permissions', 'bulk', 'login_failed'] as $event)
                        <option value="{{ $event }}" @selected(request('aksi') === $event)>{{ \App\Models\ActivityLog::EVENTS[$event]['label'] }}</option>
                    @endforeach
                    <option value="akun" @selected(request('aksi') === 'akun')>Riwayat masuk & keluar</option>
                </x-ui.select>
            </div>
        </div>

        <div class="flex flex-col gap-3 sm:flex-row sm:items-end sm:justify-between">
            <x-ui.date-filter label="Tanggal kejadian" :range="$range" />

            <div class="flex items-center gap-2">
                <x-ui.button type="submit" variant="secondary" icon="filter" class="flex-1 sm:flex-none">Terapkan</x-ui.button>
                @if (request()->hasAny(['search', 'pengguna', 'jenis', 'aksi', 'from', 'to', 'range']))
                    <x-ui.button :href="route('admin.activity-logs.index')" variant="ghost" size="icon" title="Reset filter">
                        <x-icon name="refresh" class="h-4 w-4" />
                    </x-ui.button>
                @endif
            </div>
        </div>
    </form>

    <div class="overflow-hidden rounded-2xl border border-ink-100 bg-white">
        @if ($logs->isEmpty())
            <x-ui.empty-state :date-filtered="! $range->isAll()" icon="history" title="Belum ada riwayat"
                              description="Perubahan data mulai tercatat sejak fitur ini dipasang." />
        @else
            {{-- Desktop --}}
            <div class="hidden overflow-x-auto md:block">
                <table class="erp-table">
                    <thead>
                        <tr>
                            <th scope="col" class="w-40"><x-ui.sort key="time" first="desc">Waktu</x-ui.sort></th>
                            <th scope="col" class="w-48"><span class="inline-flex items-center gap-1"><x-ui.sort key="user">Pengguna</x-ui.sort> <x-ui.hint text="Akun yang melakukan perubahan, lewat web atau aplikasi Android. Sistem = proses otomatis tanpa orang." /></span></th>
                            <th scope="col" class="w-28"><x-ui.sort key="event">Aksi</x-ui.sort></th>
                            <th scope="col">Data</th>
                            <th scope="col"><span class="inline-flex items-center gap-1">Perubahan <x-ui.hint text="Nilai lama dicoret, nilai baru di sebelahnya. Untuk data baru atau terhapus, yang tampil adalah isi datanya." /></span></th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($logs as $log)
                            @include('admin.activity-logs.partials.row', ['log' => $log, 'values' => $values])
                        @endforeach
                    </tbody>
                </table>
            </div>

            {{-- Mobile --}}
            <div class="divide-y divide-ink-50 md:hidden">
                @foreach ($logs as $log)
                    @php($meta = $log->eventMeta())
                    <div class="space-y-2 p-4">
                        <div class="flex items-start justify-between gap-2">
                            <div class="min-w-0">
                                <p class="truncate text-sm font-semibold text-ink-950">
                                    {{ $log->subjectTypeLabel() ?? 'Akun' }} · {{ $log->subject_label ?? '—' }}
                                </p>
                                <p class="text-xs text-ink-400">
                                    {{ $log->created_at->translatedFormat('d M Y H:i') }} · {{ $log->user_name ?? 'Sistem' }}
                                </p>
                            </div>
                            <x-ui.badge :variant="$meta['variant']" :icon="$meta['icon']">{{ $meta['label'] }}</x-ui.badge>
                        </div>
                        @include('admin.activity-logs.partials.changes', ['log' => $log, 'values' => $values])
                    </div>
                @endforeach
            </div>

            <x-ui.pagination :paginator="$logs" unit="catatan" />
        @endif
    </div>
</x-app-layout>
