<script setup lang="ts">
import { trans, transChoice } from 'laravel-vue-i18n';
import {
    DropdownMenuLabel,
    DropdownMenuRadioGroup,
    DropdownMenuRadioItem,
    DropdownMenuSub,
    DropdownMenuSubContent,
    DropdownMenuSubTrigger,
} from '@/components/ui/dropdown-menu';

/** How long unread articles of a feed or folder stay unread. */
defineProps<{
    /** Hours; 0: never; null: inherited. */
    value: number | null;
    /** What applies without a value of its own. */
    inherited: number | null;
    disabled: boolean;
}>();

const emit = defineEmits<{ change: [hours: number | null] }>();

/** Same choices as the server's App\Support\ExpiryOptions. */
const HOURS = [6, 12, 24, 48, 72, 168];

function label(hours: number | null): string {
    if (!hours) {
        return trans('Never');
    }

    return hours < 24
        ? transChoice(':count hour|:count hours', hours, {
              count: String(hours),
          })
        : transChoice(':count day|:count days', hours / 24, {
              count: String(hours / 24),
          });
}
</script>

<template>
    <DropdownMenuSub>
        <DropdownMenuSubTrigger :disabled="disabled">
            {{ $t('Unread articles expire') }}
        </DropdownMenuSubTrigger>
        <DropdownMenuSubContent class="max-w-60">
            <DropdownMenuLabel
                class="text-xs font-normal text-wrap text-muted-foreground"
            >
                {{
                    $t(
                        'Older ones count as read. Starred and read-later articles stay.',
                    )
                }}
            </DropdownMenuLabel>
            <DropdownMenuRadioGroup
                :model-value="String(value ?? '')"
                @update:model-value="
                    (next) => emit('change', next === '' ? null : Number(next))
                "
            >
                <DropdownMenuRadioItem value="">
                    {{ $t('Default (:value)', { value: label(inherited) }) }}
                </DropdownMenuRadioItem>
                <DropdownMenuRadioItem value="0">
                    {{ $t('Never') }}
                </DropdownMenuRadioItem>
                <DropdownMenuRadioItem
                    v-for="hours in HOURS"
                    :key="hours"
                    :value="String(hours)"
                >
                    {{ label(hours) }}
                </DropdownMenuRadioItem>
            </DropdownMenuRadioGroup>
        </DropdownMenuSubContent>
    </DropdownMenuSub>
</template>
