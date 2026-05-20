<?php

declare(strict_types=1);

use Concept7\StatamicMailerLite\Activity\ActivityLogEntry;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;

uses(RefreshDatabase::class);

afterEach(function (): void {
    Mockery::close();
});

// D-12 — 90-day auto-prune command
it('command signature is mailerlite:prune-activity-log', function (): void {
    $this->artisan('mailerlite:prune-activity-log')
        ->assertExitCode(0);
});

it('command --days option defaults to 90', function (): void {
    // Row at exactly 89 days old — should NOT be pruned (default 90).
    $young = ActivityLogEntry::create([
        'tenant_id' => null, 'form_handle' => 'contact', 'submission_id' => 'y',
        'status' => 'success', 'payload' => [], 'error_message' => null,
    ]);
    $young->created_at = Carbon::now()->subDays(89);
    $young->save();

    // Row at 91 days old — should be pruned.
    $old = ActivityLogEntry::create([
        'tenant_id' => null, 'form_handle' => 'contact', 'submission_id' => 'o',
        'status' => 'success', 'payload' => [], 'error_message' => null,
    ]);
    $old->created_at = Carbon::now()->subDays(91);
    $old->save();

    $this->artisan('mailerlite:prune-activity-log')
        ->assertExitCode(0);

    expect(ActivityLogEntry::query()->where('submission_id', 'y')->exists())->toBeTrue();
    expect(ActivityLogEntry::query()->where('submission_id', 'o')->exists())->toBeFalse();
});

it('command deletes rows older than --days days', function (): void {
    $row = ActivityLogEntry::create([
        'tenant_id' => null, 'form_handle' => 'contact', 'submission_id' => 'old-row',
        'status' => 'success', 'payload' => [], 'error_message' => null,
    ]);
    $row->created_at = Carbon::now()->subDays(10);
    $row->save();

    $this->artisan('mailerlite:prune-activity-log', ['--days' => 5])
        ->assertExitCode(0);

    expect(ActivityLogEntry::query()->where('submission_id', 'old-row')->exists())->toBeFalse();
});

it('command does NOT delete rows newer than --days days', function (): void {
    $row = ActivityLogEntry::create([
        'tenant_id' => null, 'form_handle' => 'contact', 'submission_id' => 'fresh-row',
        'status' => 'success', 'payload' => [], 'error_message' => null,
    ]);
    $row->created_at = Carbon::now()->subDays(2);
    $row->save();

    $this->artisan('mailerlite:prune-activity-log', ['--days' => 5])
        ->assertExitCode(0);

    expect(ActivityLogEntry::query()->where('submission_id', 'fresh-row')->exists())->toBeTrue();
});

it('command output reports number of deleted rows', function (): void {
    $row = ActivityLogEntry::create([
        'tenant_id' => null, 'form_handle' => 'contact', 'submission_id' => 'r',
        'status' => 'success', 'payload' => [], 'error_message' => null,
    ]);
    $row->created_at = Carbon::now()->subDays(100);
    $row->save();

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
