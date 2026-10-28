<?php

use App\Models\Rule;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Rules\RuleTester;
use Illuminate\Support\Facades\Queue;

test('the tester finds the recent entries the rule would match', function () {
    $user = User::factory()->create();
    $feed = Subscription::factory()->for($user)->create()->feed;
    $match = deliver($user, $feed, ['title' => 'KI im Alltag']);
    deliver($user, $feed, ['title' => 'Wetter']);
    deliver(User::factory()->create(), $feed, ['title' => 'KI bei anderen']);
    $rule = Rule::factory()->for($user)->matching('title', 'contains', 'KI')->create();

    $found = app(RuleTester::class)->matches($user->id, $rule->conditions);

    expect($found->pluck('entry_id')->all())->toBe([$match->entry_id]);
});

test('applying a rule to existing entries changes them but never notifies', function () {
    Queue::fake();
    $user = User::factory()->create();
    $feed = Subscription::factory()->for($user)->create()->feed;
    $match = deliver($user, $feed, ['title' => 'KI im Alltag']);
    $rule = Rule::factory()->for($user)->matching('title', 'contains', 'KI')
        ->doing([['type' => 'mark_read'], ['type' => 'notify_telegram']])->create();

    $changed = app(RuleTester::class)->applyToExisting($rule);

    expect($changed)->toBe(1)
        ->and($match->fresh()->is_read)->toBeTrue();
    Queue::assertNothingPushed();
});
