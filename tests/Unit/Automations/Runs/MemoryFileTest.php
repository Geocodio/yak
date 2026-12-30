<?php

use App\Models\Thread;
use App\Services\Automations\AutomationMemoryFile;
use App\Services\Threads\Contracts\SandboxManager;
use Illuminate\Process\FakeProcessResult;

/**
 * A memory file on a sandbox that records each shell command and answers with the given results, in order.
 *
 * @param  list<FakeProcessResult>  $results
 * @param  ArrayObject<int, array{command: string, stdin: mixed}>  $calls
 */
function runsAreaMemoryFile(ArrayObject $calls, array $results): AutomationMemoryFile
{
    $sandboxes = Mockery::mock(SandboxManager::class);
    $sandboxes->shouldReceive('exec')->andReturnUsing(function (Thread $thread, array $command, ...$rest) use ($calls, &$results) {
        $calls[] = ['command' => $command[2], 'stdin' => $rest['stdin'] ?? $rest[0] ?? null];

        return array_shift($results) ?? new FakeProcessResult;
    });

    return new AutomationMemoryFile($sandboxes);
}

it('keeps one file for each repository inside its own directory', function (string $slug, string $file): void {
    expect((new AutomationMemoryFile(Mockery::mock(SandboxManager::class)))->path($slug))->toBe("/home/yak/automation-memory/{$file}");
})->with([
    ['acme/api', 'acme__api.md'],
    ['acme/app', 'acme__app.md'],
    ['../../etc/passwd', 'etc__passwd.md'],
    ['a-b.c_d/e', 'a-b.c_d__e.md'],
    ['a $;b', 'a__b.md'],
    ['_hidden.', 'hidden.md'],
]);

it('seeds the content as it is and hands the directory to the sandbox user', function (): void {
    $calls = new ArrayObject;
    $content = "# Notes\nline with 'quotes' and \$(rm -rf /)\n";

    runsAreaMemoryFile($calls, [])->seed(new Thread, 'acme/api', $content);

    expect($calls)->toHaveCount(2)
        ->and($calls[0]['command'])->toBe("mkdir -p '/home/yak/automation-memory' && cat > '/home/yak/automation-memory/acme__api.md'")
        ->and($calls[0]['stdin'])->toBe($content)
        ->and($calls[1]['command'])->toBe("chown -R yak:yak '/home/yak/automation-memory'");
});

it('throws when seeding fails, so the turn does not start without its memory', function (): void {
    $calls = new ArrayObject;
    $thread = (new Thread)->forceFill(['id' => 7]);

    expect(fn () => runsAreaMemoryFile($calls, [new FakeProcessResult(exitCode: 1, errorOutput: 'disk full')])->seed($thread, 'acme/api', 'x'))
        ->toThrow(RuntimeException::class, 'Seeding the memory into the sandbox of thread 7 failed: disk full')
        ->and($calls)->toHaveCount(1);
});

it('reads the file as the agent left it, and nothing when the read fails', function (): void {
    $calls = new ArrayObject;
    $file = runsAreaMemoryFile($calls, [new FakeProcessResult(output: "- new fact\n"), new FakeProcessResult, new FakeProcessResult(exitCode: 1)]);
    $kept = $file->read(new Thread, 'acme/api');

    expect($kept)->toBe("- new fact\n")
        ->and($file->read(new Thread, 'acme/api'))->toBe('')
        ->and($file->read(new Thread, 'acme/api'))->toBeNull()
        ->and($calls[0]['command'])->toBe("set -o pipefail; tail -c +1 '/home/yak/automation-memory/acme__api.md' | head -c 32001");
});

it('counts characters, not bytes, against the limit of 8000', function (): void {
    $file = new AutomationMemoryFile(Mockery::mock(SandboxManager::class));

    expect($file->isTooLong(str_repeat('é', 8000)))->toBeFalse()
        ->and($file->isTooLong(str_repeat('é', 8001)))->toBeTrue();
});
