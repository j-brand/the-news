import { createPinia, setActivePinia } from 'pinia';
import { beforeEach, describe, expect, it, vi } from 'vite-plus/test';
import type { Bootstrap, Subscription } from '../api/types';
import { db } from '../db/schema';
import { useNavigationStore } from './navigation';

vi.mock('../api/client', () => ({
    fetchBootstrap: vi.fn(),
}));

function subscription(feedId: number, folderId: number | null): Subscription {
    return {
        id: feedId,
        feed_id: feedId,
        folder_id: folderId,
        title: `Feed ${feedId}`,
        site_url: null,
        icon_url: null,
        position: 0,
        view_mode: null,
        health: 'ok',
    };
}

const bootstrap: Bootstrap = {
    user: { id: 1, name: 'Anna', timezone: 'Europe/Berlin', settings: {} },
    folders: [
        { id: 10, name: 'Nachrichten', position: 0, unread_indicator: 'dot' },
        { id: 11, name: 'Technik', position: 1, unread_indicator: 'count' },
        // Stored before the option existed.
        { id: 12, name: 'Alt', position: 2 },
    ],
    saved_searches: [],
    tags: [],
    subscriptions: [
        subscription(1, 10),
        subscription(2, 11),
        subscription(3, 12),
        subscription(4, null),
    ],
    counts: {
        unread: { 1: 300, 2: 5, 3: 2, 4: 1 },
        saved_searches: {},
        starred: 0,
        read_later: 0,
    },
    push: { public_key: null },
    offline: {
        unread_limit: 2000,
        saved_limit: 1000,
        read_days: 7,
        tombstone_days: 30,
    },
    server_time: '2026-12-09T12:00:00.000Z',
};

beforeEach(async () => {
    setActivePinia(createPinia());
    await db.meta.clear();
    await useNavigationStore().applyBootstrap(structuredClone(bootstrap));
});

describe('unread indicator', () => {
    it('leaves dot folders out of the total', () => {
        const navigation = useNavigationStore();

        expect(navigation.totalUnread).toBe(8);
        expect(navigation.unreadForFolder(10)).toBe(300);
    });

    it('shows a dot for a dot folder and its feeds only', () => {
        const navigation = useNavigationStore();

        expect(navigation.showsDot({ view: 'unread', folder_id: 10 })).toBe(
            true,
        );
        expect(navigation.showsDot({ view: 'unread', feed_id: 1 })).toBe(true);
        expect(navigation.showsDot({ view: 'unread', folder_id: 11 })).toBe(
            false,
        );
        expect(navigation.showsDot({ view: 'unread', folder_id: 12 })).toBe(
            false,
        );
        expect(navigation.showsDot({ view: 'unread', feed_id: 4 })).toBe(false);
        expect(navigation.showsDot({ view: 'unread' })).toBe(false);
    });
});
