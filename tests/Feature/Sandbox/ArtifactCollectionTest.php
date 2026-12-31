<?php

use App\Contracts\SandboxShell;
use App\Models\YakTask;
use App\Services\SandboxArtifactCollector;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Storage::fake('artifacts');
    $this->task = YakTask::factory()->create();
    $this->folder = Storage::disk('artifacts')->path((string) $this->task->id);
});

it('replaces the files of an earlier attempt and keeps no links', function (bool $pullFails) {
    mkdir("{$this->folder}/.yak-artifacts", 0755, true);
    file_put_contents("{$this->folder}/.yak-artifacts/old.png", 'stale');

    $sandbox = Mockery::mock(SandboxShell::class);
    $sandbox->shouldReceive('fileExists')->once()->with('task-1', '/workspace/.yak-artifacts')->andReturnTrue();
    $sandbox->shouldReceive('pullDirectory')->once()->andReturnUsing(function (string $container, string $remote, string $local) use ($pullFails): void {
        expect([$container, $remote])->toBe(['task-1', '/workspace/.yak-artifacts']);
        mkdir("{$local}/.yak-artifacts/shots", 0755, true);
        file_put_contents("{$local}/.yak-artifacts/shots/fresh.png", 'new');
        symlink('/etc/hostname', "{$local}/.yak-artifacts/shots/link");

        if ($pullFails) {
            throw new RuntimeException('connection lost');
        }
    });

    SandboxArtifactCollector::collect($sandbox, 'task-1', $this->task);

    expect(Storage::disk('artifacts')->allFiles((string) $this->task->id))->toBe(["{$this->task->id}/.yak-artifacts/shots/fresh.png"])
        ->and(is_link("{$this->folder}/.yak-artifacts/shots/link"))->toBeFalse()
        ->and(glob("{$this->folder}/.pull-*"))->toBe([]);
})->with(['a complete pull' => false, 'a pull that breaks off' => true]);

it('pulls nothing from a sandbox without artifacts', function () {
    $sandbox = Mockery::mock(SandboxShell::class);
    $sandbox->shouldReceive('fileExists')->once()->with('task-1', '/srv/app/.yak-artifacts')->andReturnFalse();
    $sandbox->shouldNotReceive('pullDirectory');

    SandboxArtifactCollector::collect($sandbox, 'task-1', $this->task, '/srv/app');

    expect(file_exists($this->folder))->toBeFalse();
});
