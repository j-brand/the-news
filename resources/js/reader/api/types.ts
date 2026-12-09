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
    view_mode: ViewMode | null;
    health: 'ok' | 'warning' | 'error' | 'dead';
};

export type SearchFilters = {
    feed_id?: number;
    folder_id?: number;
    max_age_days?: number;
};

export type SavedSearch = {
    id: number;
    name: string;
    query: string;
    position: number;
} & SearchFilters;

export type Tag = {
    /** Negative for tags created offline that the server does not know yet. */
    id: number;
    name: string;
    color: string | null;
};

export type Counts = {
    /** Feed id => unread count. */
    unread: Record<string, number>;
    /** Saved search id => unread count. */
    saved_searches: Record<string, number>;
    /** Tag id => number of articles (read or not). */
    tags?: Record<string, number>;
    starred: number;
    read_later: number;
};

export type Bootstrap = {
    user: {
        id: number;
        name: string;
        timezone: string;
        settings: Record<string, unknown>;
    };
    folders: Folder[];
    saved_searches: SavedSearch[];
    tags: Tag[];
    subscriptions: Subscription[];
    counts: Counts;
    push: {
        /** VAPID key for PushManager.subscribe(); null when not configured. */
        public_key: string | null;
    };
    offline: {
        unread_limit: number;
        saved_limit: number;
        read_days: number;
        tombstone_days: number;
    };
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
    read_changed_at: string | null;
    content_rev: number;
    tag_ids: number[];
};

export type EntryDetail = Entry & {
    content_html: string | null;
    has_full_text: boolean;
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
    saved_search_id?: number;
    tag_id?: number;
};

export type Mutation = { id: string; client_ts: string } & (
    | { type: 'entry.set'; entry_id: number; field: EntryField; value: boolean }
    | { type: 'entry.tag'; entry_id: number; tag: string }
    | { type: 'entry.untag'; entry_id: number; tag_id?: number; tag?: string }
    | { type: 'link.save'; url: string; title?: string }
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

/** One row of `GET /sync`: the state of an entry, without content. */
export type EntryState = Pick<
    Entry,
    | 'id'
    | 'feed_id'
    | 'published_at'
    | 'is_read'
    | 'is_starred'
    | 'is_read_later'
    | 'read_changed_at'
    | 'content_rev'
    | 'tag_ids'
> & {
    saved_search_ids: number[];
    /** False: the entry no longer belongs on the device. */
    offline: boolean;
};

export type SyncPage = {
    states: EntryState[];
    next_page: string | null;
    cursor: string;
    high_water_mark: number;
    /** Only on the last page. */
    bootstrap?: Bootstrap;
    /** Last page of an incremental sync: entries removed on the server. */
    deleted?: number[];
};

export type SearchPage = {
    data: Entry[];
    next_page: number | null;
};

export type ViewMode = 'list' | 'magazine' | 'cards';

/** A feed found for a pasted address; the token proves the server found it. */
export type FeedCandidate = {
    title: string | null;
    url: string;
    type: string;
    token: string;
    /** Only for feed search results. */
    description: string | null;
    website: string | null;
    subscribers: number | null;
    /** Image proxy URL. */
    icon: string | null;
};
