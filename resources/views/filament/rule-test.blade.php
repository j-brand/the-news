@php /** @var \Illuminate\Support\Collection<int, \App\Models\UserEntry> $matches */ @endphp
<div class="space-y-3 text-sm">
    <p class="text-gray-500 dark:text-gray-400">
        {{ trans_choice(':count of the last :limit articles match.|:count of the last :limit articles match.', $matches->count(), ['count' => $matches->count(), 'limit' => $limit]) }}
    </p>

    @if ($matches->isNotEmpty())
        <ul class="divide-y divide-gray-200 dark:divide-white/10">
            @foreach ($matches->take(100) as $match)
                <li class="py-2">
                    <div class="font-medium">{{ $match->entry->title ?? __('(no title)') }}</div>
                    <div class="text-xs text-gray-500 dark:text-gray-400">
                        {{ $match->entry->feed->displayTitle() }} · {{ $match->published_at->timezone(auth()->user()?->timezone ?? config('app.timezone'))->format('d.m.Y H:i') }}
                    </div>
                </li>
            @endforeach
        </ul>
    @endif
</div>
