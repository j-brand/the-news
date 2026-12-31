@php /** @var list<array{color: string, heading: string, description: string|null, url: string|null}> $notices */ @endphp
<x-filament-widgets::widget>
    <div style="display: grid; gap: 0.75rem">
        @forelse ($notices as $notice)
            <x-filament::callout
                :color="$notice['color']"
                :icon="$notice['color'] === 'info' ? 'heroicon-o-information-circle' : 'heroicon-o-exclamation-triangle'"
                :heading="$notice['heading']"
                :description="$notice['description']"
            >
                @if ($notice['url'])
                    <x-slot name="footer">
                        <x-filament::button tag="a" :href="$notice['url']" color="gray" size="sm">
                            {{ __('Show') }}
                        </x-filament::button>
                    </x-slot>
                @endif
            </x-filament::callout>
        @empty
            <x-filament::callout
                color="success"
                icon="heroicon-o-check-circle"
                :heading="__('Everything is fine')"
                :description="__('Nothing needs your attention.')"
            />
        @endforelse
    </div>
</x-filament-widgets::widget>
