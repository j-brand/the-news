<script setup lang="ts">
import { Clapperboard } from '@lucide/vue';

defineProps<{ url: string | null }>();
</script>

<template>
    <img
        v-if="url"
        :src="url"
        alt=""
        class="aspect-[2/3] shrink-0 rounded-md bg-muted object-cover"
        loading="lazy"
    />
    <div
        v-else
        class="flex aspect-[2/3] shrink-0 items-center justify-center rounded-md bg-muted text-muted-foreground/50"
        aria-hidden="true"
    >
        <Clapperboard class="size-1/3" />
    </div>
</template>
