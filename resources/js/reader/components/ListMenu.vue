<script setup lang="ts">
import { CheckCheck, EllipsisVertical } from '@lucide/vue';
import { trans } from 'laravel-vue-i18n';
import { Button } from '@/components/ui/button';
import {
    DropdownMenu,
    DropdownMenuCheckboxItem,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuLabel,
    DropdownMenuRadioGroup,
    DropdownMenuRadioItem,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { useEntriesStore } from '../stores/entries';
import { useUiStore } from '../stores/ui';

defineProps<{ canShowRead: boolean }>();

const entries = useEntriesStore();
const ui = useUiStore();

function markAll(): void {
    if (window.confirm(trans('Mark all articles in this list as read?'))) {
        void entries.markAllRead();
    }
}
</script>

<template>
    <Button
        variant="ghost"
        size="icon"
        :aria-label="$t('Mark all as read')"
        @click="markAll"
    >
        <CheckCheck />
    </Button>
    <DropdownMenu>
        <DropdownMenuTrigger as-child>
            <Button
                variant="ghost"
                size="icon"
                :aria-label="$t('List options')"
            >
                <EllipsisVertical />
            </Button>
        </DropdownMenuTrigger>
        <DropdownMenuContent align="end" class="w-60">
            <DropdownMenuItem @select="markAll">
                {{ $t('Mark all as read') }}
            </DropdownMenuItem>
            <DropdownMenuItem @select="entries.markAllRead(1)">
                {{ $t('Older than one day') }}
            </DropdownMenuItem>
            <DropdownMenuItem @select="entries.markAllRead(7)">
                {{ $t('Older than one week') }}
            </DropdownMenuItem>
            <DropdownMenuItem @select="entries.markAllRead(14)">
                {{ $t('Older than two weeks') }}
            </DropdownMenuItem>
            <DropdownMenuSeparator />
            <DropdownMenuCheckboxItem v-if="canShowRead" v-model="ui.showRead">
                {{ $t('Show read articles') }}
            </DropdownMenuCheckboxItem>
            <DropdownMenuCheckboxItem
                :model-value="ui.order === 'oldest'"
                @update:model-value="
                    (checked: boolean) =>
                        (ui.order = checked ? 'oldest' : 'newest')
                "
            >
                {{ $t('Oldest first') }}
            </DropdownMenuCheckboxItem>
            <DropdownMenuSeparator />
            <DropdownMenuLabel class="text-xs text-muted-foreground">
                {{ $t('Default view') }}
            </DropdownMenuLabel>
            <DropdownMenuRadioGroup v-model="ui.viewMode">
                <DropdownMenuRadioItem value="list">
                    {{ $t('Compact list') }}
                </DropdownMenuRadioItem>
                <DropdownMenuRadioItem value="magazine">
                    {{ $t('Magazine') }}
                </DropdownMenuRadioItem>
                <DropdownMenuRadioItem value="cards">
                    {{ $t('Cards') }}
                </DropdownMenuRadioItem>
            </DropdownMenuRadioGroup>
        </DropdownMenuContent>
    </DropdownMenu>
</template>
