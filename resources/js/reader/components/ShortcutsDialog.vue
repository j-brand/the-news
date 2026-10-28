<script setup lang="ts">
import {
    Dialog,
    DialogContent,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { SHORTCUTS } from '../lib/shortcuts';
import { useUiStore } from '../stores/ui';

const ui = useUiStore();
</script>

<template>
    <Dialog v-model:open="ui.shortcutsOpen">
        <DialogContent class="max-w-md">
            <DialogHeader>
                <DialogTitle>{{ $t('Keyboard shortcuts') }}</DialogTitle>
            </DialogHeader>
            <dl class="grid grid-cols-[auto_1fr] gap-x-6 gap-y-2 text-sm">
                <template v-for="shortcut in SHORTCUTS" :key="shortcut.keys">
                    <dt>
                        <kbd
                            class="rounded border border-border bg-muted px-1.5 py-0.5 font-mono text-xs"
                        >
                            {{ shortcut.keys }}
                        </kbd>
                    </dt>
                    <dd class="text-muted-foreground">
                        {{ $t(shortcut.description) }}
                    </dd>
                </template>
            </dl>
        </DialogContent>
    </Dialog>
</template>
