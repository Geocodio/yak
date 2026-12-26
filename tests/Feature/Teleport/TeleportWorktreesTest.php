<?php

use App\Enums\ThreadSandboxState;
use App\Exceptions\SandboxCommandFailed;
use App\Models\Repository;
use App\Models\Teleport;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\ThreadSecret;
use App\Services\Teleport\DownManifestBuilder;
use App\Services\Teleport\TeleportWorktrees;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\WipPreserver;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Tests\Support\LocalGitSandboxManager;

const MOVED_WORKTREE = '.claude/worktrees/agent-a1';

beforeEach(function () {
    $this->tempDir = sys_get_temp_dir() . '/yak-worktrees-' . uniqid();
    mkdir($this->tempDir, 0777, true);
    $this->git = LocalGitSandboxManager::withRepository($this->tempDir);
    app()->instance(SandboxManager::class, $this->git);
    Repository::factory()->create(['slug' => 'acme/widgets', 'github_full_name' => 'acme/widgets']);
    $this->thread = Thread::factory()->create(['repo' => 'acme/widgets', 'branch' => $this->git->branch, 'sandbox_state' => ThreadSandboxState::Running]);
    ThreadRepository::factory()->create(['thread_id' => $this->thread->id, 'repo' => 'acme/widgets', 'branch' => $this->git->branch, 'sandbox_path' => $this->git->workspace]);

    $this->git->git(['update-ref', 'refs/yak/worktrees/worktree-agent-a1', 'main']);
    $this->teleport = Teleport::factory()->up()->create(['thread_id' => $this->thread->id, 'payload' => ['worktrees' => [
        ['path' => MOVED_WORKTREE, 'branch' => 'worktree-agent-a1', 'head_sha' => $this->git->git(['rev-parse', 'main'])],
    ]]]);
    app(TeleportWorktrees::class)->prepare($this->thread, $this->teleport);
    $this->folder = "{$this->git->workspace}/" . MOVED_WORKTREE;
    $this->savedBranch = "{$this->git->branch}-worktree-agent-a1";
});

afterEach(fn () => File::deleteDirectory($this->tempDir));

/** Replaces the checkout with a clone that knows only the default branch, as a rebuilt sandbox does. */
function rebuildCheckout(LocalGitSandboxManager $git): void
{
    File::deleteDirectory($git->workspace);
    $git->git(['clone', '-q', '--single-branch', '--branch', 'main', "file://{$git->bare}", $git->workspace], dirname($git->bare));
}

/** A commit of the computer on main whose README.md has the given contents. */
function commitReadme(LocalGitSandboxManager $git, string $contents): string
{
    $lines = "100644 blob {$git->git(['rev-parse', 'main:.gitignore'])}\t.gitignore\n100644 blob {$git->git(['rev-parse', $contents])}\tREADME.md\n";
    $tree = trim(Process::path($git->bare)->input($lines)->run(['git', 'mktree'])->output());

    return $git->git(['-c', 'user.name=Ada', '-c', 'user.email=ada@example.com', 'commit-tree', $tree, '-p', 'main', '-m', 'On the computer']);
}

it('saves the work of a moved worktree before the sandbox goes away and brings it back', function () {
    file_put_contents("{$this->folder}/yak.txt", 'made on Yak');

    expect(app(WipPreserver::class)->preserveAll($this->thread))->toBeFalse();
    rebuildCheckout($this->git);
    $lines = app(TeleportWorktrees::class)->restore($this->thread->refresh());

    expect($lines)->toBe(['Rebuilt the subagent worktree ' . MOVED_WORKTREE])
        ->and(file_get_contents("{$this->folder}/yak.txt"))->toBe('made on Yak')
        ->and($this->git->git(['branch', '--show-current'], $this->folder))->toBe('worktree-agent-a1')
        ->and($this->git->git(['status', '--porcelain'], $this->git->workspace))->toBe('');
});

it('joins the work of both sides in a repository whose commit hooks fail', function (bool $isConflict) {
    foreach (['pre-merge-commit', 'commit-msg'] as $hook) {
        file_put_contents("{$this->git->workspace}/.git/hooks/{$hook}", "#!/bin/sh\nexit 1\n");
        chmod("{$this->git->workspace}/.git/hooks/{$hook}", 0755);
    }

    file_put_contents("{$this->folder}/yak.txt", 'made on Yak');
    $isConflict && file_put_contents("{$this->folder}/README.md", 'made on Yak');
    $fromComputer = commitReadme($this->git, 'main:.gitignore');
    $this->git->git(['update-ref', 'refs/yak/worktrees/worktree-agent-a1', $fromComputer]);
    $this->teleport->forceFill(['payload' => ['worktrees' => [['path' => MOVED_WORKTREE, 'branch' => 'worktree-agent-a1', 'head_sha' => $fromComputer]]]])->save();
    app(TeleportWorktrees::class)->prepare($this->thread, $this->teleport);

    expect(file_exists("{$this->folder}/yak.txt"))->toBeTrue()
        ->and(isset($this->thread->moved_worktrees[0]['replaced_commit']))->toBe($isConflict);
})->with(['without a conflict' => [false], 'with a conflict' => [true]]);

it('does not push the work of a worktree that may hold a key Claude could see', function () {
    ThreadSecret::factory()->visible()->create(['root_thread_id' => $this->thread->id]);
    $before = $this->git->git(['branch', '--format=%(refname)']);
    file_put_contents("{$this->folder}/yak.txt", 'real-key-123456');

    expect(fn () => app(TeleportWorktrees::class)->save($this->thread))->toThrow(SandboxCommandFailed::class)
        ->and($this->git->git(['branch', '--format=%(refname)']))->toBe($before);
});

it('pushes the thread branch once Claude merged the saved work into it', function () {
    $this->git->git(['push', 'origin', $this->git->branch], $this->git->workspace);
    file_put_contents("{$this->folder}/yak.txt", 'made on Yak');
    app(TeleportWorktrees::class)->save($this->thread);
    $this->git->git(['merge', '--ff-only', 'worktree-agent-a1'], $this->git->workspace);

    app(WipPreserver::class)->preserveForTeleport($this->thread);

    expect($this->git->git(['rev-parse', $this->git->branch]))->toBe($this->git->git(['rev-parse', 'HEAD'], $this->git->workspace));
});

it('pushes a merge of saved work also after Claude removed the worktree', function () {
    $this->git->git(['push', 'origin', $this->git->branch], $this->git->workspace);
    file_put_contents("{$this->folder}/yak.txt", 'made on Yak');
    app(WipPreserver::class)->preserveAll($this->thread);
    $this->git->git(['worktree', 'remove', $this->folder], $this->git->workspace);
    app(WipPreserver::class)->preserveAll($this->thread);

    $this->git->git(['merge', '--ff-only', 'worktree-agent-a1'], $this->git->workspace);
    app(WipPreserver::class)->preserveAll($this->thread);

    expect($this->git->git(['show', "{$this->git->branch}:yak.txt"]))->toBe('made on Yak')
        ->and($this->thread->moved_worktrees)->toBe([]);
});

it('forgets a removed worktree once its work was squashed into the thread branch', function () {
    foreach (['one', 'two'] as $text) {
        file_put_contents("{$this->folder}/yak.txt", $text);
        app(TeleportWorktrees::class)->save($this->thread);
    }

    $this->git->git(['worktree', 'remove', $this->folder], $this->git->workspace);
    app(TeleportWorktrees::class)->save($this->thread);
    expect($this->thread->moved_worktrees)->toHaveCount(1);

    file_put_contents("{$this->git->workspace}/own.txt", 'work of the thread');
    $this->git->git(['merge', '--squash', 'worktree-agent-a1'], $this->git->workspace);
    app(WipPreserver::class)->preserveAll($this->thread);

    expect($this->git->git(['show', "{$this->git->branch}:yak.txt"]))->toBe('two')
        ->and($this->thread->moved_worktrees)->toBe([]);
});

it('pushes the thread branch when it moves to work that was squashed into the default branch', function () {
    $this->git->git(['push', 'origin', $this->git->branch], $this->git->workspace);
    file_put_contents("{$this->folder}/yak.txt", 'made on Yak');
    app(WipPreserver::class)->preserveAll($this->thread);
    $squashed = $this->git->git(['-c', 'user.name=Ada', '-c', 'user.email=ada@example.com', 'commit-tree', "{$this->savedBranch}^{tree}", '-p', 'main', '-m', 'Squashed']);
    $this->git->git(['update-ref', 'refs/heads/main', $squashed]);
    $this->git->git(['fetch', '-q', 'origin'], $this->git->workspace);
    $this->git->git(['worktree', 'remove', $this->folder], $this->git->workspace);
    app(WipPreserver::class)->preserveAll($this->thread);

    $this->git->git(['merge', '--ff-only', 'worktree-agent-a1'], $this->git->workspace);
    app(WipPreserver::class)->preserveAll($this->thread);

    expect($this->git->git(['rev-parse', $this->git->branch]))->toBe($this->git->git(['rev-parse', 'HEAD'], $this->git->workspace));
});

it('does not rebuild a worktree that Claude removed, and still knows its branch', function () {
    file_put_contents("{$this->folder}/yak.txt", 'made on Yak');
    app(TeleportWorktrees::class)->save($this->thread);
    $this->git->git(['worktree', 'remove', $this->folder], $this->git->workspace);
    app(TeleportWorktrees::class)->save($this->thread);
    rebuildCheckout($this->git);
    app(TeleportWorktrees::class)->markMissing($this->thread);

    expect(app(TeleportWorktrees::class)->restore($this->thread))->toBe([])
        ->and(file_exists($this->folder))->toBeFalse();
    app(TeleportWorktrees::class)->save($this->thread);
    expect($this->thread->moved_worktrees[0]['saved_branch'])->toBe($this->savedBranch);
});

it('pushes nothing for a checkout on another branch that GitHub has', function () {
    $this->git->git(['push', 'origin', $this->git->branch], $this->git->workspace);
    $before = $this->git->git(['rev-parse', $this->git->branch]);
    $other = $this->git->git(['-c', 'user.name=Ada', '-c', 'user.email=ada@example.com', 'commit-tree', 'main^{tree}', '-p', 'main', '-m', 'Other']);
    $this->git->git(['update-ref', 'refs/heads/other', $other]);
    $this->git->git(['fetch', '-q', 'origin'], $this->git->workspace);
    $this->git->git(['checkout', '-q', '-b', 'other', 'origin/other'], $this->git->workspace);

    app(WipPreserver::class)->preserve($this->thread);

    expect($this->git->git(['rev-parse', $this->git->branch]))->toBe($before);
});

it('rescues conflicting work once and does not bring a dismissed notice back', function () {
    $this->git->git(['push', 'origin', $this->git->branch], $this->git->workspace);
    $this->git->pushFromElsewhere('README.md', 'theirs');
    file_put_contents("{$this->git->workspace}/README.md", 'ours');
    app(WipPreserver::class)->preserve($this->thread);
    expect($this->thread->wip_rescue)->not->toBeNull();

    $this->thread->forceFill(['wip_rescue' => null])->save();
    app(WipPreserver::class)->preserve($this->thread);

    expect($this->thread->wip_rescue)->toBeNull();
});

it('does not recreate a thread branch that was deleted on GitHub', function () {
    $this->git->git(['-c', 'user.name=Yak', '-c', 'user.email=yak@example.com', 'commit', '--allow-empty', '-m', 'Work'], $this->git->workspace);
    $this->git->git(['push', 'origin', $this->git->branch, "{$this->git->branch}:refs/heads/merged"], $this->git->workspace);
    $this->git->git(['update-ref', "refs/remotes/origin/{$this->git->branch}", 'origin/main'], $this->git->workspace);
    $this->git->git(['branch', '-D', $this->git->branch]);

    app(WipPreserver::class)->preserve($this->thread);

    expect($this->git->git(['branch', '--list', $this->git->branch]))->toBe('');
});

it('keeps the saved branch of a worktree that a new sandbox could not get back', function () {
    file_put_contents("{$this->folder}/yak.txt", 'made on Yak');
    app(TeleportWorktrees::class)->save($this->thread);
    rebuildCheckout($this->git);
    $this->git->git(['branch', '-m', $this->savedBranch, 'away']);

    expect(app(TeleportWorktrees::class)->restore($this->thread)[0])->toContain('Could not rebuild');
    app(TeleportWorktrees::class)->save($this->thread);
    expect(app(DownManifestBuilder::class)->build($this->teleport)['worktrees'][0]['saved_branch'])->toBe($this->savedBranch);

    $this->git->git(['branch', '-m', 'away', $this->savedBranch]);
    expect(app(TeleportWorktrees::class)->restore($this->thread)[0])->toContain('Rebuilt')
        ->and($this->thread->moved_worktrees[0])->not->toHaveKey('is_missing');
});

it('keeps the earlier worktrees and their saved branches on a second teleport up', function () {
    file_put_contents("{$this->folder}/yak.txt", 'made on Yak');
    app(TeleportWorktrees::class)->save($this->thread);
    $saved = $this->thread->moved_worktrees[0];
    $this->git->git(['update-ref', 'refs/yak/worktrees/worktree-agent-a2', 'main']);
    $main = $this->git->git(['rev-parse', 'main']);
    $second = ['path' => '.claude/worktrees/agent-a2', 'branch' => 'worktree-agent-a2', 'head_sha' => $main];

    $this->teleport->forceFill(['payload' => ['worktrees' => [$second]]])->save();
    app(TeleportWorktrees::class)->prepare($this->thread, $this->teleport);
    expect($this->thread->moved_worktrees)->toBe([$saved, [...$second, 'saved_branch' => null]]);

    // The first one comes up again, and its branch on GitHub is still known.
    $this->teleport->forceFill(['payload' => ['worktrees' => [['path' => MOVED_WORKTREE, 'branch' => 'worktree-agent-a1', 'head_sha' => $main]]]])->save();
    app(TeleportWorktrees::class)->prepare($this->thread, $this->teleport);
    expect(array_column($this->thread->moved_worktrees, 'saved_branch', 'path'))->toBe([MOVED_WORKTREE => $this->savedBranch, '.claude/worktrees/agent-a2' => null]);
});

it('keeps the new worktree of a subagent that Claude started again on Yak', function () {
    $this->thread->forceFill(['moved_worktrees' => []])->save();
    $this->teleport->forceFill(['payload' => []])->save();
    app(TeleportWorktrees::class)->prepare($this->thread, $this->teleport);
    $folder = "{$this->git->workspace}/.claude/worktrees/agent-new";
    $this->git->git(['worktree', 'add', '-b', 'worktree-agent-new', $folder], $this->git->workspace);
    file_put_contents("{$folder}/new.txt", 'made on Yak');
    file_put_contents("{$this->git->workspace}/own.txt", 'work of the thread');

    app(WipPreserver::class)->preserveAll($this->thread);
    expect($this->git->git(['ls-tree', '-r', '--name-only', $this->git->branch]))->toContain('own.txt')->not->toContain('.claude');

    rebuildCheckout($this->git);
    app(TeleportWorktrees::class)->restore($this->thread->refresh());
    expect(file_get_contents("{$folder}/new.txt"))->toBe('made on Yak')
        ->and($this->git->git(['status', '--porcelain'], $this->git->workspace))->toBe('');
});

it('joins the saved work of a worktree that comes up again before the sandbox got it back', function () {
    file_put_contents("{$this->folder}/yak.txt", 'made on Yak');
    app(TeleportWorktrees::class)->save($this->thread);
    rebuildCheckout($this->git);
    app(TeleportWorktrees::class)->markMissing($this->thread);
    $fromComputer = $this->git->git(['-c', 'user.name=Ada', '-c', 'user.email=ada@example.com', 'commit-tree', 'main^{tree}', '-p', 'main', '-m', 'On the computer']);
    $this->git->git(['update-ref', 'refs/yak/worktrees/worktree-agent-a1', $fromComputer]);
    $this->teleport->forceFill(['payload' => ['worktrees' => [['path' => MOVED_WORKTREE, 'branch' => 'worktree-agent-a1', 'head_sha' => $fromComputer]]]])->save();

    app(TeleportWorktrees::class)->prepare($this->thread, $this->teleport);

    expect(file_get_contents("{$this->folder}/yak.txt"))->toBe('made on Yak')
        ->and(explode("\n", $this->git->git(['rev-list', 'HEAD'], $this->folder)))->toContain($fromComputer)
        ->and($this->thread->moved_worktrees[0])->not->toHaveKey('is_missing');
});

it('does not keep worktrees for a thread without a repository', function () {
    $thread = Thread::factory()->make(['repo' => Repository::WORKSPACE_SLUG]);

    TeleportWorktrees::track($thread, ['agents' => [['id' => 'a1', 'restart' => true]]]);

    expect($thread->moved_worktrees)->toBeNull();
});

it('keeps a worktree that Claude makes after a rebuild out of the thread branch', function () {
    $this->thread->forceFill(['moved_worktrees' => []])->save();
    rebuildCheckout($this->git);
    $this->git->git(['checkout', '-q', '-b', $this->git->branch], $this->git->workspace);
    app(TeleportWorktrees::class)->restore($this->thread);
    $this->git->git(['worktree', 'add', '-b', 'worktree-agent-new', "{$this->git->workspace}/.claude/worktrees/agent-new"], $this->git->workspace);
    file_put_contents("{$this->git->workspace}/own.txt", 'work of the thread');

    app(WipPreserver::class)->preserve($this->thread);

    expect($this->git->git(['ls-tree', '-r', '--name-only', $this->git->branch]))->toContain('own.txt')->not->toContain('.claude');
});

it('leaves the worktrees of a thread that never moved a subagent alone', function () {
    $this->thread->forceFill(['moved_worktrees' => null])->save();
    $this->git->calls = [];

    expect(app(TeleportWorktrees::class)->save($this->thread))->toBeFalse()
        ->and(app(TeleportWorktrees::class)->restore($this->thread))->toBe([])
        ->and($this->git->calls)->toBe([]);
});

it('remembers replaced work when a later worktree fails', function () {
    file_put_contents("{$this->folder}/README.md", 'made on Yak');
    $fromComputer = commitReadme($this->git, 'main:.gitignore');
    $this->git->git(['update-ref', 'refs/yak/worktrees/worktree-agent-a1', $fromComputer]);
    $this->teleport->forceFill(['payload' => ['worktrees' => [
        ['path' => MOVED_WORKTREE, 'branch' => 'worktree-agent-a1', 'head_sha' => $fromComputer],
        ['path' => '.claude/worktrees/agent-a2', 'branch' => 'worktree-agent-a1', 'head_sha' => 'abc1234'],
    ]]])->save();

    expect(fn () => app(TeleportWorktrees::class)->prepare($this->thread, $this->teleport))->toThrow(SandboxCommandFailed::class)
        ->and($this->thread->refresh()->moved_worktrees[0])->toHaveKey('replaced_commit');
});

it('tells the computer where the work of a moved worktree is', function () {
    file_put_contents("{$this->folder}/yak.txt", 'made on Yak');
    app(TeleportWorktrees::class)->save($this->thread);

    $worktree = app(DownManifestBuilder::class)->build($this->teleport)['worktrees'][0];

    expect($worktree)->toBe(['path' => MOVED_WORKTREE, 'branch' => 'worktree-agent-a1', 'head_sha' => $this->git->git(['rev-parse', 'HEAD'], $this->folder), 'saved_branch' => $this->savedBranch])
        ->and($this->git->git(['show', "{$this->savedBranch}:yak.txt"]))->toBe('made on Yak');
});

it('saves work that Claude pushed to a branch of its own', function () {
    file_put_contents("{$this->folder}/yak.txt", 'made on Yak');
    $this->git->git(['add', '-A'], $this->folder);
    $this->git->git(['-c', 'user.name=Yak', '-c', 'user.email=yak@example.com', 'commit', '-m', 'Work'], $this->folder);
    $this->git->git(['push', 'origin', 'HEAD:refs/heads/some-branch'], $this->folder);

    app(TeleportWorktrees::class)->save($this->thread);

    expect($this->thread->moved_worktrees[0]['saved_branch'])->toBe($this->savedBranch);
});

it('pushes no branch when the thread or the default branch has the work already, and forgets a removed worktree', function () {
    app(TeleportWorktrees::class)->save($this->thread);
    expect($this->git->git(['branch', '--list', $this->savedBranch]))->toBe('')
        ->and($this->thread->moved_worktrees)->toHaveCount(1);

    $this->git->git(['worktree', 'remove', $this->folder], $this->git->workspace);
    app(TeleportWorktrees::class)->save($this->thread);
    expect($this->thread->moved_worktrees)->toBe([]);
});

it('never overwrites a saved branch that somebody pushed to', function () {
    $this->git->git(['branch', $this->savedBranch, $this->git->git(['-c', 'user.name=Ada', '-c', 'user.email=ada@example.com', 'commit-tree', 'main^{tree}', '-m', 'Unrelated'])]);
    $theirs = $this->git->git(['rev-parse', $this->savedBranch]);
    file_put_contents("{$this->folder}/yak.txt", 'made on Yak');

    app(TeleportWorktrees::class)->save($this->thread);

    $saved = $this->thread->moved_worktrees[0]['saved_branch'];
    expect($saved)->toStartWith("{$this->savedBranch}-")
        ->and($this->git->git(['show', "{$saved}:yak.txt"]))->toBe('made on Yak')
        ->and($this->git->git(['rev-parse', $this->savedBranch]))->toBe($theirs);
});

it('keeps the sandbox of a private thread that nobody published', function () {
    $this->teleport->delete();
    $this->thread->forceFill(['visibility' => 'private'])->save();
    file_put_contents("{$this->folder}/yak.txt", 'made on Yak');

    expect(app(WipPreserver::class)->preserveAll($this->thread))->toBeTrue()
        ->and($this->git->git(['branch', '--list', $this->savedBranch]))->toBe('');
});
