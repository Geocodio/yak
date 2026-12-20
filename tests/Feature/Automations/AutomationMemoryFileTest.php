<?php

use App\Models\Thread;
use App\Services\Automations\AutomationMemoryFile;
use App\Services\Threads\Contracts\SandboxManager;
use Tests\Support\FilesystemSandboxManager;

beforeEach(function () {
    $this->sandbox = new FilesystemSandboxManager;
    $this->app->instance(SandboxManager::class, $this->sandbox);
    $this->thread = Thread::factory()->create();
    $this->memory = app(AutomationMemoryFile::class);
});

it('seeds the file and reads back what the agent changed', function () {
    $this->memory->seed($this->thread, 'acme/api', "# Notes\nline with 'quotes' and \$(rm -rf /)\n");
    $path = $this->memory->path('acme/api');

    expect($path)->toBe('/home/yak/automation-memory/acme__api.md')
        ->and($this->sandbox->disks[$this->thread->id][$path])->toBe("# Notes\nline with 'quotes' and \$(rm -rf /)\n");

    $this->sandbox->disks[$this->thread->id][$path] .= "- new fact\n";

    expect($this->memory->read($this->thread, 'acme/api'))->toEndWith("- new fact\n")
        ->and(collect($this->sandbox->commands)->last())->toContain('tail -c +1');
});

it('keeps one file per repository and cannot leave its directory', function () {
    expect($this->memory->path('../../etc/passwd'))->toBe('/home/yak/automation-memory/etc__passwd.md')
        ->and($this->memory->path('a/b'))->not->toBe($this->memory->path('a/c'));
});

it('reads null when the sandbox fails, so the last saved version stays', function () {
    $this->sandbox->failures = ['tail -c' => 'no sandbox'];

    expect($this->memory->read($this->thread, 'acme/api'))->toBeNull();
});

it('throws when seeding fails and counts characters, not bytes, against the cap', function () {
    $this->sandbox->failures = ['mkdir -p' => 'disk full'];

    expect(fn () => $this->memory->seed($this->thread, 'acme/api', 'x'))->toThrow(RuntimeException::class)
        ->and($this->memory->isTooLong(str_repeat('é', 8000)))->toBeFalse()
        ->and($this->memory->isTooLong(str_repeat('é', 8001)))->toBeTrue();
});

it('reads null when the agent deleted the file, not an empty memory', function () {
    $this->memory->seed($this->thread, 'acme/api', "# Notes\n");
    unset($this->sandbox->disks[$this->thread->id][$this->memory->path('acme/api')]);

    expect($this->memory->read($this->thread, 'acme/api'))->toBeNull();
});
