/** Longest title and address the server stores (code points). */
const MAX_TITLE = 300;
export const MAX_LINK_LENGTH = 2000;

/** Cuts whole characters: half an emoji would make the request invalid JSON. */
function shorten(title: string): string {
    return Array.from(title.trim()).slice(0, MAX_TITLE).join('');
}

/**
 * The link shared from another app. Android often puts it into `text`
 * ("Headline https://…") instead of `url`.
 */
export function sharedLink(params: {
    url?: unknown;
    text?: unknown;
    title?: unknown;
}): { url: string; title: string } | null {
    const candidates = [params.url, params.text].filter(
        (value): value is string => typeof value === 'string',
    );

    for (const candidate of candidates) {
        const match = candidate.match(/https?:\/\/[^\s<>"']+/i);

        if (match) {
            const url = match[0].replace(/[).,;!?]+$/, '');
            const title =
                typeof params.title === 'string' && params.title.trim()
                    ? params.title
                    : candidate.replace(match[0], '');

            return { url, title: shorten(title) };
        }
    }

    return null;
}
