<script setup lang="ts">
import { CalendarPlus, Ticket } from '@lucide/vue';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import type { Movie, Screening } from '../api/types';
import { addToCalendar } from '../lib/calendar';
import { timeAt } from '../lib/cinema';
import { useNavigationStore } from '../stores/navigation';

const props = defineProps<{ movie: Movie; screenings: Screening[] }>();

const navigation = useNavigationStore();

/** Assumed when neither the end nor the running time is known. */
const DEFAULT_MINUTES = 120;

function time(screening: Screening): string {
    return timeAt(
        screening.starts_at,
        navigation.cinema?.timezone ?? 'Europe/Berlin',
    );
}

/** "OmU", "3D OV"; plain 2D goes without saying. */
function label(screening: Screening): string {
    return [
        screening.format !== '2D' ? screening.format : null,
        screening.version,
    ]
        .filter(Boolean)
        .join(' ');
}

function saveToCalendar(screening: Screening): void {
    const minutes = props.movie.runtime_min ?? DEFAULT_MINUTES;
    const version = label(screening);

    addToCalendar({
        uid: `screening-${screening.id}`,
        title: version
            ? `${props.movie.title} (${version})`
            : props.movie.title,
        start: screening.starts_at,
        end:
            screening.ends_at ??
            new Date(
                new Date(screening.starts_at).getTime() + minutes * 60_000,
            ).toISOString(),
        location: navigation.cinema?.name,
        url: props.movie.cinema_url,
    });
}
</script>

<template>
    <div class="relative flex w-fit flex-wrap gap-1.5">
        <DropdownMenu v-for="screening in screenings" :key="screening.id">
            <DropdownMenuTrigger
                class="flex min-h-10 items-center gap-1.5 rounded-md border border-border bg-background px-3 text-sm font-medium tabular-nums hover:bg-muted lg:min-h-8 lg:px-2.5"
            >
                {{ time(screening) }}
                <span
                    v-if="label(screening)"
                    class="text-xs font-normal text-muted-foreground"
                >
                    {{ label(screening) }}
                </span>
            </DropdownMenuTrigger>
            <DropdownMenuContent align="start" class="w-52">
                <DropdownMenuItem
                    v-if="screening.ticket_url ?? movie.cinema_url"
                    as-child
                    class="max-lg:min-h-11"
                >
                    <a
                        :href="(screening.ticket_url ?? movie.cinema_url)!"
                        target="_blank"
                        rel="noopener noreferrer"
                    >
                        <Ticket />
                        {{ $t('Tickets') }}
                    </a>
                </DropdownMenuItem>
                <DropdownMenuItem
                    class="max-lg:min-h-11"
                    @select="saveToCalendar(screening)"
                >
                    <CalendarPlus />
                    {{ $t('Add to calendar') }}
                </DropdownMenuItem>
            </DropdownMenuContent>
        </DropdownMenu>
    </div>
</template>
