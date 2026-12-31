import { describe, expect, it } from 'vite-plus/test';
import { icsFile } from './calendar';

const now = new Date('2026-12-31T12:00:00Z');

describe('icsFile', () => {
    it('writes a screening in UTC and escapes the text', () => {
        const lines = icsFile(
            {
                uid: 'screening-7',
                title: 'Er, sie; es\\\nund wir',
                start: '2027-01-07T19:15:00Z',
                end: '2027-01-07T21:00:00Z',
                location: 'Lichtspiele',
                // No line of its own for what comes after a break.
                url: 'https://kino.example/\r\ndetail/7',
            },
            now,
        ).split('\r\n');

        expect(lines).toEqual([
            'BEGIN:VCALENDAR',
            'VERSION:2.0',
            'PRODID:-//the-news//reader//DE',
            'BEGIN:VEVENT',
            'UID:screening-7@the-news',
            'DTSTAMP:20261231T120000Z',
            'DTSTART:20270107T191500Z',
            'DTEND:20270107T210000Z',
            'SUMMARY:Er\\, sie\\; es\\\\\\nund wir',
            'LOCATION:Lichtspiele',
            'URL:https://kino.example/detail/7',
            'END:VEVENT',
            'END:VCALENDAR',
            '',
        ]);
    });

    it('makes a release a whole day', () => {
        const ics = icsFile(
            { uid: 'movie-1', title: 'Fjord', day: '2026-12-31' },
            now,
        );

        expect(ics).toContain('DTSTART;VALUE=DATE:20261231\r\n');
        expect(ics).toContain('DTEND;VALUE=DATE:20270101\r\n');
    });

    it('folds long lines at 75 bytes without splitting characters', () => {
        const title = 'Ä'.repeat(100);
        const ics = icsFile({ uid: 'movie-1', title, day: '2026-12-31' }, now);
        const lines = ics.split('\r\n');

        expect(
            Math.max(...lines.map((l) => new TextEncoder().encode(l).length)),
        ).toBeLessThanOrEqual(75);
        expect(ics.replaceAll('\r\n ', '')).toContain(`SUMMARY:${title}`);
    });
});
