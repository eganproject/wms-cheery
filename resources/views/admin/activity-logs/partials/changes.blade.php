@php($rows = $values->rows($log))
@if ($log->description)
    <p class="text-sm text-ink-700">{{ $log->description }}</p>
@endif
@if ($rows->isNotEmpty())
    {{-- Data baru/terhapus bisa berisi belasan kolom: lima pertama terbuka,
         sisanya dilipat supaya tabelnya tetap enak dibaca. --}}
    <dl class="space-y-0.5 text-xs">
        @foreach ($rows->take(5) as $row)
            @include('admin.activity-logs.partials.change-row', ['row' => $row])
        @endforeach
    </dl>
    @if ($rows->count() > 5)
        <details class="mt-1 text-xs">
            <summary class="cursor-pointer text-ink-500 hover:text-ink-950">{{ $rows->count() - 5 }} kolom lainnya</summary>
            <dl class="mt-1 space-y-0.5">
                @foreach ($rows->slice(5) as $row)
                    @include('admin.activity-logs.partials.change-row', ['row' => $row])
                @endforeach
            </dl>
        </details>
    @endif
@elseif (! $log->description)
    <span class="text-xs text-ink-300">—</span>
@endif
