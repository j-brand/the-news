import { trans } from 'laravel-vue-i18n';
import { defineStore } from 'pinia';
import { computed, ref, shallowRef } from 'vue';
import { toast } from 'vue-sonner';
import { fetchCinema } from '../api/client';
import type { CinemaSnapshot, Movie } from '../api/types';
import { db, getMeta, setMeta } from '../db/schema';
import { uuid } from '../lib/uuid';
import { enqueue } from '../sync/outbox';
import { useNavigationStore } from './navigation';
import { useSyncStore } from './sync';

/**
 * Films of the cinema section. Kept as one snapshot in the offline store and
 * fetched again when the bootstrap of a sync names another revision.
 */
export const useCinemaStore = defineStore('cinema', () => {
    const navigation = useNavigationStore();
    const sync = useSyncStore();

    // Replaced as a whole; not deep, so its films can go back into IndexedDB.
    const snapshot = shallowRef<CinemaSnapshot | null>(null);
    const failed = ref(false);
    let fetching: Promise<void> | null = null;
    /** Changed while a fetch was running: sent since, but maybe not in its answer. */
    const changedMeanwhile = new Map<number, boolean>();

    const loaded = computed(() => snapshot.value !== null);
    const movies = computed<Movie[]>(() => snapshot.value?.movies ?? []);

    async function load(): Promise<void> {
        snapshot.value = (await getMeta('cinema')) ?? null;
    }

    /** After a sync; a failure leaves the old films and is tried again with the next one. */
    function refresh(): Promise<void> {
        fetching ??= fetchChanges().finally(() => (fetching = null));

        return fetching;
    }

    async function fetchChanges(): Promise<void> {
        const revision = navigation.cinema?.rev;

        if (
            revision === undefined ||
            (await getMeta('cinema'))?.rev === revision
        ) {
            return;
        }

        changedMeanwhile.clear();

        try {
            const fresh = await fetchCinema();
            failed.value = false;

            snapshot.value = await db.transaction(
                'rw',
                db.meta,
                db.outbox,
                async () =>
                    store(
                        fresh,
                        new Map([
                            ...changedMeanwhile,
                            ...(await pendingWatches()),
                        ]),
                    ),
            );
        } catch (error) {
            failed.value = true;
            console.warn('Could not fetch the films', error);
        }
    }

    /** Changes the server had not seen when it sent the films: film => on the list. */
    async function pendingWatches(): Promise<Map<number, boolean>> {
        const items = await db.outbox.orderBy('seq').toArray();

        return new Map(
            items.flatMap(({ mutation }) =>
                mutation.type === 'movie.watch'
                    ? [[mutation.movie_id, mutation.value] as const]
                    : [],
            ),
        );
    }

    async function store(
        films: CinemaSnapshot,
        watches: Map<number, boolean>,
    ): Promise<CinemaSnapshot> {
        const changed = withChanges(films, watches);
        await setMeta('cinema', changed);

        return changed;
    }

    /** Works offline, too: the outbox delivers the change later. */
    async function toggleWatched(movie: Movie): Promise<void> {
        const value = !movie.is_watched;

        try {
            snapshot.value = await db.transaction(
                'rw',
                db.meta,
                db.outbox,
                async () => {
                    await enqueue({
                        id: uuid(),
                        client_ts: new Date().toISOString(),
                        type: 'movie.watch',
                        movie_id: movie.id,
                        value,
                    });
                    const stored = await getMeta('cinema');

                    return stored
                        ? store(stored, new Map([[movie.id, value]]))
                        : null;
                },
            );
            changedMeanwhile.set(movie.id, value);
            sync.flushSoon();
        } catch (error) {
            console.warn('Could not store a change', error);
            toast.error(trans('The change could not be saved.'));
        }
    }

    function find(id: number): Movie | undefined {
        return movies.value.find((movie) => movie.id === id);
    }

    return { loaded, failed, movies, load, refresh, toggleWatched, find };
});

function withChanges(
    snapshot: CinemaSnapshot,
    watches: Map<number, boolean>,
): CinemaSnapshot {
    return {
        ...snapshot,
        movies: snapshot.movies.map((movie) =>
            watches.has(movie.id)
                ? { ...movie, is_watched: watches.get(movie.id) === true }
                : movie,
        ),
    };
}
