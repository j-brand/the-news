import { createPinia, setActivePinia } from 'pinia';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import { fetchCinema } from '../api/client';
import type { Bootstrap, CinemaSnapshot, Movie } from '../api/types';
import { db, getMeta, setMeta } from '../db/schema';
import { useCinemaStore } from './cinema';
import { useNavigationStore } from './navigation';

vi.mock('vue-sonner', () => ({ toast: { error: vi.fn() } }));

vi.mock('../api/client', () => ({
    fetchCinema: vi.fn(),
    fetchBootstrap: vi.fn(),
    sendMutations: vi.fn(),
    fetchSync: vi.fn(),
    fetchEntryBatch: vi.fn(),
    onSessionExpired: vi.fn(),
    xsrfToken: () => '',
    ApiError: class extends Error {},
}));

function snapshot(rev: string, watched: number[] = []): CinemaSnapshot {
    return {
        rev,
        movies: [1, 2].map(
            (id) =>
                ({
                    id,
                    title: `Film ${id}`,
                    is_watched: watched.includes(id),
                    screenings: [],
                }) as unknown as Movie,
        ),
    };
}

async function announce(rev: string | null): Promise<void> {
    await useNavigationStore().applyBootstrap({
        cinema: rev && {
            rev,
            name: 'Lichtspiele',
            timezone: 'Europe/Berlin',
            updated_at: null,
        },
    } as unknown as Bootstrap);
}

const watched = () =>
    useCinemaStore()
        .movies.filter((m) => m.is_watched)
        .map((m) => m.id);

beforeEach(async () => {
    vi.useFakeTimers({ toFake: ['setTimeout', 'clearTimeout'] });
    vi.mocked(fetchCinema).mockReset();
    setActivePinia(createPinia());
    await Promise.all([db.outbox.clear(), db.meta.clear()]);
    await setMeta('userId', 1);
    vi.mocked(fetchCinema).mockResolvedValue(snapshot('a'));
    await announce('a');
});

describe('refresh', () => {
    it('fetches the films only when they changed', async () => {
        const cinema = useCinemaStore();
        await cinema.refresh();
        await cinema.refresh();
        expect(fetchCinema).toHaveBeenCalledTimes(1);

        await announce('b');
        await cinema.refresh();
        expect(fetchCinema).toHaveBeenCalledTimes(2);
    });

    it('asks for nothing without a cinema', async () => {
        await announce(null);
        await useCinemaStore().refresh();

        expect(fetchCinema).not.toHaveBeenCalled();
    });

    it('keeps the old films when the server does not answer', async () => {
        const cinema = useCinemaStore();
        await cinema.refresh();
        await announce('b');
        vi.mocked(fetchCinema).mockRejectedValueOnce(new Error('offline'));
        vi.spyOn(console, 'warn').mockImplementationOnce(() => {});

        await cinema.refresh();

        expect(cinema.movies).toHaveLength(2);
        expect((await getMeta('cinema'))?.rev).toBe('a');
    });
});

describe('the list', () => {
    it('keeps a change in the offline store and queues it', async () => {
        const cinema = useCinemaStore();
        await cinema.refresh();
        await cinema.toggleWatched(cinema.movies[0]);

        expect(watched()).toEqual([1]);
        expect((await getMeta('cinema'))?.movies[0].is_watched).toBe(true);
        const [item] = await db.outbox.toArray();
        expect(item.mutation).toMatchObject({
            type: 'movie.watch',
            movie_id: 1,
            value: true,
        });
    });

    it('lays unsent changes over newly fetched films', async () => {
        const cinema = useCinemaStore();
        await cinema.refresh();
        await cinema.toggleWatched(cinema.movies[0]);

        vi.mocked(fetchCinema).mockResolvedValue(snapshot('b', [2]));
        await announce('b');
        await cinema.refresh();
        await cinema.toggleWatched(cinema.movies[1]);

        expect(watched()).toEqual([1]);
    });

    it('does not lose a change that was sent while the films were on their way', async () => {
        const cinema = useCinemaStore();
        await cinema.refresh();
        await announce('b');
        let answer: (films: CinemaSnapshot) => void = () => {};
        vi.mocked(fetchCinema).mockReturnValue(
            new Promise((resolve) => (answer = resolve)),
        );

        const refreshed = cinema.refresh();
        await vi.waitFor(() => expect(fetchCinema).toHaveBeenCalledTimes(2));
        await cinema.toggleWatched(cinema.movies[0]);
        await db.outbox.clear();
        answer(snapshot('b'));
        await refreshed;

        expect(watched()).toEqual([1]);
    });
});
