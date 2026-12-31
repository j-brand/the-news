import { useEventListener } from '@vueuse/core';
import { useRoute, useRouter } from 'vue-router';
import type { EntryField, EntryView, Feedback } from '../api/types';
import { listRouteName } from '../router';
import { useEntriesStore } from '../stores/entries';
import { useSyncStore } from '../stores/sync';
import { useUiStore } from '../stores/ui';

/** Keys shown in the help dialog, in display order. */
export const SHORTCUTS: { keys: string; description: string }[] = [
    { keys: 'j / k', description: 'Next / previous article' },
    { keys: 'o', description: 'Open or close the article' },
    { keys: 'm', description: 'Mark as read / unread' },
    { keys: 's', description: 'Star' },
    { keys: 'b', description: 'Read later' },
    { keys: '+ / -', description: 'More / less like this' },
    { keys: 'v', description: 'Open original' },
    { keys: 'Shift + A', description: 'Mark all as read' },
    { keys: 'r', description: 'Refresh' },
    { keys: '/', description: 'Search' },
    {
        keys: 'g m / a / u / s / l',
        description: 'Go to my feed / all / unread / starred / read later',
    },
    { keys: '?', description: 'Keyboard shortcuts' },
];

const GO_TO: Record<string, EntryView> = {
    a: 'all',
    u: 'unread',
    s: 'starred',
    l: 'later',
};

function isTyping(target: EventTarget | null): boolean {
    return (
        target instanceof HTMLElement &&
        (target.isContentEditable ||
            ['INPUT', 'TEXTAREA', 'SELECT'].includes(target.tagName))
    );
}

/** Keys that also mean something among films; the others act on articles. */
const CINEMA_KEYS = ['r', '/', '?', 'g', 'Escape'];

/**
 * Desktop keyboard shortcuts of the reader (see SHORTCUTS).
 */
export function useReaderShortcuts(): void {
    const route = useRoute();
    const router = useRouter();
    const entries = useEntriesStore();
    const sync = useSyncStore();
    const ui = useUiStore();
    let goPressedAt = 0;

    const inCinema = () => listRouteName(route) === 'cinema';
    const currentId = () =>
        route.params.entryId !== undefined
            ? Number(route.params.entryId)
            : null;
    const current = () => {
        const id = currentId();

        return id === null ? undefined : entries.find(id);
    };

    function openEntry(id: number): void {
        void router.push({
            name: `${listRouteName(route)}.entry`,
            params: { ...route.params, entryId: id },
            query: route.query,
        });
    }

    function closeEntry(): void {
        const {
            entryId: _entryId,
            movieId: _movieId,
            ...params
        } = route.params;
        void router.push({
            name: listRouteName(route),
            params,
            query: route.query,
        });
    }

    async function step(delta: 1 | -1): Promise<void> {
        const id = currentId();
        const index =
            id === null ? -1 : entries.entries.findIndex((e) => e.id === id);
        const target = index + delta;

        if (target >= entries.entries.length && !entries.finished) {
            await entries.loadMore();
        }

        const next = entries.entries[Math.max(0, target)];

        if (next && next.id !== id) {
            openEntry(next.id);
        }
    }

    function toggle(field: EntryField): void {
        const entry = current();

        if (entry) {
            void entries.toggle(entry, field);
        }
    }

    /** Only rated articles: others never reach Claude. */
    function feedback(value: Feedback): void {
        const entry = current();

        if (typeof entry?.relevance === 'number') {
            void entries.toggleFeedback(entry, value);
        }
    }

    const actions: Record<string, () => void> = {
        j: () => void step(1),
        k: () => void step(-1),
        o: () => {
            const first = entries.entries[0];

            if (currentId() !== null) {
                closeEntry();
            } else if (first) {
                openEntry(first.id);
            }
        },
        Escape: () =>
            (currentId() !== null || route.params.movieId !== undefined) &&
            closeEntry(),
        m: () => toggle('read'),
        s: () => toggle('starred'),
        b: () => toggle('read_later'),
        '+': () => feedback(1),
        '-': () => feedback(-1),
        v: () => {
            const url = current()?.url;

            if (url) {
                window.open(url, '_blank', 'noopener');
            }
        },
        A: () => {
            void entries.markAllRead();
        },
        r: () => {
            void sync.refresh().then(() => {
                if (entries.scope !== null && !inCinema()) {
                    void entries.open(entries.scope, true);
                }
            });
        },
        '/': () => void router.push({ name: 'search' }),
        '?': () => (ui.shortcutsOpen = true),
        g: () => (goPressedAt = Date.now()),
    };

    useEventListener(document, 'keydown', (event: KeyboardEvent) => {
        if (
            event.defaultPrevented ||
            event.ctrlKey ||
            event.metaKey ||
            event.altKey ||
            isTyping(event.target) ||
            ui.shortcutsOpen ||
            // Drawer sheet, dialogs and dropdown menus handle their own keys.
            document.querySelector('[role="dialog"], [role="menu"]') !== null
        ) {
            return;
        }

        if (Date.now() - goPressedAt < 1000 && event.key !== 'g') {
            goPressedAt = 0;
            const view = GO_TO[event.key];

            if (event.key === 'm') {
                event.preventDefault();
                void router.push({ name: 'mine' });
            } else if (view) {
                event.preventDefault();
                void router.push({ name: 'view', params: { view } });
            }

            return;
        }

        if (inCinema() && !CINEMA_KEYS.includes(event.key)) {
            return;
        }

        const action = actions[event.key];

        if (action) {
            event.preventDefault();
            action();
        }
    });
}
