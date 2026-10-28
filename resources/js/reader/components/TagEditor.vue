<script setup lang="ts">
import { Plus, X } from '@lucide/vue';
import { computed, ref } from 'vue';
import type { Entry } from '../api/types';
import { useEntriesStore } from '../stores/entries';
import { useNavigationStore } from '../stores/navigation';

/** Tags of one article: remove with ×, add by name (existing ones are suggested). */
const props = defineProps<{ entry: Entry }>();

const entries = useEntriesStore();
const navigation = useNavigationStore();

const adding = ref(false);
const name = ref('');
const field = ref<HTMLInputElement | null>(null);

const assigned = computed(() =>
    props.entry.tag_ids.map((id) => ({
        id,
        name: navigation.tagName(id) ?? '…',
        color: navigation.tags.find((t) => t.id === id)?.color ?? null,
    })),
);
const suggestions = computed(() =>
    navigation.tags.filter((t) => !props.entry.tag_ids.includes(t.id)),
);

async function open(): Promise<void> {
    adding.value = true;
    await new Promise((resolve) => requestAnimationFrame(resolve));
    field.value?.focus();
}

async function add(): Promise<void> {
    if (name.value.trim()) {
        await entries.addTag(props.entry, name.value);
    }

    name.value = '';
    adding.value = false;
}
</script>

<template>
    <div class="mt-3 flex flex-wrap items-center gap-1.5 text-xs">
        <span
            v-for="tag in assigned"
            :key="tag.id"
            class="inline-flex items-center gap-1 rounded-full border border-border px-2 py-0.5"
            :style="tag.color ? { borderColor: tag.color } : undefined"
        >
            {{ tag.name }}
            <button
                type="button"
                class="text-muted-foreground hover:text-foreground"
                :aria-label="$t('Remove tag')"
                @click="entries.removeTag(entry, tag.id)"
            >
                <X class="size-3" />
            </button>
        </span>

        <form v-if="adding" class="inline-flex" @submit.prevent="add">
            <input
                ref="field"
                v-model="name"
                list="reader-tag-suggestions"
                maxlength="50"
                class="h-6 w-32 rounded-full border border-input bg-transparent px-2 outline-none focus-visible:ring-2 focus-visible:ring-ring/50"
                :placeholder="$t('Tag')"
                :aria-label="$t('Add tag')"
                @blur="add"
                @keydown.escape="adding = false"
            />
            <datalist id="reader-tag-suggestions">
                <option
                    v-for="tag in suggestions"
                    :key="tag.id"
                    :value="tag.name"
                />
            </datalist>
        </form>
        <button
            v-else
            type="button"
            class="inline-flex items-center gap-1 rounded-full px-2 py-0.5 text-muted-foreground hover:bg-accent hover:text-foreground"
            @click="open"
        >
            <Plus class="size-3" />
            {{ $t('Add tag') }}
        </button>
    </div>
</template>
