@php($meta = $log->eventMeta())
<tr class="align-top">
    <td class="whitespace-nowrap text-sm">
        <p class="text-ink-950">{{ $log->created_at->translatedFormat('d M Y') }}</p>
        <p class="text-xs text-ink-400">{{ $log->created_at->format('H:i:s') }}</p>
    </td>
    <td class="text-sm">
        <p class="truncate font-medium text-ink-950">{{ $log->user_name ?? 'Sistem' }}</p>
        <p class="truncate text-xs text-ink-400">
            {{ $log->sourceLabel() }}@if ($log->ip) · {{ $log->ip }}@endif
        </p>
    </td>
    <td>
        <x-ui.badge :variant="$meta['variant']" :icon="$meta['icon']">{{ $meta['label'] }}</x-ui.badge>
    </td>
    <td class="text-sm">
        <p class="text-xs text-ink-400">{{ $log->subjectTypeLabel() ?? 'Akun' }}</p>
        @if ($url = $log->subjectUrl())
            <a href="{{ $url }}" class="font-medium text-ink-950 hover:underline">{{ $log->subject_label ?? '—' }}</a>
        @else
            <p class="font-medium text-ink-950">{{ $log->subject_label ?? '—' }}</p>
        @endif
    </td>
    <td class="text-sm">
        @include('admin.activity-logs.partials.changes', ['log' => $log, 'values' => $values])
    </td>
</tr>
