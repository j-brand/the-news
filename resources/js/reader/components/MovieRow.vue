<script setup lang="ts">
import { Bookmark } from '@lucide/vue';
import { trans } from 'laravel-vue-i18n';
import { computed } from 'vue';
import { useRoute } from 'vue-router';
import type { Movie, Screening } from '../api/types';
import { formatDay, upcoming } from '../lib/cinema';
import { useCinemaStore } from '../stores/cinema';
import { useNavigationStore } from '../stores/navigation';
import MoviePoster from './MoviePoster.vue';
import ScreeningTimes from './ScreeningTimes.vue';

const props = defineProps<{
    movie: Movie;
    now: Date;
    /** Programme: the times of this day instead of the note about the cinema. */
    screenings?: Screening[];
}>();

const route = useRoute();
const cinema = useCinemaStore();
const navigation = useNavigationStore();

const isActive = computed(
    () => Number(route.params.movieId) === props.movie.id,
);
const facts = computed(() =>
    [
        props.movie.runtime_min &&
            trans(':count min', { count: String(props.movie.runtime_min) }),
        props.movie.fsk !== null && `FSK ${props.movie.fsk}`,
        props.movie.directors.slice(0, 2).join(', '),
    ]
        .filter(Boolean)
        .join(' · '),
);

/** Where it stands at the user's cinema, if it is shown there. */
const atCinema = computed(() => {
    const { movie } = props;
    const name = navigation.cinema?.name ?? '';

    if (movie.release_date === null && movie.starts_on !== null) {
        // Not a release in Germany that the other source knows about.
        return trans('Only known from :cinema', { cinema: name });
    }

    if (upcoming(movie, props.now).length > 0) {
        return trans('Showtimes at :cinema', { cinema: name });
    }

    return movie.cinema_from !== null
        ? trans(':cinema from :date', {
              cinema: name,
              date: formatDay(movie.cinema_from),
          })
        : null;
});
</script>

<template>
    <article
        class="relative flex gap-3 border-b border-border py-(--row-py) pr-1 pl-4 transition-colors hover:bg-muted/60"
        :class="{
            'bg-accent shadow-[inset_3px_0_0_var(--primary)] hover:bg-accent':
                isActive,
        }"
    >
        <MoviePoster :url="movie.poster_url" class="w-14" />
        <div class="min-w-0 flex-1 self-center">
            <h3 class="text-(length:--row-title) leading-snug font-semibold">
                <!-- The link covers the row; what can be tapped on its own lies above. -->
                <RouterLink
                    :to="{
                        name: 'cinema.movie',
                        params: { tab: route.params.tab, movieId: movie.id },
                    }"
                    class="after:absolute after:inset-0"
                >
                    {{ movie.title }}
                </RouterLink>
            </h3>
            <p
                v-if="facts"
                class="mt-0.5 line-clamp-2 text-xs text-muted-foreground"
            >
                {{ facts }}
            </p>
            <ScreeningTimes
                v-if="screenings"
                :movie="movie"
                :screenings="screenings"
                class="mt-2"
            />
            <p v-else-if="atCinema" class="mt-1 text-xs text-primary">
                {{ atCinema }}
            </p>
        </div>
        <button
            type="button"
            class="relative flex size-11 shrink-0 items-center justify-center self-center rounded-md text-muted-foreground hover:bg-muted hover:text-foreground"
            :aria-label="$t('Put on my list')"
            :aria-pressed="movie.is_watched"
            @click="cinema.toggleWatched(movie)"
        >
            <Bookmark
                class="size-5"
                :class="{ 'fill-primary text-primary': movie.is_watched }"
            />
        </button>
    </article>
</template>
