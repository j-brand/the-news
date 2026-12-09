<?php

namespace App\Services\Rules;

/**
 * Evaluates a two-level condition tree: groups combined with all/any, each
 * group's conditions combined with all/any. Text comparisons ignore case.
 */
class ConditionEvaluator
{
    public const array TEXT_FIELDS = ['title', 'content', 'title_or_content', 'author', 'url'];

    public const array ID_FIELDS = ['feed', 'folder'];

    public const array TEXT_OPERATORS = ['contains', 'not_contains', 'equals', 'starts_with', 'ends_with', 'regex', 'in', 'not_in'];

    public const array ID_OPERATORS = ['in', 'not_in'];

    /** Set by Claude after delivery (see EntryEnricher); rules using them run afterwards. */
    public const array AI_FIELDS = ['relevance', 'topic'];

    public const array RELEVANCE_OPERATORS = ['gte', 'lte', 'equals'];

    public const array TOPIC_OPERATORS = ['in', 'not_in'];

    /**
     * @param  array{match?: string, groups?: list<array{match?: string, conditions?: list<array{field?: string, operator?: string, value?: mixed}>}>}  $tree
     */
    public function matches(array $tree, EntryFacts $facts): bool
    {
        $groups = $tree['groups'] ?? [];

        if ($groups === []) {
            return false;
        }

        return $this->combine(
            $tree['match'] ?? 'all',
            array_map(fn (array $group) => fn () => $this->group($group, $facts), $groups),
        );
    }

    /**
     * @param  array{field?: string, operator?: string, value?: mixed}  $condition
     */
    public function condition(array $condition, EntryFacts $facts): bool
    {
        $field = $condition['field'] ?? '';
        $operator = $condition['operator'] ?? '';
        $value = $condition['value'] ?? null;

        if ($field === 'relevance') {
            return $this->relevance($operator, $value, $facts->relevance);
        }

        if ($field === 'topic') {
            // Not rated (yet): neither "is one of" nor "is none of" applies.
            if ($facts->topic === null) {
                return false;
            }

            $found = in_array(mb_strtolower($facts->topic), self::list($value), true);

            return match ($operator) {
                'in' => $found,
                'not_in' => ! $found,
                default => false,
            };
        }

        if (in_array($field, self::ID_FIELDS, true)) {
            $id = $field === 'feed' ? $facts->feedId : $facts->folderId;
            $ids = array_map(intval(...), is_array($value) ? $value : [$value]);

            return match ($operator) {
                'in' => in_array($id, $ids, true),
                'not_in' => ! in_array($id, $ids, true),
                default => false,
            };
        }

        $text = mb_strtolower(match ($field) {
            'title' => $facts->title,
            'content' => $facts->content,
            'title_or_content' => $facts->title."\n".$facts->content,
            'author' => $facts->author,
            'url' => $facts->url,
            default => '',
        });

        if ($operator === 'regex') {
            return is_string($value) && $value !== '' && @preg_match(self::regex($value), $text) === 1;
        }

        if ($operator === 'in' || $operator === 'not_in') {
            $found = in_array($text, self::list($value), true);

            return $operator === 'in' ? $found : ! $found;
        }

        $needle = mb_strtolower(trim(is_scalar($value) ? (string) $value : ''));

        // An empty value would match everything (or nothing); treat the condition as not met.
        if ($needle === '') {
            return false;
        }

        return match ($operator) {
            'contains' => str_contains($text, $needle),
            'not_contains' => ! str_contains($text, $needle),
            'equals' => $text === $needle,
            'starts_with' => str_starts_with($text, $needle),
            'ends_with' => str_ends_with($text, $needle),
            default => false,
        };
    }

    /**
     * Whether a condition tree looks at a field set by Claude.
     *
     * @param  array{match?: string, groups?: list<array{match?: string, conditions?: list<array{field?: string, operator?: string, value?: mixed}>}>}  $tree
     */
    public static function usesAiFields(array $tree): bool
    {
        foreach ($tree['groups'] ?? [] as $group) {
            foreach ($group['conditions'] ?? [] as $condition) {
                if (in_array($condition['field'] ?? null, self::AI_FIELDS, true)) {
                    return true;
                }
            }
        }

        return false;
    }

    private function relevance(string $operator, mixed $value, ?int $relevance): bool
    {
        if ($relevance === null || ! is_numeric($value)) {
            return false;
        }

        $threshold = (int) $value;

        return match ($operator) {
            'gte' => $relevance >= $threshold,
            'lte' => $relevance <= $threshold,
            'equals' => $relevance === $threshold,
            default => false,
        };
    }

    public static function isValidRegex(string $pattern): bool
    {
        return @preg_match(self::regex($pattern), '') !== false;
    }

    /**
     * User patterns are written without delimiters and match case-insensitively.
     */
    private static function regex(string $pattern): string
    {
        return '~'.str_replace('~', '\~', $pattern).'~iu';
    }

    /**
     * `in` values: a list, or one value per line / comma.
     *
     * @return list<string>
     */
    private static function list(mixed $value): array
    {
        $items = is_array($value) ? $value : preg_split('/[\n,]/', is_scalar($value) ? (string) $value : '');

        return array_values(array_filter(
            array_map(fn (mixed $item) => mb_strtolower(trim(is_scalar($item) ? (string) $item : '')), $items ?: []),
            fn (string $item) => $item !== '',
        ));
    }

    /**
     * @param  array{match?: string, conditions?: list<array{field?: string, operator?: string, value?: mixed}>}  $group
     */
    private function group(array $group, EntryFacts $facts): bool
    {
        $conditions = $group['conditions'] ?? [];

        if ($conditions === []) {
            return false;
        }

        return $this->combine(
            $group['match'] ?? 'all',
            array_map(fn (array $condition) => fn () => $this->condition($condition, $facts), $conditions),
        );
    }

    /**
     * Short-circuiting all/any over lazily evaluated results.
     *
     * @param  list<callable(): bool>  $checks
     */
    private function combine(string $match, array $checks): bool
    {
        foreach ($checks as $check) {
            $result = $check();

            if ($match === 'any' && $result) {
                return true;
            }

            if ($match !== 'any' && ! $result) {
                return false;
            }
        }

        return $match !== 'any';
    }
}
