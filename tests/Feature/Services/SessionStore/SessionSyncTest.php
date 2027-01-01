<?php

use App\DataTransferObjects\AppendOutcome;
use App\Enums\ThreadKind;
use App\Models\SessionFile;
use App\Models\Thread;
use App\Services\SessionStore\SegmentCipher;
use App\Services\SessionStore\SessionStore;
use App\Services\SessionStore\SessionSync;
use App\Services\Threads\Contracts\SandboxManager;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Tests\Support\FilesystemSandboxManager;

beforeEach(function (): void {
    // The sync waits between two looks at the sandbox.
    Sleep::fake();
    $this->storePath = sys_get_temp_dir() . '/' . Str::uuid();
    $this->legacyPath = "{$this->storePath}-legacy";
    config([
        'yak.threads.session_store_path' => $this->storePath,
        'yak.threads.session_store_key' => base64_encode(sodium_crypto_secretbox_keygen()),
        'yak.sandbox.session_transcript_path' => $this->legacyPath,
    ]);
    $this->sandboxes = new FilesystemSandboxManager;
    $this->app->instance(SandboxManager::class, $this->sandboxes);
    $this->thread = Thread::factory()->create();
    $this->store = app(SessionStore::class);
    $this->sid = 'a0a0a0a0-0000-4000-8000-000000000001';
    $this->rel = $this->sid . '.jsonl';
    $this->dir = '/home/yak/.claude/projects/-workspace';
    $this->transcript = "{$this->dir}/{$this->rel}";
    $this->sync = fn (?Thread $thread = null) => app(SessionSync::class)->syncFromSandbox($thread ?? $this->thread);
    $this->stored = fn (?string $rel = null, ?string $sid = null): string => $this->store->read($this->thread, $sid ?? $this->sid, $rel ?? $this->rel);
});

afterEach(function (): void {
    File::deleteDirectory($this->storePath);
    File::deleteDirectory($this->legacyPath);
});

it('uploads every session file, ignores the rest and restores the same bytes', function (): void {
    $source = [
        $this->transcript => "one\n",
        "{$this->dir}/{$this->sid}/subagents/agent-x.jsonl" => "x\n",
        "{$this->dir}/{$this->sid}/subagents/agent-x.meta.json" => "{}\n",
        "{$this->dir}/{$this->sid}/tool-results/y.txt" => "out\n",
        "{$this->dir}/memory/MEMORY.md" => "- note\n",
    ];
    $this->sandboxes->disks[$this->thread->id] = [
        ...$source,
        "{$this->dir}/notes.bin" => 'x',
        "{$this->dir}/{$this->sid}/notes.bin" => 'x',
        "{$this->dir}/not-a-uuid.jsonl" => "x\n",
    ];

    ($this->sync)();

    Sleep::assertSleptTimes(1);
    Sleep::assertSlept(fn ($duration) => $duration->totalMilliseconds === 500.0);
    expect(SessionFile::query()->count())->toBe(5)
        ->and(($this->stored)('memory/MEMORY.md', '_memory'))->toBe("- note\n");

    // Another thread's files stay out of this sandbox.
    $this->store->putWhole(Thread::factory()->create(), '_memory', 'memory/theirs.md', 'theirs');
    $this->sandboxes->disks[$this->thread->id] = [];
    app(SessionSync::class)->restoreIntoSandbox($this->thread);

    expect($this->sandboxes->disks[$this->thread->id])->toEqualCanonicalizing($source)
        ->and(array_keys($this->sandboxes->disks[$this->thread->id]))->toEqualCanonicalizing(array_keys($source))
        ->and(end($this->sandboxes->commands))->toBe("chown -R yak:yak '/home/yak/.claude/projects'");
});

it('uploads only new whole lines after each turn and checkpoints them', function (): void {
    $this->sandboxes->disks[$this->thread->id] = [$this->transcript => "one\ntw", "{$this->dir}/{$this->sid}/tool-results/y.txt" => 'out'];
    ($this->sync)();
    expect(($this->stored)())->toBe("one\n")
        ->and(app(SessionSync::class)->checkpointMatches($this->thread, $this->sid, $this->rel))->toBeFalse();

    $this->sandboxes->disks[$this->thread->id][$this->transcript] = "one\ntwo\n";
    $this->sandboxes->commands = [];
    ($this->sync)();

    $file = SessionFile::query()->where('rel_path', $this->rel)->sole();
    expect(($this->stored)())->toBe("one\ntwo\n")
        ->and($file->segments)->toHaveCount(2)
        ->and($file->checkpoint_sha256)->toBe(hash('sha256', "one\ntwo\n"))
        // A tool result never changes, so it is read once.
        ->and(implode("\n", $this->sandboxes->commands))->not->toContain("y.txt' |");
});

it('waits again while the files still grow', function (): void {
    $this->sandboxes->disks[$this->thread->id] = [$this->transcript => "one\n"];
    $rounds = 0;
    Sleep::whenFakingSleep(function () use (&$rounds): void {
        if (++$rounds === 1) {
            $this->sandboxes->disks[$this->thread->id][$this->transcript] .= "two\n";
        }
    });

    ($this->sync)();

    Sleep::assertSleptTimes(2);
    expect(($this->stored)())->toBe("one\ntwo\n");
});

it('uploads a large transcript in bounded chunks and reads further for a long line', function (string $content, int $segments, int $largest): void {
    $this->sandboxes->disks[$this->thread->id] = [$this->transcript => $content];

    ($this->sync)();

    $file = SessionFile::query()->sole();
    expect(($this->stored)())->toBe($content)
        ->and($file->segments)->toHaveCount($segments)
        ->and($file->segments->max('length'))->toBeLessThanOrEqual($largest);
})->with([
    'many lines' => [fn () => str_repeat(str_repeat('x', 1000) . "\n", 2600), 3, 1048576],
    'one line over a chunk' => [fn () => str_repeat('x', 1536 * 1024) . "\n", 1, 2 * 1048576],
]);

it('reads again after one gap and gives up with a warning after a second conflict', function (int $gaps, string $stored, int $appends): void {
    $this->sandboxes->disks[$this->thread->id] = [$this->transcript => "one\ntwo\n"];
    $real = $this->store;
    $real->append($this->thread, $this->sid, $this->rel, 0, "one\n", hash('sha256', "one\n"), hash('sha256', ''));
    $calls = 0;
    $store = Mockery::mock(SessionStore::class, [app(SegmentCipher::class)])->makePartial();
    $store->shouldReceive('append')->andReturnUsing(function (...$arguments) use (&$calls, $real, $gaps) {
        return ++$calls <= $gaps ? AppendOutcome::rejected('gap', 4) : $real->append(...$arguments);
    });
    $this->app->instance(SessionStore::class, $store);
    $log = Log::spy();
    $log->shouldReceive('channel')->andReturnSelf();

    ($this->sync)();

    expect($calls)->toBe($appends)
        ->and($real->read($this->thread, $this->sid, $this->rel))->toBe($stored);
    $warning = ['Session file upload kept conflicting with the store', ['thread_id' => $this->thread->id, 'rel_path' => $this->rel]];
    $gaps === 1
        ? $log->shouldNotHaveReceived('warning')
        : $log->shouldHaveReceived('warning')->with(...$warning)->once();
})->with([
    'one gap' => [1, "one\ntwo\n", 2],
    'two gaps' => [2, "one\n", 2],
]);

it('throws when the sandbox cannot be read or written', function (): void {
    $this->sandboxes->disks[$this->thread->id] = [$this->transcript => "one\n"];
    $this->sandboxes->failures = ['-type f -printf' => 'no answer'];
    expect(fn () => ($this->sync)())->toThrow(RuntimeException::class, 'Listing the session files');

    $this->sandboxes->failures = [];
    $this->sandboxes->failures['tail -c'] = 'disk gone';
    expect(fn () => ($this->sync)())->toThrow(RuntimeException::class, 'disk gone');

    $this->store->putWhole($this->thread, '_memory', 'memory/MEMORY.md', '- note');
    $this->sandboxes->failures = ['cat >' => 'read-only'];
    expect(fn () => app(SessionSync::class)->restoreIntoSandbox($this->thread))->toThrow(RuntimeException::class, 'memory/MEMORY.md');
});

it('takes a project folder that is not there yet for no files, and one that cannot be read for a failure', function (): void {
    $home = "{$this->storePath}/home";
    File::ensureDirectoryExists($home);
    $this->thread->forceFill(['claude_config_dir' => $home])->save();
    $this->mock(SandboxManager::class)->shouldReceive('exec')->andReturnUsing(fn (Thread $thread, array $command) => Process::run($command));

    ($this->sync)();
    expect(SessionFile::query()->count())->toBe(0);

    File::ensureDirectoryExists("{$home}/projects/-workspace");
    $this->mock(SandboxManager::class)->shouldReceive('exec')->andReturnUsing(fn (Thread $thread, array $command) => Process::run([$command[0], '-c', "find() { return 1; }; {$command[2]}"]));

    expect(fn () => ($this->sync)())->toThrow(RuntimeException::class, 'Listing the session files');
});

it('leaves the sandbox alone when the thread has no stored files', function (): void {
    app(SessionSync::class)->restoreIntoSandbox($this->thread);

    expect($this->sandboxes->commands)->toBe([]);
});

it('uses the worktree project directory and config dir of a research child', function (): void {
    $parent = Thread::factory()->create(['sandbox_container' => 'yak-shared']);
    $child = Thread::factory()->child($parent)->create(['kind' => ThreadKind::Research, 'name' => 'scan', 'sandbox_container' => 'yak-shared', 'claude_config_dir' => '/home/yak/.claude-child']);
    $files = ["/home/yak/.claude-child/projects/-home-yak-research-scan/{$this->rel}" => "one\n"];
    $this->sandboxes->disks[$child->id] = $files;

    ($this->sync)($child);
    expect($this->store->length($child, $this->sid, $this->rel))->toBe(4);

    $this->sandboxes->disks[$child->id] = [];
    app(SessionSync::class)->restoreIntoSandbox($child);
    expect($this->sandboxes->disks[$child->id])->toBe($files);
});

it('streams a large whole file both ways without holding it in memory', function (): void {
    $content = random_bytes(10 * 1048576);
    $path = "{$this->dir}/{$this->sid}/tool-results/big.txt";
    $this->sandboxes->disks[$this->thread->id] = [$path => $content];

    memory_reset_peak_usage();
    $before = memory_get_peak_usage();
    ($this->sync)();
    $growth = memory_get_peak_usage() - $before;

    expect($growth)->toBeLessThan(7 * 1048576)
        ->and(SessionFile::query()->sole()->only(['length', 'sha256']))->toBe(['length' => strlen($content), 'sha256' => hash('sha256', $content)]);

    $this->sandboxes->disks[$this->thread->id] = [];
    app(SessionSync::class)->restoreIntoSandbox($this->thread);

    expect($this->sandboxes->disks[$this->thread->id][$path] === $content)->toBeTrue();
});

it('imports the host transcript of an old task once, whole lines only', function (): void {
    File::ensureDirectoryExists($this->legacyPath);
    File::put("{$this->legacyPath}/{$this->rel}", "one\ntwo\npartial");
    File::put("{$this->legacyPath}/not-a-uuid.jsonl", "one\n");
    $sync = app(SessionSync::class);

    expect($sync->seedFromLegacyTranscript($this->thread, 'not-a-uuid'))->toBeFalse()
        ->and($sync->seedFromLegacyTranscript($this->thread, 'b0b0b0b0-0000-4000-8000-000000000002'))->toBeFalse()
        ->and(SessionFile::query()->count())->toBe(0)
        ->and($sync->seedFromLegacyTranscript($this->thread, $this->sid))->toBeTrue()
        ->and(($this->stored)())->toBe("one\ntwo\n");

    File::put("{$this->legacyPath}/{$this->rel}", "one\ntwo\nthree\n");

    expect($sync->seedFromLegacyTranscript($this->thread, $this->sid))->toBeTrue()
        ->and(($this->stored)())->toBe("one\ntwo\n");
});
