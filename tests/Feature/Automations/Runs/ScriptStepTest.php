<?php

use App\Enums\AutomationRunReason;
use App\Enums\AutomationRunState;
use App\Enums\BuiltInAutomation;
use App\Enums\GitHubVisibility;
use App\Http\Resources\AutomationBoard\BoardRunsData;
use App\Jobs\Automations\ProceedAutomationRunJob;
use App\Models\Automation;
use App\Models\AutomationRun;
use App\Models\ClaudeAccount;
use App\Models\Repository;
use App\Models\User;
use App\Services\Automations\AutomationProposal;
use App\Services\Automations\AutomationRunner;
use App\Services\Automations\AutomationStepGate;
use App\Services\Automations\AutomationVersions;
use App\Services\Automations\BuiltInAutomations;
use App\Services\Automations\Steps\CiTimingStep;
use App\Services\Automations\Steps\CodeStep;
use App\Services\Automations\Steps\ScriptStep;
use App\Services\Automations\Steps\WorkItem;
use App\Services\IncusSandboxManager;
use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Process\Factory;
use Illuminate\Process\FakeProcessResult;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Symfony\Component\Process\Exception\ProcessTimedOutException as SymfonyTimedOut;
use Symfony\Component\Process\Process as SymfonyProcess;

require_once __DIR__ . '/Helpers.php';

function runsAreaCommand(PendingProcess $process): string
{
    return is_array($process->command) ? implode(' ', $process->command) : (string) $process->command;
}

/**
 * The copy of the template starts, and the script ends with the given exit code and output.
 *
 * @param  Closure(): void|null  $whileItRuns
 */
function runsAreaScript(int $exitCode, string $output = '', string $errorOutput = '', ?Closure $whileItRuns = null): void
{
    Process::fake(function (PendingProcess $process) use ($exitCode, $output, $errorOutput, $whileItRuns) {
        $command = runsAreaCommand($process);

        if (str_contains($command, 'yak-step.out')) {
            $whileItRuns && $whileItRuns();

            // Like the real command, it returns only the end of what the script printed.
            preg_match('/tail -c (\d+)/', $command, $tail);

            return Process::result(substr($output, -(int) $tail[1]), $errorOutput, $exitCode);
        }

        return match (true) {
            str_starts_with($command, 'incus info ') => Process::result('', '', 1),
            str_starts_with($command, 'incus snapshot list ') => Process::result('ready,'),
            str_contains($command, 'systemctl is-system-running') => Process::result('running'),
            str_contains($command, '/opt/yak-plugins/.hash') => Process::result('', '', 1),
            default => Process::result(),
        };
    });
}

beforeEach(function (): void {
    $this->fresh = function (): void {
        Queue::fake();
        Mail::fake();
        Process::swap(new Factory);
    };
    $this->repository = Repository::factory()->create(['slug' => 'acme/app', 'github_full_name' => 'acme/app']);
    $this->person = User::factory()->create();
    $this->automation = Automation::factory()->active()->time()->create([
        'created_by_user_id' => $this->person->id,
        'claude_account_id' => ClaudeAccount::factory()->system()->create()->id,
        'repository' => 'acme/app',
        'repositories' => ['acme/app'],
        'steps' => [['step' => 'script', 'settings' => ['script' => "gh issue list\n"]]],
    ]);
    $this->gate = fn (bool $isDryRun = false) => app(AutomationStepGate::class)->run($this->automation->refresh(), 'acme/app', $isDryRun);
    $this->job = function (array $attributes = []): AutomationRun {
        $run = AutomationRun::factory()->create(['automation_id' => $this->automation->id, 'state' => AutomationRunState::Waiting, 'repository' => 'acme/app', 'acts_for_user_id' => $this->person->id, ...$attributes]);
        app()->call([new ProceedAutomationRunJob($run->id), 'handle']);

        return $run->refresh();
    };
});

it('goes on, skips or fails by how the script ended', function (): void {
    runsAreaTogether($this, [
        'goes on when the script exits 0, with what it printed as data, also bytes that are not UTF-8' => function (): void {
            $printed = "Two issues are older than a week.\ncaf?\n";
            runsAreaScript(0, "Two issues are older than a week.\ncaf\xe9\n");

            $this->automation->forceFill(['check_state' => ['inIncident' => true]])->save();

            $run = ($this->job)(['reason' => AutomationRunReason::Check]);

            expect($run->state)->toBe(AutomationRunState::Running)
                ->and($this->automation->refresh()->check_state['inIncident'])->toBeTrue()
                ->and($run->payload)->toStartWith('```')->toContain('Two issues are older than a week.')->toContain('caf?')
                ->and($run->only(['script_exit_code', 'script_output']))->toBe(['script_exit_code' => 0, 'script_output' => $printed])
                ->and(BoardRunsData::runs($this->automation, $this->person)[0]['script'])->toBe(['exitCode' => 0, 'output' => $printed]);
            Process::assertRan(fn (PendingProcess $process): bool => str_contains(runsAreaCommand($process), 'cat > /tmp/yak-step.sh') && str_contains(runsAreaCommand($process), 'sudo -u yak') && $process->input === "gh issue list\n");
            Process::assertRan(fn (PendingProcess $process): bool => preg_match('/^incus delete script-\d+-[a-z0-9]{8} --force/', runsAreaCommand($process)) === 1);
        },
        'skips or fails the run by the exit code, and keeps the code on the run' => [function (int $exitCode, AutomationRunState $state, string $headline): void {
            runsAreaScript($exitCode, "Checked 14 issues.\nNothing is older than a week.\n\n");

            $this->automation->forceFill(['check_state' => ['inIncident' => true]])->save();

            $run = ($this->job)(['reason' => AutomationRunReason::Check]);

            expect($run->only(['state', 'headline', 'thread_id', 'script_exit_code']))->toBe(['state' => $state, 'headline' => $headline, 'thread_id' => null, 'script_exit_code' => $exitCode])
                // A skipped check told nobody, so it may fire again; a failed one stays in its incident.
                ->and($this->automation->refresh()->check_state['inIncident'])->toBe($state === AutomationRunState::Failed);
        }, [
            'nothing to do' => [78, AutomationRunState::Skipped, 'Nothing is older than a week.'],
            'an error' => [2, AutomationRunState::Failed, 'The script exited with code 2: Nothing is older than a week.'],
        ]],
        'says why the script stopped the run' => function (): void {
            $cases = [
                'nothing, without words' => [78, '', false, false, 'The script found nothing to do.'],
                'error without words' => [2, '', false, true, 'The script exited with code 2.'],
                'its own 124' => [124, "gh: command failed\n", false, true, 'The script exited with code 124: gh: command failed'],
                'the time limit' => [124, "x\n", true, true, 'The script ran longer than 120 seconds.'],
                'killed after TERM' => [137, "x\n", true, true, 'The script ran longer than 120 seconds.'],
            ];

            $results = array_map(function (array $case): array {
                Process::swap(new Factory);
                runsAreaScript($case[0], $case[1], $case[2] ? ScriptStep::TIMED_OUT_MARKER . "\n" : '');
                $result = ($this->gate)();

                return [$result->shouldRun, $result->hasFailed, $result->say, $result->script?->exitCode];
            }, $cases);

            expect($results)->toBe(array_map(fn (array $case): array => [false, $case[3], $case[4], $case[0]], $cases));
        },
        'stops on exit 78 even when another step found work' => function (): void {
            runsAreaScript(78, "Not this week.\n");
            $other = Mockery::mock(CodeStep::class);
            $other->shouldReceive('defaults')->andReturn([]);
            $other->shouldReceive('items')->andReturn([new WorkItem('job', 'A slow job', null)]);
            $this->app->instance(CiTimingStep::class, $other);
            $this->automation->update(['steps' => [['step' => 'ci_timing'], ...$this->automation->steps]]);

            $result = ($this->gate)();

            expect([$result->shouldRun, $result->hasFailed, $result->say])->toBe([false, false, 'Not this week.']);
        },
        'leaves a run alone that settled while its script ran' => function (): void {
            runsAreaScript(0, "Two issues.\n", whileItRuns: fn () => AutomationRun::query()->sole()->forceFill(['state' => AutomationRunState::Failed, 'headline' => 'Lost.'])->save());

            $run = ($this->job)();

            expect($run->only(['state', 'headline', 'thread_id']))->toBe(['state' => AutomationRunState::Failed, 'headline' => 'Lost.', 'thread_id' => null]);
        },
    ]);
});

it('runs the script in a sandbox of its own that it removes, without secrets in what it keeps', function (): void {
    runsAreaTogether($this, [
        'tells a sandbox that could not be made from a script over its limit, and removes it both times' => [function (bool $isMade, string $say): void {
            $timeout = new ProcessTimedOutException(new SymfonyTimedOut(new SymfonyProcess(['true']), SymfonyTimedOut::TYPE_GENERAL), new FakeProcessResult);
            $sandboxes = Mockery::mock(IncusSandboxManager::class);
            $create = $sandboxes->shouldReceive('createContainer')->once();
            $isMade || $create->andThrow($timeout);
            $sandboxes->shouldReceive('run')->with(Mockery::any(), 'cat > /tmp/yak-step.sh', Mockery::any(), Mockery::any(), Mockery::any())->andReturn(new FakeProcessResult);
            $sandboxes->shouldReceive('run')->andThrow($timeout);
            $sandboxes->shouldReceive('destroy')->once()->with(Mockery::pattern('/^script-\d+-[a-z0-9]{8}$/'));
            $this->app->instance(IncusSandboxManager::class, $sandboxes);

            $result = ($this->gate)();

            expect([$result->hasFailed, $result->say, $result->script?->hasTimedOut])->toBe([true, $say, $isMade ? true : null]);
        }, [
            'not made' => [false, 'The step "script" failed, so nothing started.'],
            'script timed out' => [true, 'The script ran longer than 120 seconds.'],
        ]],
        'keeps the last 16 KB of what the script printed, so its last line still says why' => [function (int $extra, bool $isCut): void {
            $output = str_repeat('a', 16384 - strlen("\nNothing new.\n") + $extra) . "\nNothing new.\n";
            runsAreaScript(78, $output);

            $result = ($this->gate)();

            expect($result->script?->output)->toBe($isCut ? "[The output was cut to its last 16 KB.]\n" . substr($output, 1) : $output)
                ->and($result->say)->toBe('Nothing new.');
        }, [[0, false], [1, true]]],
        'removes forwarded variables and build credentials from what the script printed' => function (): void {
            config(['yak.agent_passthrough_env' => 'NPM_TOKEN']);
            putenv('NPM_TOKEN=npm-secret-value');
            $this->repository->update(['build_credentials' => ['REGISTRY_PASSWORD' => 'registry-secret']]);
            runsAreaScript(78, "token npm-secret-value\nlogin registry-secret\n");

            $result = ($this->gate)();
            putenv('NPM_TOKEN');

            expect($result->script?->output)->toContain('token ')->not->toContain('npm-secret-value')->not->toContain('registry-secret')
                ->and($result->say)->not->toContain('registry-secret');
        },
        'removes them from long output too' => [function (string $secret, int $copies, int $bytesAfter): void {
            $this->repository->update(['build_credentials' => ['REGISTRY_PASSWORD' => $secret]]);
            runsAreaScript(0, str_repeat($secret, $copies) . str_repeat('.', $bytesAfter) . "\nDone.\n");

            $result = ($this->gate)();

            $output = (string) $result->script?->output;
            $pieces = array_filter(str_split($secret, 4), fn (string $piece): bool => str_contains($output, $piece));

            expect($pieces)->toBe([])
                ->and($output)->toEndWith("\nDone.\n")
                ->and(strlen($output))->toBeLessThanOrEqual(ScriptStep::OUTPUT_LIMIT_BYTES + 40);
        }, (function (): array {
            $short = 'Qx7#Lm2$Vb9!Zt4&Kp';
            $long = implode('', array_map(fn (int $part): string => hash('sha256', "part {$part}"), range(1, 80)));

            return [
                'one byte over the limit' => [$short, 1, 16385 - 18 - 7],
                'halfway over the limit' => [$short, 1, 16384 - 9 - 7],
                'at the start of what is read' => [$short, 1, 16384 + 4096 - 9 - 7],
                'many times' => [$short, 1000, 9000],
                'a long value' => [$long, 1, 16384 - 2000],
                'a long value, many times' => [$long, 6, 16000],
            ];
        })()],
        'limits the sandbox of a public repository only' => [function (GitHubVisibility $visibility, bool $isLimited): void {
            runsAreaScript(0, 'ok');
            $this->repository->update(['github_visibility' => $visibility]);

            ($this->gate)();

            $limit = fn (PendingProcess $process): bool => str_contains(runsAreaCommand($process), 'file delete script-') && str_contains(runsAreaCommand($process), 'mcp-config.json');
            $isLimited ? Process::assertRan($limit) : Process::assertNotRan($limit);
        }, [
            [GitHubVisibility::Private, false],
            [GitHubVisibility::Public, true],
        ]],
    ]);
});

it('takes a script only from a person who may edit, and runs it only in a queued job', function (): void {
    runsAreaTogether($this, [
        'runs nothing for an empty script or a dry run' => function (): void {
            Process::fake();

            $dry = ($this->gate)(isDryRun: true);
            $this->automation->update(['steps' => [['step' => 'script', 'settings' => ['script' => " \n"]]]]);
            $empty = ($this->gate)();

            expect([$dry->hasFailed, $dry->say])->toBe([false, 'A dry run does not run the script.'])
                ->and([$empty->hasFailed, $empty->say])->toBe([true, 'The script is empty.']);
            Process::assertNothingRan();
        },
        'queues a card with a script on its own queue, also for a caller that runs other steps itself' => function (): void {
            Process::fake();

            [$run] = app(AutomationRunner::class)->startFor($this->automation, AutomationRunReason::Check, repository: 'acme/app', reading: 12.0, checkText: 'Open issues went from 4 to 12.');

            expect($run->state)->toBe(AutomationRunState::Waiting);
            Queue::assertPushed(ProceedAutomationRunJob::class, fn (ProceedAutomationRunJob $job): bool => $job->runId === $run->id && $job->checkText === 'Open issues went from 4 to 12.' && $job->queue === 'yak-scripts' && $job->timeout === 870);
            Process::assertNothingRan();
        },
        'asks for consent again when somebody else adds or changes the script' => [function (array $steps): void {
            $this->automation->update(['consented_version_id' => app(AutomationVersions::class)->snapshot($this->automation, $this->person)->id]);

            app(AutomationVersions::class)->save($this->automation, ['steps' => $steps], User::factory()->admin()->create());

            expect($this->automation->refresh()->is_active)->toBeFalse()
                ->and($this->automation->currentVersion->card['steps'][0]['settings']['script'])->toBe(trim($steps[0]['settings']['script']));
        }, [
            'a changed script' => [[['step' => 'script', 'settings' => ['script' => "gh issue list --state all\n"]]]],
            'a script next to another step' => [[['step' => 'script', 'settings' => ['script' => "gh issue list\n"]], ['step' => 'ci_timing', 'settings' => []]]],
        ]],
        'lets only a person who may edit the automation set a script, never on a built-in or in a proposal' => function (): void {
            $steps = fn (string $script): array => ['steps' => [['step' => 'script', 'settings' => ['script' => $script]]]];
            $update = route('automations.update', $this->automation);

            $this->actingAs(User::factory()->create())->patch($update, $steps('exit 78'))->assertForbidden();
            $this->actingAs($this->person)->patch($update, $steps(str_repeat('a', 20001)))->assertSessionHasErrors('steps');
            $this->patch($update, $steps(str_repeat('a', 20000)))->assertSessionHasNoErrors();
            expect($this->automation->refresh()->steps)->toBe($steps(str_repeat('a', 20000))['steps']);

            $builtIn = app(BuiltInAutomations::class)->row(BuiltInAutomation::FlakyTests);
            $this->actingAs(User::factory()->admin()->create())->patch(route('automations.update', $builtIn), $steps('exit 78'))->assertSessionHasErrors('steps');

            expect(app(AutomationProposal::class)->validate($this->person, ['name' => 'Old issues', ...$steps('exit 0')]))->toContain('A script step is written by a person on the board.');
        },
        'never runs the script in a web request' => function (): void {
            Process::fake();

            $this->actingAs($this->person)->post(route('automations.run-now', $this->automation), ['revision' => $this->automation->revision()])->assertSessionHas('success');
            Queue::assertPushed(ProceedAutomationRunJob::class);

            // Called from a request after all, the step refuses before it makes a sandbox.
            (fn () => $this->isRunningInConsole = false)->call(app());
            $result = ($this->gate)();

            expect([$result->hasFailed, $result->say])->toBe([true, 'A script runs only in a queued job.']);
            Process::assertNothingRan();
        },
    ]);
});
