<script setup lang="ts">
import {
    ArrowLeft,
    Bookmark,
    CalendarPlus,
    ExternalLink,
    Play,
    X,
} from '@lucide/vue';
import { useNow } from '@vueuse/core';
import { trans } from 'laravel-vue-i18n';
import { computed, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { Button } from '@/components/ui/button';
import { Skeleton } from '@/components/ui/skeleton';
import MoviePoster from '../components/MoviePoster.vue';
import ScreeningTimes from '../components/ScreeningTimes.vue';
import { addToCalendar } from '../lib/calendar';
import { dayAt, formatDay, programDays, relativeDay } from '../lib/cinema';
import { listRouteName } from '../router';
import { useCinemaStore } from '../stores/cinema';
import { useNavigationStore } from '../stores/navigation';
import { useSyncStore } from '../stores/sync';

const route = useRoute();
const router = useRouter();
const cinema = useCinemaStore();
const navigation = useNavigationStore();
const sync = useSyncStore();
const now = useNow({ interval: 60_000 });

const movie = computed(() => cinema.find(Number(route.params.movieId)));
const name = computed(() => navigation.cinema?.name ?? '');
const timeZone = computed(() => navigation.cinema?.timezone ?? 'Europe/Berlin');
const today = computed(() => dayAt(now.value, timeZone.value));
const days = computed(() =>
    movie.value ? programDays([movie.value], now.value, timeZone.value) : [],
);
const facts = computed(() =>
    [
        movie.value?.runtime_min &&
            trans(':count min', { count: String(movie.value.runtime_min) }),
        movie.value && movie.value.fsk !== null && `FSK ${movie.value.fsk}`,
    ]
        .filter(Boolean)
        .join(' · '),
);

/** YouTube is only asked for once a trailer is wanted. */
const trailer = ref<string | null>(null);
/** Opened from a push message, the film may be newer than the last sync. */
const looking = ref(false);

watch(
    () => route.params.movieId,
    async (id) => {
        trailer.value = null;

        if (id === undefined || movie.value) {
            return;
        }

        looking.value = true;
        await sync.sync();
        await cinema.refresh();
        looking.value = false;
    },
    { immediate: true },
);

function releaseToCalendar(): void {
    if (movie.value?.starts_on) {
        addToCalendar({
            uid: `movie-${movie.value.id}`,
            title: trans('In cinemas: :title', { title: movie.value.title }),
            day: movie.value.starts_on,
            url: movie.value.cinema_url,
        });
    }
}

function close(): void {
    if (window.history.state?.back) {
        router.back();

        return;
    }

    const { movieId: _movieId, ...params } = route.params;
    void router.replace({ name: listRouteName(route), params });
}
</script>

<template>
    <div class="flex h-full min-h-0 flex-col">
        <header
            class="reader-toolbar flex h-14 shrink-0 items-center gap-1 border-b border-border px-2"
        >
            <Button
                variant="ghost"
                size="icon"
                class="lg:hidden"
                :aria-label="$t('Back')"
                @click="close"
            >
                <ArrowLeft />
            </Button>
            <div class="flex-1" />
            <Button
                v-if="movie"
                variant="ghost"
                size="icon"
                :aria-label="$t('Put on my list')"
                :aria-pressed="movie.is_watched"
                @click="cinema.toggleWatched(movie)"
            >
                <Bookmark
                    :class="{ 'fill-primary text-primary': movie.is_watched }"
                />
            </Button>
            <Button
                v-if="movie?.cinema_url"
                variant="ghost"
                size="icon"
                as-child
                :aria-label="$t('Page at :cinema', { cinema: name })"
            >
                <a
                    :href="movie.cinema_url"
                    target="_blank"
                    rel="noopener noreferrer"
                >
                    <ExternalLink />
                </a>
            </Button>
            <Button
                variant="ghost"
                size="icon"
                class="hidden lg:inline-flex"
                :aria-label="$t('Close')"
                @click="close"
            >
                <X />
            </Button>
        </header>

        <div class="min-h-0 flex-1 overflow-y-auto">
            <article
                v-if="movie"
                class="mx-auto flex max-w-2xl flex-col gap-6 px-4 py-6 lg:px-8"
            >
                <div class="flex gap-4">
                    <MoviePoster
                        :url="movie.poster_url"
                        class="w-28 self-start"
                    />
                    <div class="min-w-0 flex-1">
                        <h1 class="text-xl leading-tight font-bold">
                            {{ movie.title }}
                        </h1>
                        <p
                            v-if="
                                movie.original_title &&
                                movie.original_title !== movie.title
                            "
                            class="mt-0.5 text-sm text-muted-foreground"
                        >
                            {{ movie.original_title }}
                        </p>
                        <p v-if="facts" class="mt-2 text-sm">{{ facts }}</p>
                        <p v-if="movie.starts_on" class="mt-1 text-sm">
                            {{ formatDay(movie.starts_on) }}
                            <span class="text-muted-foreground">
                                · {{ relativeDay(movie.starts_on, today) }}
                            </span>
                        </p>
                        <p
                            v-if="
                                movie.release_date &&
                                movie.release_date !== movie.starts_on
                            "
                            class="text-sm text-muted-foreground"
                        >
                            {{
                                $t('In Germany from :date', {
                                    date: formatDay(movie.release_date),
                                })
                            }}
                        </p>
                        <p
                            v-if="movie.cinema_from"
                            class="text-sm text-primary"
                        >
                            {{
                                $t(':cinema from :date', {
                                    cinema: name,
                                    date: formatDay(movie.cinema_from),
                                })
                            }}
                        </p>
                    </div>
                </div>

                <div
                    v-if="
                        movie.trailers.length > 0 ||
                        (movie.starts_on !== null && movie.starts_on > today)
                    "
                    class="flex flex-wrap gap-2"
                >
                    <Button
                        v-for="(id, i) in movie.trailers"
                        :key="id"
                        :variant="i === 0 ? 'default' : 'outline'"
                        class="max-lg:h-11"
                        :disabled="!sync.online"
                        :aria-pressed="trailer === id"
                        @click="trailer = trailer === id ? null : id"
                    >
                        <Play />
                        {{
                            i === 0
                                ? $t('Trailer')
                                : $t('Trailer :number', {
                                      number: String(i + 1),
                                  })
                        }}
                    </Button>
                    <Button
                        v-if="
                            movie.starts_on !== null && movie.starts_on > today
                        "
                        variant="outline"
                        class="max-lg:h-11"
                        @click="releaseToCalendar"
                    >
                        <CalendarPlus />
                        {{ $t('Release to calendar') }}
                    </Button>
                </div>
                <iframe
                    v-if="trailer"
                    :key="trailer"
                    :src="`https://www.youtube-nocookie.com/embed/${encodeURIComponent(trailer)}?autoplay=1`"
                    :title="$t('Trailer')"
                    class="aspect-video w-full rounded-lg bg-black"
                    allow="
                        autoplay;
                        encrypted-media;
                        fullscreen;
                        picture-in-picture;
                    "
                    referrerpolicy="strict-origin-when-cross-origin"
                />

                <!-- Foreign text: never as HTML. -->
                <p
                    v-if="movie.summary"
                    class="leading-relaxed whitespace-pre-line"
                >
                    {{ movie.summary }}
                </p>

                <dl
                    v-if="movie.directors.length > 0 || movie.cast.length > 0"
                    class="flex flex-col gap-3 text-sm"
                >
                    <div v-if="movie.directors.length > 0">
                        <dt class="text-muted-foreground">
                            {{ $t('Directed by') }}
                        </dt>
                        <dd>{{ movie.directors.join(', ') }}</dd>
                    </div>
                    <div v-if="movie.cast.length > 0">
                        <dt class="text-muted-foreground">{{ $t('Cast') }}</dt>
                        <dd>{{ movie.cast.join(', ') }}</dd>
                    </div>
                </dl>

                <section v-if="days.length > 0" class="flex flex-col gap-4">
                    <h2 class="font-semibold">
                        {{ $t('Showtimes at :cinema', { cinema: name }) }}
                    </h2>
                    <div v-for="day in days" :key="day.date">
                        <h3 class="mb-1.5 text-sm text-muted-foreground">
                            {{ formatDay(day.date) }}
                        </h3>
                        <ScreeningTimes
                            v-for="film in day.films"
                            :key="film.movie.id"
                            :movie="film.movie"
                            :screenings="film.screenings"
                        />
                    </div>
                </section>
            </article>
            <div
                v-else-if="looking"
                class="mx-auto max-w-2xl space-y-4 px-4 py-6 lg:px-8"
            >
                <Skeleton class="h-40 w-full" />
                <Skeleton class="h-24 w-full" />
            </div>
            <p
                v-else
                class="px-4 py-12 text-center text-sm text-muted-foreground"
            >
                {{ $t('This film is no longer listed.') }}
            </p>
        </div>
    </div>
</template>
