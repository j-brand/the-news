import Dexie from 'dexie';
import { expect, it } from 'vite-plus/test';

it('gives rows stored before ratings, the player and verdicts existed empty ones', async () => {
    const old = new Dexie('the-news');
    old.version(2).stores({
        entries: 'id, [published_at+id], feed_id',
        outbox: '++seq',
        meta: 'key',
    });
    await old.table('entries').put({
        id: 1,
        feed_id: 1,
        published_at: '2026-10-28T10:00:00Z',
        tag_ids: [],
        saved_search_ids: [],
    });
    old.close();

    const { db } = await import('./schema');

    expect(await db.entries.get(1)).toMatchObject({
        story_id: null,
        relevance: null,
        topic: null,
        ai_summary: null,
        audio: null,
        feedback: null,
    });
});
