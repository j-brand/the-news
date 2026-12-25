import { describe, expect, it } from 'vite-plus/test';
import { sharedLink } from './share';

describe('sharedLink', () => {
    it('uses the url parameter', () => {
        expect(
            sharedLink({ url: 'https://example.org/a', title: 'A' }),
        ).toEqual({
            url: 'https://example.org/a',
            title: 'A',
        });
    });

    it('finds the link inside the text, as Android shares it', () => {
        expect(
            sharedLink({
                text: 'Spannender Artikel https://example.org/b?x=1.',
            }),
        ).toEqual({
            url: 'https://example.org/b?x=1',
            title: 'Spannender Artikel',
        });
    });

    it('returns null without a link', () => {
        expect(sharedLink({ text: 'nur Text' })).toBeNull();
        expect(sharedLink({ text: 'javascript:alert(1)' })).toBeNull();
    });
});

describe('shared text as title', () => {
    it('is cut to what the server stores, without splitting an emoji', () => {
        const link = sharedLink({
            text: `${'🗞'.repeat(400)} https://example.org/c`,
        });

        expect(link?.title).toBe('🗞'.repeat(300));
    });
});
