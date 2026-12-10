<script setup lang="ts">
import type { RouteLocationRaw } from 'vue-router';

defineProps<{
    to: RouteLocationRaw;
    label: string;
    count?: number;
    iconUrl?: string | null;
    muted?: boolean;
    /** Show a dot instead of the number when there is something unread. */
    dot?: boolean;
}>();

defineEmits<{ navigate: [] }>();
</script>

<template>
    <RouterLink
        :to="to"
        class="group flex min-h-(--drawer-item-size) items-center gap-3 rounded-md px-3 text-sm transition-colors hover:bg-sidebar-accent/70 max-lg:text-base max-lg:[&>img]:size-5 max-lg:[&>svg]:size-5"
        active-class="bg-sidebar-accent font-semibold text-sidebar-accent-foreground"
        @click="$emit('navigate')"
    >
        <img
            v-if="iconUrl"
            :src="iconUrl"
            alt=""
            class="size-4 shrink-0 rounded-sm"
            loading="lazy"
        />
        <slot v-else name="icon" />
        <span class="min-w-0 flex-1 truncate" :class="{ 'opacity-60': muted }">
            {{ label }}
        </span>
        <slot name="after" />
        <span
            v-if="count && dot"
            class="mr-1 size-1.5 shrink-0 rounded-full bg-primary"
            :aria-label="$t('Unread articles')"
            role="img"
        />
        <span
            v-else-if="count"
            class="shrink-0 text-xs text-muted-foreground tabular-nums group-[.router-link-active]:text-primary max-lg:text-sm"
        >
            {{ count }}
        </span>
    </RouterLink>
</template>
