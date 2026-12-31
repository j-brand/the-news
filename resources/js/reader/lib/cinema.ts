import type { Movie, Screening } from '../api/types';

/** Releases stay in the list for four weeks. */
const PAST_DAYS = 28;
const DAY_MS = 86400_000;
const THURSDAY = 4;

export type ReleaseGroup = { date: string; movies: Movie[] };
export type ProgramDay = {
    date: string;
    films: { movie: Movie; screenings: Screening[] }[];
};

/** Day (Y-m-d) of a moment at the cinema, wherever the device is. */
export function dayAt(moment: Date | string, timeZone: string): string {
    return new Intl.DateTimeFormat('sv-SE', {
        timeZone,
        dateStyle: 'short',
    }).format(new Date(moment));
}

/** "20:15", as the cinema shows it. */
export function timeAt(iso: string, timeZone: string): string {
    return new Intl.DateTimeFormat('de-DE', {
        timeZone,
        timeStyle: 'short',
    }).format(new Date(iso));
}

/** Days without a time are calculated in UTC, or summer time would shift them. */
function utc(date: string): Date {
    return new Date(`${date}T00:00:00Z`);
}

export function addDays(date: string, days: number): string {
    return new Date(utc(date).getTime() + days * DAY_MS)
        .toISOString()
        .slice(0, 10);
}

/** The Thursday on which the current cinema week began. */
export function cinemaWeekStart(today: string): string {
    return addDays(today, -((utc(today).getUTCDay() - THURSDAY + 7) % 7));
}

/** "Do 7. Januar" */
export function formatDay(date: string): string {
    const format = (options: Intl.DateTimeFormatOptions) =>
        new Intl.DateTimeFormat('de-DE', { timeZone: 'UTC', ...options })
            .format(utc(date))
            .replace(/\.$/, '');

    return `${format({ weekday: 'short' })} ${format({ day: 'numeric', month: 'long' })}`;
}

const relative = new Intl.RelativeTimeFormat('de', { numeric: 'auto' });

/** "heute", "in 7 Tagen", "in 3 Wochen" */
export function relativeDay(date: string, today: string): string {
    const days = Math.round(
        (utc(date).getTime() - utc(today).getTime()) / DAY_MS,
    );

    return Math.abs(days) < 14
        ? relative.format(days, 'day')
        : relative.format(Math.round(days / 7), 'week');
}

export function upcoming(movie: Movie, now: Date): Screening[] {
    return movie.screenings.filter((s) => new Date(s.starts_at) > now);
}

/** Films by the day they start; those at the user's cinema come first. */
export function releaseGroups(
    movies: Movie[],
    { today, cinemaOnly }: { today: string; cinemaOnly: boolean },
): ReleaseGroup[] {
    const from = addDays(today, -PAST_DAYS);

    return groupByStart(
        movies.filter(
            (movie) =>
                movie.starts_on !== null &&
                movie.starts_on >= from &&
                (!cinemaOnly || movie.cinema_url !== null),
        ),
    );
}

/** The user's list; films without a known start come last, with an empty date. */
export function watchedGroups(movies: Movie[]): ReleaseGroup[] {
    return groupByStart(movies.filter((movie) => movie.is_watched));
}

function groupByStart(movies: Movie[]): ReleaseGroup[] {
    const groups = new Map<string, Movie[]>();

    for (const movie of [...movies].sort(byCinemaAndTitle)) {
        const date = movie.starts_on ?? '';
        groups.set(date, [...(groups.get(date) ?? []), movie]);
    }

    return [...groups]
        .map(([date, group]) => ({ date, movies: group }))
        .sort((a, b) =>
            a.date === '' || b.date === ''
                ? Number(a.date === '') - Number(b.date === '')
                : a.date.localeCompare(b.date),
        );
}

function byCinemaAndTitle(a: Movie, b: Movie): number {
    return (
        Number(a.cinema_url === null) - Number(b.cinema_url === null) ||
        a.title.localeCompare(b.title, 'de')
    );
}

/** What the cinema shows, day by day, without screenings that have begun. */
export function programDays(
    movies: Movie[],
    now: Date,
    timeZone: string,
): ProgramDay[] {
    const days = new Map<string, Map<Movie, Screening[]>>();

    for (const movie of movies) {
        for (const screening of upcoming(movie, now)) {
            const date = dayAt(screening.starts_at, timeZone);
            const films = days.get(date) ?? new Map<Movie, Screening[]>();
            films.set(movie, [...(films.get(movie) ?? []), screening]);
            days.set(date, films);
        }
    }

    return [...days]
        .sort(([a], [b]) => a.localeCompare(b))
        .map(([date, films]) => ({
            date,
            films: [...films]
                .map(([movie, screenings]) => ({ movie, screenings }))
                .sort((a, b) =>
                    a.movie.title.localeCompare(b.movie.title, 'de'),
                ),
        }));
}
