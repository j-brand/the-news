@php
    /** @var array{title: string|null, items: list<array{title: string|null, url: string|null, date: string|null, image: string|null}>, error: string|null}|null $preview */
    $preview = $getState();
@endphp
<div class="text-sm">
    @if ($preview === null)
        <p class="text-gray-500 dark:text-gray-400">{{ __('Enter the selectors and load the preview.') }}</p>
    @elseif ($preview['error'] !== null)
        <p class="text-danger-600 dark:text-danger-400">{{ $preview['error'] }}</p>
    @elseif ($preview['items'] === [])
        <p class="text-warning-600 dark:text-warning-400">{{ __('The item selector matches nothing on this page.') }}</p>
    @else
        <ul class="divide-y divide-gray-200 dark:divide-white/10">
            @foreach ($preview['items'] as $item)
                <li class="py-2">
                    <div class="font-medium">{{ $item['title'] ?? __('(no title)') }}</div>
                    <div class="text-xs break-all text-gray-500 dark:text-gray-400">
                        {{ $item['url'] ?? __('no link') }}@if ($item['date']) · {{ $item['date'] }}@endif @if ($item['image']) · {{ __('image') }}@endif
                    </div>
                </li>
            @endforeach
        </ul>
    @endif
</div>
