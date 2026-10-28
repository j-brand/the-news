<?php

namespace App\Services\Archive;

use App\Models\User;
use App\Models\UserEntry;
use App\Support\Url;

/**
 * Exports saved entries (starred, read later, tagged) as Google Reader JSON
 * (importable by Inoreader and by this app) or as one readable HTML file.
 * Both write directly to the output, chunk by chunk.
 */
class ArchiveExporter
{
    public function __construct(private readonly SavedEntries $saved) {}

    public function writeJson(User $user): void
    {
        echo '{"direction":"ltr","id":"user/-/state/com.google/starred","title":'
            .json_encode(__('Saved articles')).',"updated":'.now()->getTimestamp().',"items":[';

        $first = true;

        foreach ($this->saved->each($user) as ['row' => $row, 'tags' => $tags]) {
            $entry = $row->entry;
            $categories = array_merge(
                $row->is_starred ? [GoogleReaderFormat::STARRED] : [],
                $row->is_read ? [GoogleReaderFormat::READ] : [],
                $row->is_read_later ? [GoogleReaderFormat::READ_LATER] : [],
                array_map(fn (string $tag) => GoogleReaderFormat::LABEL_PREFIX.$tag, $tags),
            );

            echo ($first ? '' : ',').json_encode(array_filter([
                'id' => $entry->guid,
                'title' => $entry->title,
                'published' => $entry->published_at->getTimestamp(),
                'author' => $entry->author,
                'canonical' => $entry->url !== null ? [['href' => $entry->url]] : null,
                'alternate' => $entry->url !== null ? [['href' => $entry->url, 'type' => 'text/html']] : null,
                'categories' => $categories,
                'content' => ['direction' => 'ltr', 'content' => $entry->full_html ?? $entry->content_html ?? ''],
                'origin' => array_filter([
                    'streamId' => Url::isHttp($entry->feed->url) ? 'feed/'.$entry->feed->url : null,
                    'title' => $entry->feed->displayTitle(),
                    'htmlUrl' => $entry->feed->site_url,
                ]),
            ], fn (mixed $value) => $value !== null), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

            $first = false;
        }

        echo ']}';
    }

    public function writeHtml(User $user): void
    {
        echo '<!DOCTYPE html><html lang="de"><head><meta charset="utf-8">'
            .'<meta name="viewport" content="width=device-width, initial-scale=1">'
            .'<title>'.e(__('Saved articles')).'</title>'
            .'<style>body{font:17px/1.6 system-ui,sans-serif;max-width:48rem;margin:2rem auto;padding:0 1rem;color:#222}'
            .'article{border-top:1px solid #ddd;padding:1.5rem 0}img,video{max-width:100%;height:auto}'
            .'.meta{color:#666;font-size:.9em}.tags span{background:#eee;border-radius:1em;padding:0 .6em;margin-right:.3em}</style>'
            .'</head><body><h1>'.e(__('Saved articles')).'</h1><p class="meta">'
            .e(__('Exported on :date', ['date' => now()->timezone($user->timezone ?: config('app.timezone'))->format('d.m.Y H:i')])).'</p>';

        $this->writeTableOfContents($user);

        foreach ($this->saved->each($user) as ['row' => $row, 'tags' => $tags]) {
            $entry = $row->entry;
            $title = e($entry->title ?? __('(no title)'));
            $flags = $this->flags($row);

            // Content was sanitized when it was stored.
            echo '<article id="entry-'.$entry->id.'"><h2>'
                .($entry->url !== null ? '<a href="'.e($entry->url).'">'.$title.'</a>' : $title).'</h2>'
                .'<p class="meta">'.e($entry->feed->displayTitle()).' · '
                .e($entry->published_at->timezone($user->timezone ?: config('app.timezone'))->format('d.m.Y H:i'))
                .($flags !== [] ? ' · '.e(implode(', ', $flags)) : '').'</p>'
                .($tags !== [] ? '<p class="tags">'.implode('', array_map(fn ($t) => '<span>'.e($t).'</span>', $tags)).'</p>' : '')
                .($entry->full_html ?? $entry->content_html ?? '')
                .'</article>';
        }

        echo '</body></html>';
    }

    /**
     * @return list<string>
     */
    private function flags(UserEntry $row): array
    {
        return array_values(array_filter([
            $row->is_starred ? self::text('Starred') : null,
            $row->is_read_later ? self::text('Read later') : null,
        ]));
    }

    private static function text(string $key): string
    {
        $text = __($key);

        return is_string($text) ? $text : $key;
    }

    /**
     * Starred, read later and each tag, linking to the articles below (first
     * pass over titles only, so it stays small).
     */
    private function writeTableOfContents(User $user): void
    {
        $sections = [];

        foreach ($this->saved->each($user) as ['row' => $row, 'tags' => $tags]) {
            $link = '<li><a href="#entry-'.$row->entry_id.'">'.e($row->entry->title ?? __('(no title)')).'</a></li>';

            foreach ([...$this->flags($row), ...$tags] as $section) {
                $sections[$section][] = $link;
            }
        }

        if ($sections === []) {
            return;
        }

        echo '<nav><h2>'.e(__('Contents')).'</h2>';

        foreach ($sections as $name => $links) {
            echo '<h3>'.e((string) $name).'</h3><ul>'.implode('', $links).'</ul>';
        }

        echo '</nav>';
    }
}
