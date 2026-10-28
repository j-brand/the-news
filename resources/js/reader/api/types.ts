/** Shapes of the `/api/v1` responses (see app/Http/Resources). */

export type EntryView = 'all' | 'unread' | 'starred' | 'later';

export type EntryField = 'read' | 'starred' | 'read_later';

export type Folder = {
    id: number;
    name: string;
    position: number;
};

export type Subscription = {
    id: number;
    feed_id: number;
    folder_id: number | null;
    title: string;
    site_url: string | null;
    icon_url: string | null;
    position: number;
    view_mode: string | null;
    health: 'ok' | 'warning' | 'error' | 'dead';
};

export type Counts = {
    /** Feed id => unread count. */
    unread: Record<string, number>;
    starred: number;
    read_later: number;
};

export type Bootstrap = {
    user: {
        name: string;
        timezone: string;
        settings: Record<string, unknown>;
    };
    folders: Folder[];
    subscriptions: Subscription[];
    counts: Counts;
    server_time: string;
};

export type Entry = {
    id: number;
    feed_id: number;
    feed_title: string;
    title: string | null;
    url: string | null;
    author: string | null;
    summary: string | null;
    thumbnail_url: string | null;
    published_at: string;
    is_read: boolean;
    is_starred: boolean;
    is_read_later: boolean;
};

export type EntryDetail = Entry & {
    content_html: string | null;
};

export type EntryPage = {
    data: Entry[];
    next_cursor: string | null;
    high_water_mark: number;
};

/** A list as the server scopes it, for listing and "mark all as read". */
export type ListScope = {
    view: EntryView;
    feed_id?: number;
    folder_id?: number;
};

export type Mutation = { id: string; client_ts: string } & (
    | { type: 'entry.set'; entry_id: number; field: EntryField; value: boolean }
    | {
          type: 'entries.mark_read';
          scope: ListScope;
          max_id: number;
          older_than_days?: number;
      }
);

export type MutationResult = {
    applied: string[];
    skipped: string[];
    counts: Counts;
};
