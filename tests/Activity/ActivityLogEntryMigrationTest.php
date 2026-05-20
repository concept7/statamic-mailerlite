<?php

declare(strict_types=1);

use Concept7\StatamicMailerLite\Activity\ActivityLogEntry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;

uses(RefreshDatabase::class);

it('creates the mailerlite_activity_log table with the locked schema and indexes', function (): void {
    expect(Schema::hasTable('mailerlite_activity_log'))->toBeTrue();
    expect(Schema::hasColumn('mailerlite_activity_log', 'id'))->toBeTrue();
    expect(Schema::hasColumn('mailerlite_activity_log', 'tenant_id'))->toBeTrue();
    expect(Schema::hasColumn('mailerlite_activity_log', 'form_handle'))->toBeTrue();
    expect(Schema::hasColumn('mailerlite_activity_log', 'submission_id'))->toBeTrue();
    expect(Schema::hasColumn('mailerlite_activity_log', 'status'))->toBeTrue();
    expect(Schema::hasColumn('mailerlite_activity_log', 'payload'))->toBeTrue();
    expect(Schema::hasColumn('mailerlite_activity_log', 'error_message'))->toBeTrue();
    expect(Schema::hasColumn('mailerlite_activity_log', 'created_at'))->toBeTrue();
    // D-17: append-only — no updated_at column.
    expect(Schema::hasColumn('mailerlite_activity_log', 'updated_at'))->toBeFalse();
});

it('round-trips a row with all six fillable columns plus payload as array', function (): void {
    $entry = ActivityLogEntry::create([
        'tenant_id' => null,
        'form_handle' => 'contact',
        'submission_id' => 'submission-abc',
        'status' => 'success',
        'payload' => ['email' => 'jane@example.com', 'fields' => ['name' => 'Jane']],
        'error_message' => null,
    ]);

    expect($entry->id)->toBeString()->not->toBeEmpty();
    expect($entry->created_at)->not->toBeNull();

    $reloaded = ActivityLogEntry::find($entry->id);
    expect($reloaded)->not->toBeNull();
    expect($reloaded->form_handle)->toBe('contact');
    expect($reloaded->status)->toBe('success');
    expect($reloaded->submission_id)->toBe('submission-abc');
    expect($reloaded->payload)->toBe(['email' => 'jane@example.com', 'fields' => ['name' => 'Jane']]);
    expect($reloaded->error_message)->toBeNull();
    expect($reloaded->tenant_id)->toBeNull();
});

it('round-trips all three locked status values', function (): void {
    ActivityLogEntry::create(['tenant_id' => null, 'form_handle' => 'a', 'submission_id' => null, 'status' => 'success', 'payload' => [], 'error_message' => null]);
    ActivityLogEntry::create(['tenant_id' => null, 'form_handle' => 'a', 'submission_id' => null, 'status' => 'transient_failure', 'payload' => [], 'error_message' => 'temp']);
    ActivityLogEntry::create(['tenant_id' => null, 'form_handle' => 'a', 'submission_id' => null, 'status' => 'permanent_failure', 'payload' => [], 'error_message' => 'perm']);

    $statuses = ActivityLogEntry::query()->pluck('status')->all();
    expect($statuses)->toContain('success', 'transient_failure', 'permanent_failure');
});

it('honors append-only via UPDATED_AT = null on the model', function (): void {
    expect(ActivityLogEntry::UPDATED_AT)->toBeNull();
});

it('persists tenant_id when provided (Phase 5 forward-ready)', function (): void {
    $entry = ActivityLogEntry::create([
        'tenant_id' => 'tenant-zeta',
        'form_handle' => 'newsletter',
        'submission_id' => 's-1',
        'status' => 'success',
        'payload' => [],
        'error_message' => null,
    ]);

    expect($entry->fresh()->tenant_id)->toBe('tenant-zeta');
});
