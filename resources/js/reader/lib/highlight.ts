/**
 * Highlighting of keywords (settings) and search terms in article text and
 * list titles. Works on text only: markup, attributes and links stay intact.
 */

export type HighlightTerm = { term: string; color: string };

export type TextSegment = { text: string; color?: string };

/** Default colour for search terms. */
export const SEARCH_TERM_COLOR = '#fde68a';

/**
 * Words and "phrases" of a web-search query, without OR and -excluded words.
 */
export function queryTerms(query: string): string[] {
    const terms: string[] = [];

    for (const match of query.matchAll(/"([^"]+)"|(\S+)/g)) {
        const term = (match[1] ?? match[2] ?? '').trim();

        if (term && term !== 'OR' && !term.startsWith('-')) {
            terms.push(term);
        }
    }

    return terms;
}

function pattern(terms: HighlightTerm[]): RegExp | null {
    const usable = terms.filter((t) => t.term.trim().length >= 2);

    if (usable.length === 0) {
        return null;
    }

    const alternatives = usable
        .map((t) => t.term.trim().replace(/[.*+?^${}()|[\]\\]/g, '\\$&'))
        .sort((a, b) => b.length - a.length);

    return new RegExp(`(${alternatives.join('|')})`, 'giu');
}

/** Splits text into plain and highlighted parts (case-insensitive). */
export function splitHighlights(
    text: string,
    terms: HighlightTerm[],
): TextSegment[] {
    const regex = pattern(terms);

    if (!regex || !text) {
        return [{ text }];
    }

    const colors = new Map(
        terms.map((t) => [t.term.trim().toLocaleLowerCase(), t.color]),
    );

    return text
        .split(regex)
        .filter((part) => part !== '')
        .map((part) => {
            const color = colors.get(part.toLocaleLowerCase());

            return color ? { text: part, color } : { text: part };
        });
}

/**
 * Wraps matches in the text nodes of an HTML fragment in <mark>.
 * Browser only (DOMParser).
 */
export function highlightHtml(html: string, terms: HighlightTerm[]): string {
    if (!pattern(terms)) {
        return html;
    }

    const doc = new DOMParser().parseFromString(
        `<body>${html}</body>`,
        'text/html',
    );
    const walker = doc.createTreeWalker(doc.body, NodeFilter.SHOW_TEXT);
    const nodes: Text[] = [];

    for (let node = walker.nextNode(); node; node = walker.nextNode()) {
        if (!node.parentElement?.closest('script, style, mark')) {
            nodes.push(node as Text);
        }
    }

    for (const node of nodes) {
        const segments = splitHighlights(node.data, terms);

        if (segments.length === 1 && !segments[0].color) {
            continue;
        }

        const fragment = doc.createDocumentFragment();

        for (const segment of segments) {
            if (segment.color) {
                const mark = doc.createElement('mark');
                mark.className = 'reader-highlight';
                mark.style.backgroundColor = segment.color;
                mark.textContent = segment.text;
                fragment.append(mark);
            } else {
                fragment.append(segment.text);
            }
        }

        node.replaceWith(fragment);
    }

    return doc.body.innerHTML;
}
