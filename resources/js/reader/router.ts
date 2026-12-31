import type { RouteLocationNormalizedLoaded, RouteRecordRaw } from 'vue-router';
import { createRouter, createWebHistory } from 'vue-router';
import type { EntryView as EntryViewName, ListScope } from './api/types';
import CinemaView from './views/CinemaView.vue';
import DigestView from './views/DigestView.vue';
import EntryView from './views/EntryView.vue';
import ListView from './views/ListView.vue';
import MovieView from './views/MovieView.vue';
import SearchView from './views/SearchView.vue';
import ShareView from './views/ShareView.vue';

/**
 * Each list route has a child `<name>.entry` that opens an article; folders
 * and "my feed" also `<name>.digest` for their briefing.
 */
function list(
    name: string,
    path: string,
    component: RouteRecordRaw['component'] = ListView,
    withDigest = false,
): RouteRecordRaw {
    return {
        path,
        name,
        component,
        children: [
            {
                path: 'e/:entryId(\\d+)',
                name: `${name}.entry`,
                component: EntryView,
            },
            ...(withDigest
                ? [
                      {
                          path: 'digest/:digestId(\\d+)',
                          name: `${name}.digest`,
                          component: DigestView,
                      },
                  ]
                : []),
        ],
    };
}

export const router = createRouter({
    history: createWebHistory(),
    routes: [
        { path: '/', redirect: '/r/mine' },
        list('mine', '/r/mine', ListView, true),
        list('view', '/r/:view(all|unread|starred|later)'),
        list('feed', '/r/feed/:feedId(\\d+)'),
        list('folder', '/r/folder/:folderId(\\d+)', ListView, true),
        list('saved', '/r/saved/:savedSearchId(\\d+)'),
        list('tag', '/r/tag/:tagId(\\d+)'),
        list('search', '/r/search', SearchView),
        {
            path: '/r/cinema/:tab(releases|program|watched)?',
            name: 'cinema',
            component: CinemaView,
            children: [
                {
                    path: 'm/:movieId(\\d+)',
                    name: 'cinema.movie',
                    component: MovieView,
                },
            ],
        },
        { path: '/r/share', name: 'share', component: ShareView },
        { path: '/:pathMatch(.*)*', redirect: '/r/mine' },
    ],
});

/** Name of the list route, also when an article, briefing or film of it is open. */
export function listRouteName(route: RouteLocationNormalizedLoaded): string {
    return String(route.name ?? 'view').replace(/\.(entry|digest|movie)$/, '');
}

/** "My feed", feed, folder and saved search lists show only unread entries unless "show read" is on. */
export function scopeFromRoute(
    route: RouteLocationNormalizedLoaded,
    showRead: boolean,
): ListScope {
    const view: EntryViewName = showRead ? 'all' : 'unread';

    if (listRouteName(route) === 'mine') {
        return { view, my_feed: true };
    }

    if (route.params.feedId) {
        return { view, feed_id: Number(route.params.feedId) };
    }

    if (route.params.folderId) {
        return { view, folder_id: Number(route.params.folderId) };
    }

    // Tags are an archive: read articles are part of them.
    if (route.params.tagId) {
        return { view: 'all', tag_id: Number(route.params.tagId) };
    }

    if (route.params.savedSearchId) {
        return { view, saved_search_id: Number(route.params.savedSearchId) };
    }

    return {
        view: (route.params.view as EntryViewName | undefined) ?? 'unread',
    };
}
