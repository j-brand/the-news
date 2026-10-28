<?php

use App\Services\Rules\ConditionEvaluator;
use App\Services\Rules\EntryFacts;

function facts(): EntryFacts
{
    return new EntryFacts(
        title: 'Neue KI-Modelle im Test',
        content: 'Die Forscher vergleichen große Sprachmodelle.',
        author: 'Anna Beispiel',
        url: 'https://example.org/tech/ki-test',
        feedId: 7,
        folderId: 3,
    );
}

test('each operator matches as specified', function (string $field, string $operator, mixed $value, bool $expected) {
    $result = (new ConditionEvaluator)->condition(['field' => $field, 'operator' => $operator, 'value' => $value], facts());

    expect($result)->toBe($expected);
})->with([
    'contains, case-insensitive' => ['title', 'contains', 'ki-modelle', true],
    'contains, no match' => ['title', 'contains', 'Wetter', false],
    'not_contains' => ['content', 'not_contains', 'Wetter', true],
    'not_contains, present' => ['content', 'not_contains', 'Sprachmodelle', false],
    'equals' => ['author', 'equals', 'anna beispiel', true],
    'equals, partial is no match' => ['author', 'equals', 'Anna', false],
    'starts_with' => ['url', 'starts_with', 'https://example.org/', true],
    'ends_with' => ['url', 'ends_with', '/ki-test', true],
    'regex, case-insensitive with umlauts' => ['content', 'regex', 'GROSSE|große', true],
    'regex, no match' => ['title', 'regex', '^Alte', false],
    'in, list of values' => ['author', 'in', ['Bob', 'Anna Beispiel'], true],
    'in, one per line' => ['author', 'in', "Bob\nAnna Beispiel", true],
    'not_in' => ['author', 'not_in', ['Bob'], true],
    'title_or_content looks at both' => ['title_or_content', 'contains', 'forscher', true],
    'feed in' => ['feed', 'in', [1, 7], true],
    'feed not_in' => ['feed', 'not_in', ['7'], false],
    'folder in' => ['folder', 'in', [3], true],
    'empty value never matches' => ['title', 'contains', '', false],
    'unknown operator' => ['title', 'sounds_like', 'KI', false],
]);

test('an invalid regex matches nothing and is reported as invalid', function () {
    expect((new ConditionEvaluator)->condition(['field' => 'title', 'operator' => 'regex', 'value' => '(unclosed'], facts()))->toBeFalse()
        ->and(ConditionEvaluator::isValidRegex('(unclosed'))->toBeFalse()
        ->and(ConditionEvaluator::isValidRegex('KI|AI'))->toBeTrue();
});

test('groups combine with all and any on both levels', function (string $outer, array $groups, bool $expected) {
    expect((new ConditionEvaluator)->matches(['match' => $outer, 'groups' => $groups], facts()))->toBe($expected);
})->with([
    'all groups, all conditions true' => ['all', [
        ['match' => 'all', 'conditions' => [['field' => 'title', 'operator' => 'contains', 'value' => 'KI'], ['field' => 'feed', 'operator' => 'in', 'value' => [7]]]],
    ], true],
    'all groups, one condition false' => ['all', [
        ['match' => 'all', 'conditions' => [['field' => 'title', 'operator' => 'contains', 'value' => 'KI'], ['field' => 'feed', 'operator' => 'in', 'value' => [1]]]],
    ], false],
    'group any rescues a false condition' => ['all', [
        ['match' => 'any', 'conditions' => [['field' => 'title', 'operator' => 'contains', 'value' => 'Wetter'], ['field' => 'author', 'operator' => 'contains', 'value' => 'anna']]],
    ], true],
    'outer any over a false and a true group' => ['any', [
        ['match' => 'all', 'conditions' => [['field' => 'title', 'operator' => 'contains', 'value' => 'Wetter']]],
        ['match' => 'all', 'conditions' => [['field' => 'url', 'operator' => 'contains', 'value' => '/tech/']]],
    ], true],
    'outer all over a true and a false group' => ['all', [
        ['match' => 'all', 'conditions' => [['field' => 'url', 'operator' => 'contains', 'value' => '/tech/']]],
        ['match' => 'all', 'conditions' => [['field' => 'title', 'operator' => 'contains', 'value' => 'Wetter']]],
    ], false],
    'no groups never match' => ['all', [], false],
]);
