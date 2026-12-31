import { describe, expect, it } from 'vite-plus/test';
import type { Movie, Screening } from '../api/types';
import {
    cinemaWeekStart,
    dayAt,
    formatDay,
    programDays,
    relativeDay,
    releaseGroups,
    watchedGroups,
} from './cinema';

const BERLIN = 'Europe/Berlin';
let nextId = 1;

function movie(fields: Partial<Movie>): Movie {
    return {
        id: nextId++,
        title: 'Film',
        original_title: null,
        starts_on: null,
        release_date: null,
        cinema_from: null,
        runtime_min: null,
        fsk: null,
        summary: null,
        directors: [],
        cast: [],
        trailers: [],
        poster_url: null,
        cinema_url: null,
        is_watched: false,
        screenings: [],
        ...fields,
    };
}

function screening(startsAt: string): Screening {
    return {
        id: nextId++,
        starts_at: startsAt,
        ends_at: null,
        format: '2D',
        version: null,
        ticket_url: null,
    };
}

const titles = (groups: { date: string; movies: Movie[] }[]) =>
    groups.map(({ date, movies }) => [date, movies.map((m) => m.title)]);

describe('releases', () => {
    const movies = [
        movie({ title: 'Zebra', starts_on: '2027-01-07' }),
        movie({
            title: 'Fjord',
            starts_on: '2027-01-07',
            cinema_url: 'https://kino.example/detail/1',
        }),
        movie({ title: 'Äpfel', starts_on: '2027-01-07' }),
        movie({ title: 'Eurotrash', starts_on: '2026-12-31' }),
        movie({ title: 'Lange her', starts_on: '2026-12-02' }),
        movie({ title: 'Läuft nur' }),
    ];

    it('groups by start, with films at the cinema first', () => {
        expect(
            titles(
                releaseGroups(movies, {
                    today: '2026-12-31',
                    cinemaOnly: false,
                }),
            ),
        ).toEqual([
            ['2026-12-31', ['Eurotrash']],
            ['2027-01-07', ['Fjord', 'Äpfel', 'Zebra']],
        ]);
    });

    it('can be limited to the cinema', () => {
        expect(
            titles(
                releaseGroups(movies, {
                    today: '2026-12-31',
                    cinemaOnly: true,
                }),
            ),
        ).toEqual([['2027-01-07', ['Fjord']]]);
    });

    it('keeps listed films without a start at the end', () => {
        expect(
            titles(
                watchedGroups([
                    movie({ title: 'Offen', is_watched: true }),
                    movie({
                        title: 'Alt',
                        is_watched: true,
                        starts_on: '2026-10-01',
                    }),
                    movie({ title: 'Nicht gemerkt', starts_on: '2027-01-07' }),
                ]),
            ),
        ).toEqual([
            ['2026-10-01', ['Alt']],
            ['', ['Offen']],
        ]);
    });
});

describe('programme', () => {
    it('leaves out begun screenings and goes by the day at the cinema', () => {
        const late = movie({
            title: 'Spätvorstellung',
            screenings: [
                screening('2027-01-01T19:00:00Z'),
                // 00:15 on the next day at the cinema.
                screening('2027-01-01T23:15:00Z'),
            ],
        });
        const early = movie({
            title: 'Matinee',
            screenings: [
                screening('2027-01-01T18:00:00Z'),
                screening('2027-01-02T10:00:00Z'),
            ],
        });

        const days = programDays(
            [late, early],
            new Date('2027-01-01T18:30:00Z'),
            BERLIN,
        );

        expect(
            days.map(({ date, films }) => [
                date,
                films.map((f) => [f.movie.title, f.screenings.length]),
            ]),
        ).toEqual([
            ['2027-01-01', [['Spätvorstellung', 1]]],
            [
                '2027-01-02',
                [
                    ['Matinee', 1],
                    ['Spätvorstellung', 1],
                ],
            ],
        ]);
    });
});

describe('days', () => {
    it('knows the cinema week, which starts on Thursday', () => {
        expect(cinemaWeekStart('2026-12-31')).toBe('2026-12-31');
        expect(cinemaWeekStart('2027-01-06')).toBe('2026-12-31');
        expect(cinemaWeekStart('2027-01-08')).toBe('2027-01-07');
    });

    it('names them', () => {
        expect(formatDay('2027-01-07')).toBe('Do 7. Januar');
        expect(relativeDay('2027-01-07', '2026-12-31')).toBe('in 7 Tagen');
        expect(relativeDay('2027-01-01', '2026-12-31')).toBe('morgen');
        // Summer time starts in between.
        expect(relativeDay('2027-04-01', '2027-03-25')).toBe('in 7 Tagen');
        expect(relativeDay('2027-01-21', '2026-12-31')).toBe('in 3 Wochen');
        expect(dayAt('2026-12-31T23:30:00Z', BERLIN)).toBe('2027-01-01');
    });
});
