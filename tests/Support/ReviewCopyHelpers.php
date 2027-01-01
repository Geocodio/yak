<?php

use App\Channels\GitHub\AppService;
use App\Jobs\Reviews\RunReviewBuildJob;
use App\Jobs\Reviews\RunReviewCopyJob;
use App\Models\Repository;
use App\Models\ReviewBuild;
use App\Models\ReviewCopy;
use App\Models\User;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;

const REVIEW_HEAD = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
const REVIEW_BASE = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

/** A repository with a recipe, a GitHub that answers for pull request 7, and a sandbox server that takes every command. */
function reviewWorld(object $test, array $pullRequest = []): void
{
    config(['yak.channels.github.installation_id' => 7, 'yak.deployments.hostname_suffix' => 'yak.test']);
    $test->person = User::factory()->create();
    $test->repository = Repository::factory()->create(['slug' => 'acme/widgets', 'github_full_name' => 'acme/widgets', 'current_template_version' => 4, 'sandbox_snapshot' => 'yak-tpl-widgets/ready-v4', 'preview_manifest' => ['port' => 8000, 'health_probe_path' => '/up', 'cold_start' => 'start-the-app']]);
    $test->pullRequest = [...['number' => 7, 'state' => 'open', 'title' => 'Totals', 'body' => 'Shows the total.', 'user' => ['login' => 'sam', 'type' => 'User', 'id' => 5], 'head' => ['sha' => REVIEW_HEAD, 'ref' => 'totals', 'repo' => ['full_name' => 'acme/widgets']], 'base' => ['sha' => REVIEW_BASE, 'ref' => 'main', 'repo' => ['full_name' => 'acme/widgets']]], ...$pullRequest];
    $test->authorRole = 'write';
    $test->gitHubWrites = [];
    app()->instance(AppService::class, Mockery::mock(AppService::class, function ($mock) use ($test): void {
        $mock->shouldReceive('getPullRequestOrFail')->andReturnUsing(fn (): array => $test->pullRequest);
        $mock->shouldReceive('collaboratorPermission')->andReturnUsing(fn (): array => ['role_name' => $test->authorRole, 'user' => ['id' => 5]]);
        $mock->shouldReceive('installationAccountLogin')->andReturn('acme');
        $mock->shouldReceive('listPullRequestFilesOrFail')->andReturn([]);
        $mock->shouldReceive('listCheckRuns')->andReturn([]);
        $mock->shouldReceive('getInstallationToken', 'getScopedInstallationToken')->andReturn('ghs_token');
        $mock->shouldReceive('getBotUserId')->andReturn(1);

        // Every other method that can change something on GitHub. A job can catch an error, so each call is kept too.
        foreach (get_class_methods(AppService::class) as $method) {
            if (preg_match('/^(add|comment|create|delete|dismiss|merge|reply|request|resolve|update)[A-Z]/', $method) === 1) {
                $mock->shouldReceive($method)->andReturnUsing(function () use ($test, $method): never {
                    $test->gitHubWrites[] = $method;

                    throw new RuntimeException("{$method} writes to GitHub.");
                });
            }
        }

        $mock->shouldIgnoreMissing();
    }));
    Http::fake(['http://10.0.0.5:8000/up' => Http::response('ok')]);
    $test->ran = [];
    $test->caseAnswers = [];
    $test->commandFailures = [];
    $test->commandAnswers = [];
    $test->caseRuns = [];
    Process::fake(function (PendingProcess $process) use ($test) {
        $command = is_array($process->command) ? implode(' ', $process->command) : $process->command;
        $test->ran[] = $command;

        foreach ($test->commandFailures as $part => $message) {
            if (str_contains($command, $part)) {
                return Process::result('', $message, 1);
            }
        }

        foreach ($test->commandAnswers as $part => $output) {
            if (str_contains($command, $part)) {
                return $output instanceof Closure ? $output($command, $process) : Process::result($output);
            }
        }

        if (str_contains($command, 'yak-case run')) {
            $input = json_decode((string) $process->input, true);
            $test->caseRuns[] = $input;
            $answer = $input['action'] === 'save' ? ($test->caseAnswers[$input['save']] ?? []) : (($test->caseAnswers[$input['case']['name']] ?? null) instanceof Closure ? $test->caseAnswers[$input['case']['name']]($input) : ($test->caseAnswers[$input['case']['name']] ?? []));

            return Process::result("noise\n@@yak-case-result@@" . json_encode(['ok' => true, 'error' => null, 'page' => '/orders/12', 'steps' => $input['case']['steps'] ?? [], 'expect' => $input['case']['expect'] ?? [], 'ran' => [['command' => 'php seed.php', 'output' => '', 'ok' => true]], 'session' => ['cookies' => [['name' => 'app_session', 'value' => 'abc%3D', 'path' => '/', 'httpOnly' => true]], 'storage' => ['theme' => 'dark']], ...$answer]));
        }

        return match (true) {
            str_contains($command, 'is-system-running') => Process::result('running'),
            str_contains($command, 'plan.json') => Process::result(json_encode($test->plan ?? [])),
            preg_match('/^incus list .*?(deploy-[a-z0-9-]+)/', $command, $listed) === 1 => Process::result("{$listed[1]},10.0.0.5 (eth0)"),
            str_contains($command, 'MemAvailable') || str_contains($command, 'meminfo') => Process::result('MemAvailable: 900000000 kB'),
            default => Process::result(''),
        };
    });
}

/** Also makes the build that the start waits for, and then starts the copy from it. */
function runReviewCopyJob(ReviewCopy $copy, string $action): ReviewCopy
{
    app()->call([new RunReviewCopyJob($copy->id, $action), 'handle']);

    if (($copy->refresh()->review_state['code'] ?? null) === 'building') {
        runReviewBuild(ReviewBuild::query()->withoutGlobalScopes()->findOrFail($copy->review_state['build']));
        app()->call([new RunReviewCopyJob($copy->id, 'start'), 'handle']);
    }

    return $copy->refresh();
}

function runReviewBuild(ReviewBuild $build, string $action = 'build'): ?ReviewBuild
{
    app()->call([new RunReviewBuildJob($build->id, $action), 'handle']);

    return $build->fresh();
}

function reviewCopyOf(User $person, string $side = 'head'): ?ReviewCopy
{
    return ReviewCopy::query()->withoutGlobalScopes()->where('review_user_id', $person->id)->where('review_side', $side)->first();
}
