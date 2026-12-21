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

it('takes the project settings from the default branch, never from the branch the thread works on', function () {
    $thread = Thread::factory()->create(['settings_baseline' => null, 'settings_baseline_commit' => null, 'builds_on_existing_branch' => true, 'branch' => 'feature/cart']);
    Http::fake([...gitHubTokenFake(),
        'api.github.com/repos/acme/widgets/branches/main' => Http::response(['commit' => ['sha' => str_repeat('f', 40)]]),
        'api.github.com/repos/acme/widgets/contents/*' => Http::response('{}'),
    ]);

    app(SettingsBaseline::class)->ensure($thread);

    expect($thread->fresh()->settings_baseline)->toBe(['project' => hash('sha256', '{}')])
        ->and($thread->fresh()->settings_baseline_commit)->toBe(str_repeat('f', 40));
    Http::assertNotSent(fn ($request): bool => str_contains($request->url(), 'feature'));
});

it('counts a settings file missing on the default branch as absent', function () {
    $thread = Thread::factory()->create(['settings_baseline' => null, 'settings_baseline_commit' => null]);
    Http::fake([...gitHubTokenFake(),
        'api.github.com/repos/acme/widgets/branches/main' => Http::response(['commit' => ['sha' => str_repeat('e', 40)]]),
        'api.github.com/repos/acme/widgets/contents/*' => Http::response(['message' => 'Not Found'], 404),
    ]);

    app(SettingsBaseline::class)->ensure($thread);

    expect($thread->fresh()->settings_baseline)->toBe(['project' => 'absent']);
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

it('fills in the content of a baseline kept as a hash, from its own commit, and only when it matches', function (string $answer, int $status, ?string $stored) {
    $thread = Thread::factory()->create(['settings_baseline' => ['project' => hash('sha256', '{"a":1}')], 'settings_baseline_commit' => str_repeat('b', 40)]);
    Http::fake([...gitHubTokenFake(), 'api.github.com/repos/acme/widgets/contents/*' => Http::response($answer, $status)]);

    app(SettingsBaseline::class)->ensure($thread);

    expect($thread->fresh()->settings_baseline_content)->toBe($stored)
        ->and($thread->fresh()->settings_baseline)->toBe(['project' => hash('sha256', '{"a":1}')]);
    Http::assertSent(fn ($request): bool => str_contains($request->url(), 'ref=' . str_repeat('b', 40)));
})->with([
    'the same file' => ['{"a":1}', 200, '{"a":1}'],
    'another file' => ['{"a":2}', 200, null],
    'no answer' => ['', 502, null],
]);

it('asks GitHub for nothing when the baseline has its content or no file', function (array $baseline) {
    Http::preventStrayRequests();
    $thread = Thread::factory()->create(['settings_baseline_commit' => str_repeat('b', 40), ...$baseline]);

    app(SettingsBaseline::class)->ensure($thread);

    Http::assertNothingSent();
})->with([
    'content' => [['settings_baseline' => ['project' => hash('sha256', '{}')], 'settings_baseline_content' => '{}']],
    'no file' => [['settings_baseline' => ['project' => 'absent']]],
]);

it('counts the file as absent for a repository Yak has no GitHub name of, and asks GitHub nothing', function () {
    Repository::factory()->create(['slug' => 'local-tools', 'github_full_name' => null]);
    Http::preventStrayRequests();
    $thread = Thread::factory()->create(['repo' => 'local-tools', 'branch' => 'yak/fix', 'settings_baseline' => null]);

    app(SettingsBaseline::class)->ensure($thread);

    expect($thread->refresh()->settings_baseline)->toBe(['project' => 'absent'])
        ->and(app(SettingsBaseline::class)->branchChangesFile($thread, ['commit' => null, 'content' => null]))->toBeFalse();
});
