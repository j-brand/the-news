{{-- Mushroom mark in Ink & Gold, same facets as resources/js/components/AppLogoIcon.vue. --}}
@php
    $dark ??= false;
    $facets = [
        ['96,110 78,101 78,150 96,158', '#F2EEE6', '#E8EDE7'],
        ['96,110 114,101 114,150 96,158', '#D2CCC0', '#B9B1A2'],
        ['20,42 96,80 96,108 4,62', '#1A1813', '#2C2921'],
        ['96,80 172,42 188,62 96,108', '#12110D', '#232118'],
        ['4,62 96,108 96,115 4,69', '#D9A521', '#E8C24E'],
        ['96,108 188,62 188,69 96,115', '#8A6A12', '#D9A521'],
        ['96,26 20,42 96,4', '#57534A', '#938D80'],
        ['96,26 96,4 172,42', '#38342B', '#6F695D'],
        ['96,26 20,42 96,80', '#2C2921', '#57534A'],
        ['96,26 96,80 172,42', '#232118', '#38342B'],
    ];
@endphp
<span style="display: flex; align-items: center; gap: 0.5rem; height: 100%">
    <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 192 162" aria-hidden="true" style="height: 100%; width: auto">
        @foreach ($facets as [$points, $light, $darkFill])
            <polygon points="{{ $points }}" fill="{{ $dark ? $darkFill : $light }}" />
        @endforeach
    </svg>
    <span>the<span style="color: {{ $dark ? '#D9A521' : '#8A6A12' }}">-</span>news</span>
</span>
