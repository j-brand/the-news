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
                    ? params.title.trim()
                    : candidate.replace(match[0], '').trim();

            return { url, title };
        }
    }

    return null;
}
