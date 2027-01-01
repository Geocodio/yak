<?php

use App\Models\BranchDeployment;
use App\Models\DeploymentLog;
use App\Services\PreviewRepair\PreviewFailureFingerprint;

function restFailedRebuild(string $reason = 'rebuild: whatever'): BranchDeployment
{
    return BranchDeployment::factory()->failed($reason)->create();
}

function restLogFailedCommand(BranchDeployment $deployment, string $output, string $phase = 'refresh'): void
{
    DeploymentLog::record($deployment, 'error', $phase, '$ make')->chunks()->create(['chunk' => $output, 'created_at' => now()]);
}

it('normalizes what differs between two occurrences of one cause, and nothing else', function () {
    config()->set('yak.deployments.hostname_suffix', 'preview.test');
    $same = [
        'deployment containers' => ['in deploy-01m5m6fara66k0na6sjrfzy6ye failed', 'in deploy-01m50qzn7qpydww8cjdrh09kaz failed'],
        'task containers' => ['in task-ab-12 failed', 'in task-cd-99-x failed'],
        'preview hostnames' => ['GET app-one.preview.test refused', 'GET two.b.preview.test refused'],
        'commit shas' => ['at 38bca2bb2b10d3d9180f50bddf30cc5ff2b19417', 'at 4cd838f'],
        'timestamps and durations' => ['2026-10-26T13:46:31Z done 0.1s', '2026-01-02 01:02:03+02:00 done 12ms'],
        'clock times and step numbers' => ['13:46:31 #1 load', '1:02:03 #12 load'],
        'spacing and case' => ["ERROR:  Missing\n\nFile", 'error: missing file'],
    ];

    foreach ($same as $what => [$first, $second]) {
        expect(PreviewFailureFingerprint::normalize($first))->toBe(PreviewFailureFingerprint::normalize($second), $what);
    }

    expect(PreviewFailureFingerprint::normalize('missing script: build'))->not->toBe(PreviewFailureFingerprint::normalize('missing script: test'));
});

it('treats a failed deploy and a failed rebuild with one error as one cause, per repository', function () {
    $deploy = restFailedRebuild('deploy: Failed to start container: boom');
    $rebuild = BranchDeployment::factory()->for($deploy->repository)->failed('rebuild: Failed to start container: boom')->create();
    $elsewhere = restFailedRebuild('deploy: Failed to start container: boom');
    $fingerprint = PreviewFailureFingerprint::for($deploy);

    expect($fingerprint->hash)->toBe(PreviewFailureFingerprint::for($rebuild)->hash)
        ->not->toBe(PreviewFailureFingerprint::for($elsewhere)->hash)
        ->and($fingerprint->phase)->toBe('lifecycle')
        ->and($fingerprint->excerpt)->toBe('Failed to start container: boom');
});

it('takes the phase and output of the command that failed last', function () {
    $deployment = restFailedRebuild();
    DeploymentLog::record($deployment, 'error', 'cold_start', '$ docker compose up -d');
    restLogFailedCommand($deployment, "line one\nnpm ERR! missing script: build\n");
    DeploymentLog::record($deployment, 'error', 'lifecycle', 'Rebuild failed: whatever');

    $fingerprint = PreviewFailureFingerprint::for($deployment);

    expect($fingerprint->phase)->toBe('refresh')->and($fingerprint->excerpt)->toBe("line one\nnpm ERR! missing script: build");
});

it('ignores a command failure from an earlier run, and reads the phase from the message', function () {
    $deployment = restFailedRebuild('deploy: Deployment start timed out during phase: health_probe');
    restLogFailedCommand($deployment, 'old error');
    DeploymentLog::record($deployment, 'info', 'lifecycle', 'Starting container');
    DeploymentLog::record($deployment, 'info', 'refresh', '$ npm run build');
    DeploymentLog::record($deployment, 'error', 'lifecycle', 'Deploy failed: Deployment start timed out during phase: health_probe');

    $fingerprint = PreviewFailureFingerprint::for($deployment);

    expect($fingerprint->phase)->toBe('health_probe')->and($fingerprint->excerpt)->not->toContain('old error');
});

it('uses the failure reason for a command without output, and prefers an exception message to it', function () {
    $deployment = restFailedRebuild('rebuild: exit 2');
    DeploymentLog::record($deployment, 'error', 'refresh', '$ make');

    expect(PreviewFailureFingerprint::for($deployment)->excerpt)->toBe('exit 2');

    $fingerprint = PreviewFailureFingerprint::for(BranchDeployment::factory()->running()->create(), 'Command failed in container x (phase=refresh): exit 1');

    expect($fingerprint->excerpt)->toContain('exit 1')->and($fingerprint->phase)->toBe('refresh');
});

it('keeps the last twenty lines of output', function () {
    $deployment = restFailedRebuild();
    restLogFailedCommand($deployment, implode("\n", array_map(fn (int $line): string => "line {$line}", range(1, 30))));

    expect(PreviewFailureFingerprint::for($deployment)->excerpt)->toStartWith('line 11')->toEndWith('line 30');
});

it('keeps the error that follows colored dot lines, as plain text', function () {
    $deployment = restFailedRebuild();
    $dotLine = '  spatie/laravel-ray ' . str_repeat("\e[90m.\e[39m", 120) . " \e[32;1mDONE\e[39;22m\n";
    restLogFailedCommand($deployment, str_repeat($dotLine, 15) . "\e[31mnpm error\e[0m Exit handler never called!\n");

    expect(PreviewFailureFingerprint::for($deployment)->excerpt)->toEndWith("DONE\nnpm error Exit handler never called!")
        ->not->toContain("\e")
        ->not->toContain('[90m');
});

it('keeps the end of output that is too long', function () {
    $deployment = restFailedRebuild();
    restLogFailedCommand($deployment, str_repeat('x', 5000) . "\nmake: the real error");

    $excerpt = PreviewFailureFingerprint::for($deployment)->excerpt;

    expect($excerpt)->toEndWith('make: the real error')->and(mb_strlen($excerpt))->toBe(4000);
});
