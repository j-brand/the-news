<script setup lang="ts">
/**
 * Mushroom mark in Ink & Gold. `auto` follows the color scheme; `light` and
 * `dark` pin the variant for surfaces with a fixed background.
 */
const { variant = 'auto' } = defineProps<{
    variant?: 'auto' | 'light' | 'dark';
}>();

/** Facets with their fill on light and on dark backgrounds. */
const facets = [
    {
        points: '96,110 78,101 78,150 96,158',
        light: '#F2EEE6',
        dark: '#E8EDE7',
    },
    {
        points: '96,110 114,101 114,150 96,158',
        light: '#D2CCC0',
        dark: '#B9B1A2',
    },
    { points: '20,42 96,80 96,108 4,62', light: '#1A1813', dark: '#2C2921' },
    { points: '96,80 172,42 188,62 96,108', light: '#12110D', dark: '#232118' },
    { points: '4,62 96,108 96,115 4,69', light: '#D9A521', dark: '#E8C24E' },
    {
        points: '96,108 188,62 188,69 96,115',
        light: '#8A6A12',
        dark: '#D9A521',
    },
    { points: '96,26 20,42 96,4', light: '#57534A', dark: '#938D80' },
    { points: '96,26 96,4 172,42', light: '#38342B', dark: '#6F695D' },
    { points: '96,26 20,42 96,80', light: '#2C2921', dark: '#57534A' },
    { points: '96,26 96,80 172,42', light: '#232118', dark: '#38342B' },
];
</script>

<template>
    <svg
        xmlns="http://www.w3.org/2000/svg"
        viewBox="0 0 192 162"
        aria-hidden="true"
        :class="['app-logo-mark', `app-logo-mark-${variant}`]"
    >
        <polygon
            v-for="facet in facets"
            :key="facet.points"
            :points="facet.points"
            :style="{ '--light': facet.light, '--dark': facet.dark }"
        />
    </svg>
</template>

<style>
/* Not scoped: the dark variant hangs off the .dark class on <html>. */
.app-logo-mark polygon {
    fill: var(--light);
}

.app-logo-mark-dark polygon,
.dark .app-logo-mark-auto polygon {
    fill: var(--dark);
}
</style>
