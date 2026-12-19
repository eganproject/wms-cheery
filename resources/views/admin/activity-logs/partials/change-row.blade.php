<div class="flex flex-wrap gap-x-1.5">
    <dt class="text-ink-500">{{ $row['label'] }}:</dt>
    <dd class="min-w-0 break-words">
        @if ($row['old'] !== null)
            <span class="text-rose-600 line-through decoration-rose-300">{{ $row['old'] }}</span>
            <span class="text-ink-300">→</span>
        @endif
        <span class="font-medium text-ink-950">{{ $row['new'] }}</span>
    </dd>
</div>
