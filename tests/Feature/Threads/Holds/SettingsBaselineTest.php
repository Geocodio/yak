<?php

use App\Enums\ThreadKind;
use App\Models\Repository;
use App\Models\Thread;
use App\Services\Threads\Holds\SettingsBaseline;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    configureFakeGitHubApp();
    Repository::factory()->create(['slug' => 'acme/widgets', 'github_full_name' => 'acme/widgets', 'default_branch' => 'main']);
});

it('takes the project settings of a new thread on an existing branch from that branch, and counts a missing file as absent', function () {
    $thread = Thread::factory()->create(['settings_baseline' => null, 'settings_baseline_commit' => null, 'builds_on_existing_branch' => true, 'branch' => 'feature/cart']);
    Http::fake([...gitHubTokenFake(),
        'api.github.com/repos/acme/widgets/branches/feature%2Fcart' => Http::response(['commit' => ['sha' => str_repeat('e', 40)]]),
        'api.github.com/repos/acme/widgets/contents/*' => Http::response(['message' => 'Not Found'], 404),
    ]);

    app(SettingsBaseline::class)->ensure($thread);

    expect($thread->fresh()->settings_baseline)->toBe(['project' => 'absent'])
        ->and($thread->fresh()->settings_baseline_commit)->toBe(str_repeat('e', 40));
});

it('takes a thread whose agent already ran from the default branch, where the agent cannot push', function () {
    $thread = Thread::factory()->create(['settings_baseline' => null, 'settings_baseline_commit' => null, 'builds_on_existing_branch' => true, 'branch' => 'feature/cart', 'runner_started_at' => now()]);
    Http::fake([...gitHubTokenFake(),
        'api.github.com/repos/acme/widgets/branches/main' => Http::response(['commit' => ['sha' => str_repeat('f', 40)]]),
        'api.github.com/repos/acme/widgets/contents/*' => Http::response('{}'),
    ]);

    app(SettingsBaseline::class)->ensure($thread);

    expect($thread->fresh()->settings_baseline)->toBe(['project' => hash('sha256', '{}')]);
    Http::assertNotSent(fn ($request): bool => str_contains($request->url(), 'feature'));
});

it('stores nothing when GitHub does not answer', function () {
    $thread = Thread::factory()->create(['settings_baseline' => null, 'settings_baseline_commit' => null]);
    Http::fake([...gitHubTokenFake(), 'api.github.com/*' => Http::response([], 500)]);

    expect(fn () => app(SettingsBaseline::class)->ensure($thread))->toThrow(RuntimeException::class)
        ->and($thread->fresh()->settings_baseline)->toBeNull();
});

it('keeps the baseline of a research child in its parent sandbox on the parent', function () {
    $parent = Thread::factory()->create(['settings_baseline' => null, 'settings_baseline_commit' => null, 'sandbox_container' => 'yak-thread-parent']);
    $child = Thread::factory()->child($parent)->create(['kind' => ThreadKind::Research, 'sandbox_container' => 'yak-thread-parent', 'settings_baseline' => null]);
    Http::fake([...gitHubTokenFake(),
        'api.github.com/repos/acme/widgets/branches/main' => Http::response(['commit' => ['sha' => str_repeat('a', 40)]]),
        'api.github.com/repos/acme/widgets/contents/*' => Http::response(['message' => 'Not Found'], 404),
    ]);

    app(SettingsBaseline::class)->ensure($child);

    expect($parent->fresh()->settings_baseline)->toBe(['project' => 'absent'])
        ->and($child->fresh()->settings_baseline)->toBeNull();
});
