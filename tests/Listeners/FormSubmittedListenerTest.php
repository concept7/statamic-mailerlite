<?php

declare(strict_types=1);

use Concept7\StatamicMailerLite\Listeners\FormSubmittedListener;
use Illuminate\Contracts\Queue\ShouldQueue;
use Statamic\Contracts\Forms\Submission;
use Statamic\Events\FormSubmitted;

afterEach(function (): void {
    Mockery::close();
});

it('calls set ip_address with request()->ip() on the submission', function (): void {
    $submission = Mockery::mock(Submission::class);
    $submission->shouldReceive('set')
        ->once()
        ->with('ip_address', Mockery::any()) // request()->ip() may be null/string in test context
        ->andReturnSelf();

    $event = new FormSubmitted($submission);

    (new FormSubmittedListener)->handle($event);
});

it('does not call save on the submission (avoid double-dispatch of SubmissionCreated)', function (): void {
    $submission = Mockery::mock(Submission::class);
    $submission->shouldReceive('set')->andReturnSelf();
    $submission->shouldNotReceive('save');

    $event = new FormSubmitted($submission);

    (new FormSubmittedListener)->handle($event);
});

it('is a final class and does NOT implement ShouldQueue (must run synchronously)', function (): void {
    $reflection = new ReflectionClass(FormSubmittedListener::class);

    expect($reflection->isFinal())->toBeTrue();
    expect($reflection->implementsInterface(ShouldQueue::class))->toBeFalse();
});

it('exposes handle as the only public method', function (): void {
    $reflection = new ReflectionClass(FormSubmittedListener::class);
    $publicMethods = array_filter(
        $reflection->getMethods(ReflectionMethod::IS_PUBLIC),
        fn (ReflectionMethod $m): bool => ! $m->isConstructor(),
    );
    $names = array_values(array_map(fn (ReflectionMethod $m): string => $m->getName(), $publicMethods));
    expect($names)->toBe(['handle']);
});

it('handle() takes a single FormSubmitted parameter and returns void', function (): void {
    $method = new ReflectionMethod(FormSubmittedListener::class, 'handle');
    $params = $method->getParameters();
    expect($params)->toHaveCount(1);
    expect((string) $params[0]->getType())->toBe(FormSubmitted::class);
    expect((string) $method->getReturnType())->toBe('void');
});
