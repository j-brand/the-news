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
