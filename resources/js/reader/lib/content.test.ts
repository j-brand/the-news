import { describe, expect, it } from 'vite-plus/test';
import { prefetchOrder, readingMinutes } from './content';

describe('readingMinutes', () => {
    it('counts words of the text, not of the markup', () => {
        const html = `<p>${'Wort '.repeat(440)}</p><img src="/img/a" alt="">`;

        expect(readingMinutes(html)).toBe(2);
    });

    it('is at least one minute', () => {
        expect(readingMinutes('<p>Kurz.</p>')).toBe(1);
        expect(readingMinutes(null)).toBe(1);
    });
});

describe('prefetchOrder', () => {
    it('puts read-later entries first, then the newest', () => {
        const order = prefetchOrder([
            {
                id: 1,
                is_read_later: false,
                published_at: '2026-10-28T10:00:00Z',
            },
            {
                id: 2,
                is_read_later: true,
                published_at: '2026-10-01T10:00:00Z',
            },
            {
                id: 3,
                is_read_later: false,
                published_at: '2026-10-28T12:00:00Z',
            },
        ]);

        expect(order.map((e) => e.id)).toEqual([2, 3, 1]);
    });
});
