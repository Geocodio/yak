<?php

use App\Enums\FileScope;
use App\Enums\ThreadSandboxState;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Services\Threads\Contracts\SandboxManager;
use App\Services\Threads\FakeSandboxManager;
use App\Services\Threads\Files\InvalidFilePath;
use App\Services\Threads\Files\LockedFilePath;
use App\Services\Threads\Files\SandboxFiles;
use Illuminate\Support\Facades\Process;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

beforeEach(function () {
    $this->sandboxes = new FakeSandboxManager;
    app()->instance(SandboxManager::class, $this->sandboxes);
    $this->thread = Thread::factory()->create(['sandbox_state' => ThreadSandboxState::Running]);
    ThreadRepository::factory()->create(['thread_id' => $this->thread->id, 'repo' => 'acme/widgets']);
});

it('lists directories first and orders names without regard to case', function () {
    $this->sandboxes->queueExecResult(Process::result("f\t120\tREADME.md\0d\t0\tsrc\0f\t5\tapp.ts\0d\t0\tApi\0"));

    $entries = app(SandboxFiles::class)->tree($this->thread, FileScope::Repository, '');

    expect(array_map(fn ($entry) => $entry->name, $entries))->toBe(['Api', 'src', 'app.ts', 'README.md'])
        ->and($entries[0]->isDirectory)->toBeTrue()
        ->and($entries[0]->size)->toBeNull()
        ->and($entries[2]->path)->toBe('app.ts')
        ->and($entries[2]->isWritable)->toBeTrue();
});

it('caps the listing at the tree limit', function () {
    config(['yak.files.tree_limit' => 2]);
    $this->sandboxes->queueExecResult(Process::result("f\t1\ta\0f\t1\tb\0f\t1\tc\0"));

    expect(app(SandboxFiles::class)->tree($this->thread, FileScope::Repository, ''))->toHaveCount(2);
});

it('passes a hostile directory name as one escaped argument', function () {
    $this->sandboxes->queueExecResult(Process::result(''));

    app(SandboxFiles::class)->tree($this->thread, FileScope::Repository, "a b'\$(x)\nz");

    $command = $this->sandboxes->calls[0]['arguments']['command'][2];

    expect($command)->toContain(escapeshellarg("/workspace/a b'\$(x)\nz"))
        ->and($command)->not->toContain("/workspace/a b'\$(x)");
});

it('executes nothing for a path outside the repository', function () {
    expect(fn () => app(SandboxFiles::class)->tree($this->thread, FileScope::Repository, '../etc'))->toThrow(InvalidFilePath::class)
        ->and($this->sandboxes->calls)->toBe([]);
});

it('refuses a directory whose symlink leaves the repository', function () {
    $this->sandboxes->queueExecResult(Process::result('', '', 3));

    app(SandboxFiles::class)->tree($this->thread, FileScope::Repository, 'link');
})->throws(InvalidFilePath::class);

it('lists the whole sandbox from the root', function () {
    $this->sandboxes->queueExecResult(Process::result("d\t0\thome\0d\t0\tetc\0"));

    $entries = app(SandboxFiles::class)->tree($this->thread, FileScope::Sandbox, '');

    expect($entries[0]->path)->toBe('/etc')
        ->and($entries[0]->isWritable)->toBeFalse()
        ->and($entries[1]->path)->toBe('/home');
});

it('flags a folder cut at the tree limit', function () {
    config(['yak.files.tree_limit' => 2]);
    $this->sandboxes->queueExecResult(Process::result("f\t1\ta\0f\t1\tb\0f\t1\tc\0"));
    $this->sandboxes->queueExecResult(Process::result("f\t1\ta\0f\t1\tb\0"));

    $cut = app(SandboxFiles::class)->listFolder($this->thread, FileScope::Repository, '');
    $whole = app(SandboxFiles::class)->listFolder($this->thread, FileScope::Repository, '');

    expect($cut->entries)->toHaveCount(2)
        ->and($cut->truncated)->toBeTrue()
        ->and($whole->entries)->toHaveCount(2)
        ->and($whole->truncated)->toBeFalse();
});

it('answers not found for a missing folder in the sandbox scope', function () {
    $this->sandboxes->queueExecResult(Process::result('', '', 4));

    expect(fn () => app(SandboxFiles::class)->listFolder($this->thread, FileScope::Sandbox, '/nowhere'))->toThrow(NotFoundHttpException::class)
        ->and($this->sandboxes->calls[0]['arguments']['command'][2])->toContain('[ -d ');
});

it('answers not found for a file given as a folder', function () {
    $this->sandboxes->queueExecResult(Process::result('', '', 4));

    app(SandboxFiles::class)->listFolder($this->thread, FileScope::Repository, 'README.md');
})->throws(NotFoundHttpException::class);

it('lists an empty folder as empty', function () {
    $this->sandboxes->queueExecResult(Process::result(''));

    $listing = app(SandboxFiles::class)->listFolder($this->thread, FileScope::Repository, 'docs');

    expect($listing->entries)->toBe([])->and($listing->truncated)->toBeFalse();
});

it('refuses the sign-in folder, a path under it and /proc before running anything', function (string $path) {
    expect(fn () => app(SandboxFiles::class)->listFolder($this->thread, FileScope::Sandbox, $path))->toThrow(LockedFilePath::class)
        ->and(fn () => app(SandboxFiles::class)->read($this->thread, FileScope::Sandbox, $path . '/gh-token'))->toThrow(LockedFilePath::class)
        ->and($this->sandboxes->calls)->toBe([]);
})->with(['/home/yak/.config/yak', '/home/yak/.config/yak/sub', '/proc']);

it('lists the folder that holds the locked one', function () {
    $this->sandboxes->queueExecResult(Process::result("d\t0\tyak\0"));

    expect(app(SandboxFiles::class)->listFolder($this->thread, FileScope::Sandbox, '/home/yak/.config')->entries)->toHaveCount(1);
});

it('refuses a symlink that leads into the locked folder, from the sandbox shell', function () {
    $this->sandboxes->queueExecResult(Process::result('', '', 5));

    app(SandboxFiles::class)->read($this->thread, FileScope::Sandbox, '/home/yak/link');
})->throws(LockedFilePath::class);

it('answers a locked folder with the code and the plain reason', function () {
    $response = (new LockedFilePath('Yak keeps GitHub sign-ins here.'))->render(request());

    expect($response->getStatusCode())->toBe(403)
        ->and($response->getData(true))->toBe(['state' => 'locked', 'title' => "This folder can't be opened", 'message' => 'Yak keeps GitHub sign-ins here.']);
});
