<script setup lang="ts">
import { computed, ref } from 'vue';

/** Pictures of a point's articles; the next one stands in for one that does not load. */
const props = defineProps<{ urls: string[] }>();

const failed = ref<string[]>([]);
const url = computed(() =>
    props.urls.find((candidate) => !failed.value.includes(candidate)),
);
</script>

<template>
    <img
        v-if="url"
        :key="url"
        :src="url"
        alt=""
        class="aspect-video w-full rounded-lg bg-muted object-cover"
        loading="lazy"
        @error="failed.push(url)"
    />
</template>
