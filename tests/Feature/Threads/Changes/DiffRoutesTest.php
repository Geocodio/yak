<?php

use App\Enums\TurnState;
use App\Http\Resources\ThreadDiffData;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Models\ThreadDiff;
use App\Models\ThreadDiffFile;
use App\Models\ThreadDiffRepository;
use App\Models\ThreadRepository;
use App\Models\User;
use Illuminate\Database\QueryException;

beforeEach(function () {
    $this->freezeSecond();
    $this->actingAs(User::factory()->create());
    $this->thread = Thread::factory()->create(['repo' => 'acme/app']);
});

it('answers a null diff before any turn ended', function () {
    $this->getJson(route('threads.diff.show', $this->thread))->assertOk()->assertExactJson(['diff' => null]);

    expect(ThreadDiffData::totals($this->thread))->toBeNull();
});

it('lists every repository and file and counts only what goes into pull requests', function () {
    ThreadRepository::factory()->create(['thread_id' => $this->thread->id, 'repo' => 'acme/app', 'branch' => 'yak/app', 'pull_request_url' => 'https://github.com/acme/app/pull/1']);
    ThreadRepository::factory()->changes()->create(['thread_id' => $this->thread->id, 'repo' => 'acme/lib', 'branch' => 'yak/lib', 'pull_request_url' => 'https://github.com/acme/lib/pull/2']);
    $diff = ThreadDiff::factory()->for($this->thread)->create(['base_sha' => 'base', 'head_sha' => 'head', 'files_count' => 3, 'additions' => 5, 'deletions' => 2, 'is_truncated' => true]);
    $lib = ThreadDiffRepository::factory()->create(['thread_diff_id' => $diff->id, 'repo' => 'acme/lib', 'base_sha' => 'lib-base', 'head_sha' => 'lib-head', 'files_count' => 1, 'additions' => 20, 'deletions' => 10]);
    $docs = ThreadDiffRepository::factory()->create(['thread_diff_id' => $diff->id, 'repo' => 'acme/docs', 'role' => 'context', 'base_sha' => 'docs-base', 'head_sha' => 'docs-head', 'files_count' => 7, 'additions' => 100, 'deletions' => 100, 'is_throwaway' => true]);
    $file = fn (array $attributes, ?string $state = null) => ($state === null ? ThreadDiffFile::factory() : ThreadDiffFile::factory()->{$state}())->for($diff, 'diff')->create($attributes)->id;
    $ids = [
        $file(['path' => 'c.sql'], 'tooLarge'),
        $file(['path' => 'a.php', 'old_path' => 'old.php', 'status' => 'renamed', 'additions' => 5, 'deletions' => 2]),
        $file(['path' => 'b.png', 'size_bytes' => 12], 'binary'),
        $file(['path' => 'd.ts', 'status' => 'added', 'thread_diff_repository_id' => $lib->id]),
        $file(['path' => 'e.md', 'status' => 'deleted', 'thread_diff_repository_id' => $docs->id]),
    ];
    TaskRun::factory()->create(['thread_id' => $this->thread->id, 'turn_state' => TurnState::Completed]);
    $row = fn (int $id, string $repo, string $path, ?string $oldPath, string $status, ?int $additions, ?int $deletions, bool $isBinary = false, ?int $size = null, bool $isTooLarge = false) => [
        'id' => $id, 'repo' => $repo, 'path' => $path, 'oldPath' => $oldPath, 'status' => $status, 'additions' => $additions,
        'deletions' => $deletions, 'isBinary' => $isBinary, 'sizeBytes' => $size, 'isTooLarge' => $isTooLarge,
    ];
    $repository = fn (string $repo, string $role, bool $isThrowaway, string $base, string $head, int $files, int $additions, int $deletions, ?string $branch, ?string $url) => [
        'repo' => $repo, 'role' => $role, 'isThrowaway' => $isThrowaway, 'baseSha' => $base, 'headSha' => $head, 'filesCount' => $files,
        'additions' => $additions, 'deletions' => $deletions, 'branch' => $branch, 'pullRequestUrl' => $url,
    ];

    $this->getJson(route('threads.diff.show', $this->thread))->assertOk()->assertExactJson(['diff' => [
        'baseSha' => 'base',
        'headSha' => 'head',
        'capturedAt' => now()->toIso8601String(),
        'isTruncated' => true,
        'filesCount' => 4,
        'additions' => 25,
        'deletions' => 12,
        'throwawayFilesCount' => 7,
        'isTurnRunning' => false,
        'repositories' => [
            $repository('acme/app', 'primary', false, 'base', 'head', 3, 5, 2, 'yak/app', 'https://github.com/acme/app/pull/1'),
            $repository('acme/lib', 'changes', false, 'lib-base', 'lib-head', 1, 20, 10, 'yak/lib', 'https://github.com/acme/lib/pull/2'),
            $repository('acme/docs', 'context', true, 'docs-base', 'docs-head', 7, 100, 100, null, null),
        ],
        'files' => [
            $row($ids[1], 'acme/app', 'a.php', 'old.php', 'renamed', 5, 2),
            $row($ids[2], 'acme/app', 'b.png', null, 'modified', null, null, true, 12),
            $row($ids[0], 'acme/app', 'c.sql', null, 'modified', 3, 1, isTooLarge: true),
            $row($ids[3], 'acme/lib', 'd.ts', null, 'added', 3, 1),
            $row($ids[4], 'acme/docs', 'e.md', null, 'deleted', 3, 1),
        ],
    ]]);

    expect(ThreadDiffData::totals($this->thread))->toBe(['additions' => 25, 'deletions' => 12, 'filesCount' => 11, 'pullRequestFilesCount' => 4])
        ->and($diff->fresh()->repositories->first()->files->pluck('path')->all())->toBe(['d.ts'])
        ->and(ThreadDiffFile::query()->find($ids[3])->repositoryDiff->repo)->toBe('acme/lib');

    TaskRun::factory()->create(['thread_id' => $this->thread->id, 'turn_state' => TurnState::Running]);
    $this->getJson(route('threads.diff.show', $this->thread))->assertJsonPath('diff.isTurnRunning', true);
});

it('shows the primary repository without a checkout row as having no branch', function () {
    ThreadDiff::factory()->for($this->thread)->create();

    $this->getJson(route('threads.diff.show', $this->thread))
        ->assertOk()
        ->assertJsonPath('diff.repositories.0.branch', null)
        ->assertJsonPath('diff.repositories.0.pullRequestUrl', null);
});

it('returns one file with its patch', function () {
    $diff = ThreadDiff::factory()->for($this->thread)->create();
    $file = ThreadDiffFile::factory()->for($diff, 'diff')->create(['path' => 'b.php', 'old_path' => 'a.php', 'status' => 'renamed', 'patch' => "@@ -1 +1 @@\n-a\n+b\n"]);

    $this->getJson(route('threads.diff.files.show', [$this->thread, $file->id]))->assertOk()->assertExactJson([
        'path' => 'b.php', 'oldPath' => 'a.php', 'status' => 'renamed', 'isBinary' => false, 'isTooLarge' => false, 'patch' => "@@ -1 +1 @@\n-a\n+b\n",
    ]);
});

it('does not find the file of another thread or of a replaced diff', function () {
    $other = ThreadDiffFile::factory()->create();

    $this->getJson(route('threads.diff.files.show', [$this->thread, $other->id]))->assertNotFound();

    $diff = ThreadDiff::factory()->for($this->thread)->create();
    $replaced = ThreadDiffFile::factory()->for($diff, 'diff')->create();
    $diff->delete();

    $this->getJson(route('threads.diff.files.show', [$this->thread, $replaced->id]))->assertNotFound();
});

it('keeps one diff per thread and deletes it with the thread', function () {
    ThreadDiff::factory()->for($this->thread)->withFiles(2)->create();

    expect(fn () => ThreadDiff::factory()->for($this->thread)->create())->toThrow(QueryException::class);

    $this->thread->delete();

    expect(ThreadDiff::query()->count())->toBe(0)->and(ThreadDiffFile::query()->count())->toBe(0);
});
