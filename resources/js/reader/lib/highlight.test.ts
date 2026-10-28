import { describe, expect, it } from 'vite-plus/test';
import { queryTerms, splitHighlights } from './highlight';

describe('queryTerms', () => {
    it('keeps words and phrases, drops OR and exclusions', () => {
        expect(queryTerms('Bahn "neue Strecke" OR Zug -Auto')).toEqual([
            'Bahn',
            'neue Strecke',
            'Zug',
        ]);
    });
});

describe('splitHighlights', () => {
    const terms = [
        { term: 'KI', color: 'yellow' },
        { term: 'Datenschutz', color: 'pink' },
    ];

    it('marks every match regardless of case', () => {
        expect(
            splitHighlights('Ki und Datenschutz: ki überall', terms),
        ).toEqual([
            { text: 'Ki', color: 'yellow' },
            { text: ' und ' },
            { text: 'Datenschutz', color: 'pink' },
            { text: ': ' },
            { text: 'ki', color: 'yellow' },
            { text: ' überall' },
        ]);
    });

    it('treats special characters in terms literally', () => {
        expect(
            splitHighlights('C++ und C', [{ term: 'C++', color: 'blue' }]),
        ).toEqual([{ text: 'C++', color: 'blue' }, { text: ' und C' }]);
    });

    it('leaves text alone without usable terms', () => {
        expect(splitHighlights('Text', [{ term: 'x', color: 'red' }])).toEqual([
            { text: 'Text' },
        ]);
    });
});
