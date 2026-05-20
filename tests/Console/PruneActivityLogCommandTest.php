<?php

declare(strict_types=1);

use Concept7\StatamicMailerLite\Activity\ActivityLogEntry;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Carbon;

afterEach(function (): void {
    Mockery::close();
});

// D-12 — 90-day auto-prune command
it('command signature is mailerlite:prune-activity-log', function (): void {
    $this->artisan('mailerlite:prune-activity-log')
        ->assertExitCode(0);
});

it('command --days option defaults to 90', function (): void {
    seedActivityLogEntry(['submission_id' => 'y'], Carbon::now()->subDays(89));
    seedActivityLogEntry(['submission_id' => 'o'], Carbon::now()->subDays(91));

    $this->artisan('mailerlite:prune-activity-log')
        ->assertExitCode(0);

    $surviving = ActivityLogEntry::all();
    expect($surviving->contains('submission_id', 'y'))->toBeTrue();
    expect($surviving->contains('submission_id', 'o'))->toBeFalse();
});

it('command deletes rows older than --days days', function (): void {
    seedActivityLogEntry(['submission_id' => 'old-row'], Carbon::now()->subDays(10));

    $this->artisan('mailerlite:prune-activity-log', ['--days' => 5])
        ->assertExitCode(0);

    expect(ActivityLogEntry::all()->contains('submission_id', 'old-row'))->toBeFalse();
});

it('command does NOT delete rows newer than --days days', function (): void {
    seedActivityLogEntry(['submission_id' => 'fresh-row'], Carbon::now()->subDays(2));

    $this->artisan('mailerlite:prune-activity-log', ['--days' => 5])
        ->assertExitCode(0);

    expect(ActivityLogEntry::all()->contains('submission_id', 'fresh-row'))->toBeTrue();
});

it('command output reports number of deleted rows', function (): void {
    seedActivityLogEntry(['submission_id' => 'r'], Carbon::now()->subDays(100));

    $this->artisan('mailerlite:prune-activity-log', ['--days' => 90])
        ->expectsOutput('Pruned 1 activity log entries older than 90 days.')
        ->assertExitCode(0);
});

it('command returns SUCCESS exit code', function (): void {
    $this->artisan('mailerlite:prune-activity-log')
        ->assertExitCode(0);
});

it('schedule() override registers the prune command on a daily cadence (D-12)', function (): void {
    /** @var Schedule $schedule */
    $schedule = $this->app->make(Schedule::class);

    $events = collect($schedule->events());
    $found = $events->first(function ($event): bool {
        return str_contains((string) $event->command, 'mailerlite:prune-activity-log');
    });

    expect($found)->not->toBeNull();
    // Daily expression is '0 0 * * *' (midnight every day).
    expect($found->expression)->toBe('0 0 * * *');
});
