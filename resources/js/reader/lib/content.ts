/**
 * Article HTML for display. `srcset` is dropped so the browser always loads
 * `src` — the one image the offline prefetch caches.
 */
export function displayHtml(html: string): string {
    if (!html.includes('srcset')) {
        return html;
    }

    const doc = new DOMParser().parseFromString(html, 'text/html');
    doc.querySelectorAll('img[srcset]').forEach((img) => {
        img.removeAttribute('srcset');
        img.removeAttribute('sizes');
    });

    return doc.body.innerHTML;
}

/**
 * Order for the offline image prefetch: "read later" first (meant for
 * reading offline), then newest first.
 */
export function prefetchOrder<
    T extends { is_read_later: boolean; published_at: string },
>(entries: T[]): T[] {
    return [...entries].sort(
        (a, b) =>
            Number(b.is_read_later) - Number(a.is_read_later) ||
            b.published_at.localeCompare(a.published_at),
    );
}

/** Estimated reading time in minutes (at least 1), from the article text. */
export function readingMinutes(html: string | null): number {
    const words = (html ?? '')
        .replace(/<(script|style)[\s\S]*?<\/\1>/gi, ' ')
        .replace(/<[^>]+>/g, ' ')
        .split(/\s+/)
        .filter((word) => /[\p{L}\p{N}]/u.test(word)).length;

    return Math.max(1, Math.round(words / 220));
}

/** Images an article shows (proxied URLs), for the offline prefetch. */
export function imageUrls(html: string | null): string[] {
    if (!html || (!html.includes('<img') && !html.includes('poster'))) {
        return [];
    }

    const doc = new DOMParser().parseFromString(html, 'text/html');
    const urls = [
        ...Array.from(doc.querySelectorAll('img[src]'), (img) =>
            img.getAttribute('src'),
        ),
        ...Array.from(doc.querySelectorAll('video[poster]'), (video) =>
            video.getAttribute('poster'),
        ),
    ];

    return [
        ...new Set(
            urls.filter((url): url is string => !!url?.startsWith('/img/')),
        ),
    ];
}
