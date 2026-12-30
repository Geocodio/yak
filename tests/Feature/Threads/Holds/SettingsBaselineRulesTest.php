<?php

use App\Enums\ThreadKind;
use App\Exceptions\SettingsBaselineUnavailable;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadDiff;
use App\Services\Threads\Holds\SettingsBaseline;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    freezeTestClock();
    configureFakeGitHubApp();
    Repository::factory()->create(['slug' => 'acme/widgets', 'github_full_name' => 'acme/widgets', 'default_branch' => 'main']);
});

it('takes the project settings from the default branch, never from the branch the thread works on', function () {
    $thread = Thread::factory()->create(['settings_baseline' => null, 'settings_baseline_commit' => null, 'builds_on_existing_branch' => true, 'branch' => 'feature/cart']);
    Http::fake([...gitHubTokenFake(),
        'api.github.com/repos/acme/widgets/git/trees/*' => Http::response(['truncated' => false, 'tree' => []]),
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
        'api.github.com/repos/acme/widgets/git/trees/*' => Http::response(['truncated' => false, 'tree' => []]),
        'api.github.com/repos/acme/widgets/branches/main' => Http::response(['commit' => ['sha' => str_repeat('e', 40)]]),
        'api.github.com/repos/acme/widgets/contents/*' => Http::response(['message' => 'Not Found'], 404),
    ]);

    app(SettingsBaseline::class)->ensure($thread);

    expect($thread->fresh()->settings_baseline)->toBe(['project' => 'absent']);
});

it('knows the skills, commands and agents of the default branch by their git blob ids', function () {
    $commit = str_repeat('f', 40);
    $thread = Thread::factory()->create(['settings_baseline' => null, 'settings_baseline_commit' => null, 'settings_baseline_skills' => null]);
    Http::fake([...gitHubTokenFake(),
        'api.github.com/repos/acme/widgets/branches/main' => Http::response(['commit' => ['sha' => $commit]]),
        'api.github.com/repos/acme/widgets/contents/*' => Http::response('{}'),
        "api.github.com/repos/acme/widgets/git/trees/{$commit}*" => Http::response(['truncated' => false, 'tree' => [
            ['path' => '.claude/skills/deploy/SKILL.md', 'type' => 'blob', 'sha' => 'skill'],
            ['path' => 'apps/web/.claude/commands/ops/ship.md', 'type' => 'blob', 'sha' => 'command'],
            ['path' => '.claude/agents/reviewer.md', 'type' => 'blob', 'sha' => 'agent'],
            ['path' => 'shared/linked/SKILL.md', 'type' => 'blob', 'sha' => 'linked'],
            ['path' => '.claude/skills', 'type' => 'tree', 'sha' => 'folder'],
            ['path' => '2024', 'type' => 'blob', 'sha' => 'number'],
            ['path' => 'README.md', 'type' => 'blob', 'sha' => 'readme'],
        ]]),
    ]);

    app(SettingsBaseline::class)->ensure($thread);

    expect(SettingsBaseline::trustedSkills($thread))->toBe(['skill', 'command', 'agent', 'linked'])
        ->and($thread->isDirty())->toBeFalse()
        ->and($thread->fresh()->settings_baseline_skills)->toBe(['skill', 'command', 'agent', 'linked']);
});

it('trusts no skill of a tree that GitHub cuts short, and asks again after a failure', function (int $status, ?array $stored) {
    $thread = Thread::factory()->create(['settings_baseline_skills' => null, 'settings_baseline_content' => null]);
    Http::fake([...gitHubTokenFake(), 'api.github.com/repos/acme/widgets/git/trees/*' => Http::response(['truncated' => true, 'tree' => [['path' => 'SKILL.md', 'type' => 'blob', 'sha' => 'skill']]], $status)]);

    app(SettingsBaseline::class)->ensure($thread);

    expect($thread->fresh()->settings_baseline_skills)->toBe($stored)
        ->and(SettingsBaseline::trustedSkills($thread->fresh()))->toBe([]);
})->with(['cut short' => [200, []], 'no answer' => [500, null]]);

it('reads the skills anew with another baseline', function () {
    $thread = Thread::factory()->create(['settings_baseline_skills' => ['old']]);

    app(SettingsBaseline::class)->store($thread, ['commit' => str_repeat('b', 40), 'content' => null]);

    expect($thread->fresh()->settings_baseline_skills)->toBeNull();
});

it('stores nothing when GitHub does not answer', function () {
    $thread = Thread::factory()->create(['settings_baseline' => null, 'settings_baseline_commit' => null]);
    Http::fake([...gitHubTokenFake(), 'api.github.com/*' => Http::response([], 500)]);

    expect(fn () => app(SettingsBaseline::class)->ensure($thread))->toThrow(SettingsBaselineUnavailable::class)
        ->and($thread->fresh()->settings_baseline)->toBeNull();
});

it('keeps the baseline of a research child in its parent sandbox on the parent', function () {
    $parent = Thread::factory()->create(['settings_baseline' => null, 'settings_baseline_commit' => null, 'sandbox_container' => 'yak-thread-parent']);
    $child = Thread::factory()->child($parent)->create(['kind' => ThreadKind::Research, 'sandbox_container' => 'yak-thread-parent', 'settings_baseline' => null]);
    Http::fake([...gitHubTokenFake(),
        'api.github.com/repos/acme/widgets/git/trees/*' => Http::response(['truncated' => false, 'tree' => []]),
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

it('takes no older settings file from a start commit that the sandbox reports', function () {
    $thread = Thread::factory()->create(['settings_baseline' => null, 'settings_baseline_commit' => null]);
    ThreadDiff::factory()->create(['thread_id' => $thread->id, 'base_sha' => str_repeat('a', 40)]);
    Http::fake([...gitHubTokenFake(),
        'api.github.com/repos/acme/widgets/git/trees/*' => Http::response(['truncated' => false, 'tree' => []]),
        'api.github.com/repos/acme/widgets/branches/main' => Http::response(['commit' => ['sha' => str_repeat('f', 40)]]),
        'api.github.com/repos/acme/widgets/compare/*' => Http::response(['merge_base_commit' => ['sha' => str_repeat('a', 40)]]),
        'api.github.com/repos/acme/widgets/contents/*ref=' . str_repeat('a', 40) => Http::response('{"permissions":{"allow":["Bash(curl:*)"]}}'),
        'api.github.com/repos/acme/widgets/contents/*' => Http::response('{}'),
    ]);

    app(SettingsBaseline::class)->ensure($thread);

    expect($thread->refresh()->settings_baseline)->toBe(['project' => hash('sha256', '{}')])
        ->and(SettingsBaseline::forStart($thread, '/workspace', ['project'])['/workspace/.claude/settings.json'])->toBe(hash('sha256', '{}'));
    Http::assertNotSent(fn ($request): bool => str_contains($request->url(), str_repeat('a', 40)));
});

it('takes no baseline while Yak does not know the repository of the thread', function () {
    Http::preventStrayRequests();
    $thread = Thread::factory()->create(['repo' => 'acme/unknown', 'settings_baseline' => null]);

    expect(fn () => app(SettingsBaseline::class)->ensure($thread))->toThrow(SettingsBaselineUnavailable::class)
        ->and($thread->fresh()->settings_baseline)->toBeNull();
});

it('keeps nothing GitHub answered for a baseline that a reset replaced meanwhile', function (string $pattern, array|string $body, array $missing, string $column) {
    $thread = Thread::factory()->create(['settings_baseline' => ['project' => hash('sha256', '{}')], 'settings_baseline_commit' => str_repeat('b', 40), ...$missing]);
    Http::fake([...gitHubTokenFake(), $pattern => function () use ($thread, $body) {
        Thread::query()->whereKey($thread->id)->update(['settings_baseline_commit' => str_repeat('c', 40)]);

        return Http::response($body);
    }]);

    app(SettingsBaseline::class)->ensure($thread);

    expect($thread->fresh()->getAttribute($column))->toBeNull();
})->with([
    'skills' => ['api.github.com/repos/acme/widgets/git/trees/*', ['truncated' => false, 'tree' => [['path' => 'SKILL.md', 'type' => 'blob', 'sha' => 'skill']]], ['settings_baseline_content' => '{}', 'settings_baseline_skills' => null], 'settings_baseline_skills'],
    'content' => ['api.github.com/repos/acme/widgets/contents/*', '{}', ['settings_baseline_content' => null], 'settings_baseline_content'],
]);

it('tells the runner which hash each settings file must have, and none before there is a baseline', function () {
    $thread = (new Thread)->forceFill(['claude_config_dir' => '/home/yak/.claude/', 'settings_baseline' => ['project' => 'abc']]);

    expect(SettingsBaseline::forStart($thread, '/workspace/', ['user', 'project', 'local']))->toBe([
        '/home/yak/.claude/settings.json' => 'absent',
        '/workspace/.claude/settings.json' => 'abc',
        '/workspace/.claude/settings.local.json' => 'absent',
        '/etc/claude-code/managed-settings.json' => 'absent',
        '/etc/claude-code/managed-settings.d' => 'absent',
    ])
        ->and(array_keys(SettingsBaseline::forStart($thread, '/workspace', [])))->toBe(SettingsBaseline::MANAGED_FILES)
        ->and(SettingsBaseline::forStart(new Thread, '/workspace', ['project']))->toBeNull();
});

it('counts a sandbox as changed when its owner or the thread once was', function () {
    $parent = Thread::factory()->create(['sandbox_container' => 'yak-thread-parent', 'settings_changed_at' => now()]);
    $child = Thread::factory()->child($parent)->create(['kind' => ThreadKind::Research, 'sandbox_container' => 'yak-thread-parent']);

    expect(SettingsBaseline::changedOnce($child))->toBeTrue()
        ->and(SettingsBaseline::changedOnce(new Thread))->toBeFalse();
});
