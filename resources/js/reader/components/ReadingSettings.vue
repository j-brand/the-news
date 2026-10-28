<script setup lang="ts">
import { Type } from '@lucide/vue';
import { Button } from '@/components/ui/button';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuLabel,
    DropdownMenuRadioGroup,
    DropdownMenuRadioItem,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { useUiStore } from '../stores/ui';

/** "Aa" menu in the article header: typography for this device. */
const ui = useUiStore();
</script>

<template>
    <DropdownMenu>
        <DropdownMenuTrigger as-child>
            <Button variant="ghost" size="icon" :aria-label="$t('Display')">
                <Type />
            </Button>
        </DropdownMenuTrigger>
        <DropdownMenuContent align="end" class="w-56">
            <DropdownMenuLabel class="text-xs text-muted-foreground">
                {{ $t('Text size') }}
            </DropdownMenuLabel>
            <DropdownMenuRadioGroup v-model="ui.reading.size">
                <DropdownMenuRadioItem value="s">{{
                    $t('Small')
                }}</DropdownMenuRadioItem>
                <DropdownMenuRadioItem value="m">{{
                    $t('Normal')
                }}</DropdownMenuRadioItem>
                <DropdownMenuRadioItem value="l">{{
                    $t('Large')
                }}</DropdownMenuRadioItem>
                <DropdownMenuRadioItem value="xl">{{
                    $t('Very large')
                }}</DropdownMenuRadioItem>
            </DropdownMenuRadioGroup>
            <DropdownMenuSeparator />
            <DropdownMenuLabel class="text-xs text-muted-foreground">
                {{ $t('Font') }}
            </DropdownMenuLabel>
            <DropdownMenuRadioGroup v-model="ui.reading.font">
                <DropdownMenuRadioItem value="sans">{{
                    $t('Sans serif')
                }}</DropdownMenuRadioItem>
                <DropdownMenuRadioItem value="serif">{{
                    $t('Serif')
                }}</DropdownMenuRadioItem>
            </DropdownMenuRadioGroup>
            <DropdownMenuSeparator />
            <DropdownMenuLabel class="text-xs text-muted-foreground">
                {{ $t('Line width') }}
            </DropdownMenuLabel>
            <DropdownMenuRadioGroup v-model="ui.reading.width">
                <DropdownMenuRadioItem value="narrow">{{
                    $t('Narrow')
                }}</DropdownMenuRadioItem>
                <DropdownMenuRadioItem value="normal">{{
                    $t('Normal')
                }}</DropdownMenuRadioItem>
                <DropdownMenuRadioItem value="wide">{{
                    $t('Wide')
                }}</DropdownMenuRadioItem>
            </DropdownMenuRadioGroup>
            <DropdownMenuSeparator />
            <DropdownMenuLabel class="text-xs text-muted-foreground">
                {{ $t('Colors') }}
            </DropdownMenuLabel>
            <DropdownMenuRadioGroup v-model="ui.reading.theme">
                <DropdownMenuRadioItem value="default">{{
                    $t('Default')
                }}</DropdownMenuRadioItem>
                <DropdownMenuRadioItem value="sepia">{{
                    $t('Sepia')
                }}</DropdownMenuRadioItem>
            </DropdownMenuRadioGroup>
        </DropdownMenuContent>
    </DropdownMenu>
</template>
