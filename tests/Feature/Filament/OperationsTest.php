<?php

use App\Filament\Resources\FailedJobs\Pages\ListFailedJobs;
use App\Filament\Widgets\OperationsOverview;
use App\Models\FailedJob;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;

function adminUser(): User
{
    $user = User::factory()->create();
    $user->forceFill(['is_admin' => true])->save();

    return $user;
}

function failedJob(): FailedJob
{
    DB::table('failed_jobs')->insert([
        'uuid' => (string) Str::uuid(),
        'connection' => 'database',
        'queue' => 'fetch',
        'payload' => json_encode(['displayName' => 'App\\Jobs\\FetchFeedJob', 'job' => 'x', 'data' => []]),
        'exception' => "RuntimeException: Verbindung abgebrochen\n#0 stack",
        'failed_at' => now(),
    ]);

    return FailedJob::query()->latest('id')->firstOrFail();
}

test('operations pages and widget are for admins only', function (bool $isAdmin, int $status) {
    $user = User::factory()->create();
    $user->forceFill(['is_admin' => $isAdmin])->save();
    $this->actingAs($user);

    $this->get('/admin/failed-jobs')->assertStatus($status);
    expect(OperationsOverview::canView())->toBe($isAdmin);
})->with(['admin' => [true, 200], 'regular user' => [false, 403]]);

test('failed jobs show their job and reason and can be deleted', function () {
    $this->actingAs(adminUser());
    $job = failedJob();

    Livewire::test(ListFailedJobs::class)
        ->assertSee('FetchFeedJob')
        ->assertSee('RuntimeException: Verbindung abgebrochen')
        ->callAction(TestAction::make('forget')->table($job));

    expect(FailedJob::query()->count())->toBe(0);
});

test('the dashboard reports failed jobs and a stale scheduler', function () {
    $this->actingAs(adminUser());
    failedJob();

    Livewire::test(OperationsOverview::class)
        ->assertSeeInOrder([__('Failed jobs (24 h)'), '1'])
        ->assertSee(__('never'));
});
