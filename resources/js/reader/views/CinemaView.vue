<script setup lang="ts">
import { CloudOff, Menu, RotateCw } from '@lucide/vue';
import { useNow, useTitle } from '@vueuse/core';
import { trans } from 'laravel-vue-i18n';
import { computed, nextTick, ref, useTemplateRef, watch } from 'vue';
import { useRoute } from 'vue-router';
import { Button } from '@/components/ui/button';
import { Skeleton } from '@/components/ui/skeleton';
import MovieRow from '../components/MovieRow.vue';
import SplitLayout from '../components/SplitLayout.vue';
import TmdbLogo from '../components/TmdbLogo.vue';
import {
    cinemaWeekStart,
    dayAt,
    formatDay,
    programDays,
    relativeDay,
    releaseGroups,
    watchedGroups,
} from '../lib/cinema';
import { formatRelative } from '../lib/time';
import { useCinemaStore } from '../stores/cinema';
import { useNavigationStore } from '../stores/navigation';
import { useSyncStore } from '../stores/sync';
import { useUiStore } from '../stores/ui';

type Tab = 'releases' | 'program' | 'watched';

const route = useRoute();
const cinema = useCinemaStore();
const navigation = useNavigationStore();
const sync = useSyncStore();
const ui = useUiStore();
/** Screenings disappear while the page is open. */
const now = useNow({ interval: 60_000 });

const tab = computed<Tab>(() => (route.params.tab as Tab) || 'releases');
const name = computed(() => navigation.cinema?.name ?? '');
const timeZone = computed(() => navigation.cinema?.timezone ?? 'Europe/Berlin');
const today = computed(() => dayAt(now.value, timeZone.value));
const tabs = computed<{ tab: Tab; label: string }[]>(() => [
    { tab: 'releases', label: trans('Releases') },
    { tab: 'program', label: name.value },
    { tab: 'watched', label: trans('My list') },
]);

const groups = computed(() =>
    tab.value === 'watched'
        ? watchedGroups(cinema.movies)
        : releaseGroups(cinema.movies, {
              today: today.value,
              cinemaOnly: ui.cinemaOnly,
          }),
);

const days = computed(() =>
    programDays(cinema.movies, now.value, timeZone.value),
);
const chosenDay = ref<string | null>(null);
/** The chosen day, or the first one with screenings once that is over. */
const day = computed(
    () =>
        days.value.find(({ date }) => date === chosenDay.value) ??
        days.value[0],
);

const isEmpty = computed(() =>
    tab.value === 'program'
        ? days.value.length === 0
        : groups.value.length === 0,
);
const emptyText = computed(
    () =>
        ({
            releases: trans('No releases found.'),
            program: trans('No showtimes at the moment.'),
            watched: trans(
                'Tap the bookmark of a film to put it here. You get a push notification when it starts and when there are showtimes.',
            ),
        })[tab.value],
);

useTitle(() => `${trans('Cinema')} – The News`);

const scroller = useTemplateRef<HTMLElement>('scroller');

/** Releases open at the current cinema week; the weeks before are above it. */
async function scrollToStart(): Promise<void> {
    await nextTick();
    const start = cinemaWeekStart(today.value);
    const current =
        tab.value === 'releases'
            ? groups.value.find(({ date }) => date >= start)
            : undefined;
    const heading = current
        ? scroller.value?.querySelector<HTMLElement>(
              `[data-date="${current.date}"]`,
          )
        : null;

    scroller.value?.scrollTo({ top: heading?.offsetTop ?? 0 });
}

watch([tab, () => cinema.loaded], () => void scrollToStart(), {
    immediate: true,
    flush: 'post',
});

function toggleCinemaOnly(): void {
    ui.cinemaOnly = !ui.cinemaOnly;
    void scrollToStart();
}
</script>

<template>
    <SplitLayout :placeholder="$t('Select a film')">
        <template #header>
            <Button
                variant="ghost"
                size="icon"
                class="lg:hidden"
                :aria-label="$t('Open menu')"
                @click="ui.drawerOpen = true"
            >
                <Menu />
            </Button>
            <h1 class="min-w-0 flex-1 truncate px-2 font-semibold">
                {{ $t('Cinema') }}
            </h1>
            <CloudOff
                v-if="!sync.online"
                class="size-4 text-muted-foreground"
                :aria-label="$t('Offline')"
            />
            <Button
                v-else
                variant="ghost"
                size="icon"
                :aria-label="$t('Refresh')"
                @click="sync.sync()"
            >
                <RotateCw :class="{ 'animate-spin': sync.running }" />
            </Button>
        </template>

        <nav class="flex shrink-0 border-b border-border px-2">
            <RouterLink
                v-for="item in tabs"
                :key="item.tab"
                :to="{ name: 'cinema', params: { tab: item.tab } }"
                replace
                class="min-w-0 flex-1 truncate border-b-2 px-2 py-3 text-center text-sm"
                :class="
                    item.tab === tab
                        ? 'border-primary font-semibold text-foreground'
                        : 'border-transparent text-muted-foreground hover:text-foreground'
                "
                :aria-current="item.tab === tab ? 'page' : undefined"
            >
                {{ item.label }}
            </RouterLink>
        </nav>

        <div
            v-if="tab === 'program' && days.length > 0"
            class="flex shrink-0 gap-1.5 overflow-x-auto border-b border-border px-4 py-2"
        >
            <button
                v-for="{ date } in days"
                :key="date"
                type="button"
                class="min-h-10 shrink-0 rounded-full border px-3.5 text-sm whitespace-nowrap lg:min-h-8"
                :class="
                    date === day?.date
                        ? 'border-primary bg-primary text-primary-foreground'
                        : 'border-border'
                "
                :aria-pressed="date === day?.date"
                @click="chosenDay = date"
            >
                {{ date === today ? $t('Today') : formatDay(date) }}
            </button>
        </div>
        <div
            v-else-if="tab === 'releases'"
            class="flex shrink-0 border-b border-border px-4 py-2"
        >
            <button
                type="button"
                class="min-h-10 rounded-full border px-3.5 text-sm lg:min-h-8"
                :class="
                    ui.cinemaOnly
                        ? 'border-primary bg-primary text-primary-foreground'
                        : 'border-border'
                "
                :aria-pressed="ui.cinemaOnly"
                @click="toggleCinemaOnly"
            >
                {{ $t('Only :cinema', { cinema: name }) }}
            </button>
        </div>

        <!-- Positioned: the headings' offsets count from here. -->
        <div ref="scroller" class="relative min-h-0 flex-1 overflow-y-auto">
            <div v-if="!cinema.loaded && !cinema.failed" class="space-y-4 p-4">
                <Skeleton v-for="n in 6" :key="n" class="h-20 w-full" />
            </div>
            <p
                v-else-if="isEmpty"
                class="px-6 py-12 text-center text-sm text-muted-foreground"
            >
                {{
                    cinema.loaded
                        ? emptyText
                        : $t('The films could not be loaded. Are you online?')
                }}
            </p>
            <template v-else-if="tab === 'program'">
                <MovieRow
                    v-for="{ movie, screenings } in day?.films"
                    :key="movie.id"
                    :movie="movie"
                    :screenings="screenings"
                    :now="now"
                />
            </template>
            <template v-else>
                <section
                    v-for="group in groups"
                    :key="group.date"
                    :data-date="group.date"
                >
                    <h2
                        class="sticky top-0 z-10 flex items-baseline gap-2 border-b border-border bg-muted px-4 py-1.5 text-sm font-semibold"
                    >
                        <template v-if="group.date">
                            {{ formatDay(group.date) }}
                            <span
                                class="text-xs font-normal text-muted-foreground"
                            >
                                {{ relativeDay(group.date, today) }}
                            </span>
                        </template>
                        <template v-else>
                            {{ $t('Without a start date') }}
                        </template>
                    </h2>
                    <MovieRow
                        v-for="movie in group.movies"
                        :key="movie.id"
                        :movie="movie"
                        :now="now"
                    />
                </section>
            </template>

            <p
                v-if="cinema.loaded"
                class="px-4 py-6 text-center text-xs text-muted-foreground"
            >
                <template v-if="navigation.cinema?.updated_at">
                    {{
                        $t('Programme as of :time', {
                            time: formatRelative(
                                navigation.cinema.updated_at,
                                now,
                            ),
                        })
                    }}<br />
                </template>
                {{ $t('Sources') }}: {{ name }}, Wikidata, KinoCheck
                <!-- Wording and logo are prescribed by TMDB. -->
                <span
                    v-if="navigation.cinema?.tmdb"
                    class="mt-3 flex flex-col items-center gap-1.5"
                >
                    <TmdbLogo class="h-2.5" />
                    <span lang="en">
                        This product uses the TMDB API but is not endorsed or
                        certified by TMDB.
                    </span>
                </span>
            </p>
        </div>
    </SplitLayout>
</template>
