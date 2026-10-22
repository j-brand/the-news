@php /** @var \App\Models\Feed $feed */ @endphp
<div class="space-y-4 text-sm">
    <dl class="grid grid-cols-2 gap-x-4 gap-y-1">
        <dt class="text-gray-500 dark:text-gray-400">{{ __('Feed address') }}</dt>
        <dd class="break-all">{{ $feed->url }}</dd>
        <dt class="text-gray-500 dark:text-gray-400">{{ __('Next check') }}</dt>
        <dd>{{ $feed->next_check_at?->timezone(auth()->user()->timezone)->format('d.m.Y H:i') ?? '–' }}</dd>
        <dt class="text-gray-500 dark:text-gray-400">{{ __('Interval') }}</dt>
        <dd>{{ $feed->check_interval_min }} min</dd>
        @if ($feed->last_error)
            <dt class="text-gray-500 dark:text-gray-400">{{ __('Last error') }}</dt>
            <dd class="text-danger-600 dark:text-danger-400 break-all">{{ $feed->last_error }}</dd>
        @endif
    </dl>

    <table class="w-full text-left">
        <thead class="text-gray-500 dark:text-gray-400">
            <tr>
                <th class="py-1 pr-2 font-medium">{{ __('Time') }}</th>
                <th class="py-1 pr-2 font-medium">{{ __('Result') }}</th>
                <th class="py-1 pr-2 font-medium">HTTP</th>
                <th class="py-1 pr-2 font-medium">{{ __('New') }}</th>
                <th class="py-1 font-medium">ms</th>
            </tr>
        </thead>
        <tbody class="divide-y divide-gray-100 dark:divide-white/5">
            @forelse ($logs as $log)
                <tr title="{{ $log->error }}">
                    <td class="py-1 pr-2 whitespace-nowrap">{{ $log->started_at->timezone(auth()->user()->timezone)->format('d.m. H:i') }}</td>
                    <td class="py-1 pr-2">{{ $log->result->value }}</td>
                    <td class="py-1 pr-2">{{ $log->http_status ?? '–' }}</td>
                    <td class="py-1 pr-2">{{ $log->new_entries }}</td>
                    <td class="py-1">{{ $log->duration_ms }}</td>
                </tr>
            @empty
                <tr><td colspan="5" class="py-2 text-gray-500">{{ __('Not fetched yet.') }}</td></tr>
            @endforelse
        </tbody>
    </table>
</div>
