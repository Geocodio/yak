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
use Illuminate\Process\FakeProcessResult;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Symfony\Component\Process\Exception\ProcessTimedOutException as SymfonyTimedOut;
use Symfony\Component\Process\Process as SymfonyProcess;

/**
 * Fakes the sandbox: the copy of the template starts, and the script ends with the given exit code and output.
 */
function fakeScriptStepSandbox(int $exitCode, string $output = '', string $errorOutput = ''): void
{
    Process::fake(function (PendingProcess $process) use ($exitCode, $output, $errorOutput) {
        $command = is_array($process->command) ? implode(' ', $process->command) : (string) $process->command;

        return match (true) {
            str_contains($command, 'yak-step.out') => Process::result($output, $errorOutput, $exitCode),
            str_starts_with($command, 'incus info ') => Process::result('', '', 1),
            str_starts_with($command, 'incus snapshot list ') => Process::result('ready,'),
            str_contains($command, 'systemctl is-system-running') => Process::result('running'),
            str_contains($command, '/opt/yak-plugins/.hash') => Process::result('', '', 1),
            default => Process::result(),
        };
    });
}

/**
 * @return list<string>
 */
function scriptStepSandboxCommands(): array
{
    $factory = Process::getFacadeRoot();
    $recorded = (new ReflectionProperty($factory, 'recorded'))->getValue($factory);

    return array_map(fn (array $pair): string => is_array($pair[0]->command) ? implode(' ', $pair[0]->command) : (string) $pair[0]->command, $recorded);
}

beforeEach(function (): void {
    Queue::fake();
    $this->repository = Repository::factory()->create(['slug' => 'acme/app', 'github_full_name' => 'acme/app', 'github_visibility' => GitHubVisibility::Private]);
    $this->person = User::factory()->create();
    $this->automation = Automation::factory()->active()->time()->create([
        'created_by_user_id' => $this->person->id,
        'claude_account_id' => ClaudeAccount::factory()->system()->create()->id,
        'repository' => 'acme/app',
        'repositories' => ['acme/app'],
        'steps' => [['step' => 'script', 'settings' => ['script' => "gh issue list\n"]]],
    ]);
    $this->run = fn (): AutomationRun => AutomationRun::factory()->create(['automation_id' => $this->automation->id, 'state' => AutomationRunState::Waiting, 'repository' => 'acme/app', 'acts_for_user_id' => $this->person->id]);
});

it('goes on when the script exits 0, with what it printed fenced into the payload', function (): void {
    fakeScriptStepSandbox(0, "Two issues are older than a week.\n");
    $run = ($this->run)();

    app()->call([new ProceedAutomationRunJob($run->id), 'handle']);

    $run->refresh();
    expect($run->state)->toBe(AutomationRunState::Running)
        ->and($run->payload)->toStartWith('```')->toContain('Two issues are older than a week.')
        ->and($run->script_exit_code)->toBe(0)
        ->and($run->script_output)->toBe("Two issues are older than a week.\n");

    $commands = scriptStepSandboxCommands();
    expect(collect($commands)->first(fn (string $command): bool => str_contains($command, 'cat > /tmp/yak-step.sh')))->toContain('sudo -u yak')
        ->and(collect($commands)->contains(fn (string $command): bool => (bool) preg_match('/^incus delete script-\d+-[a-z0-9]{8} --force/', $command)))->toBeTrue();

    expect(BoardRunsData::runs($this->automation, $this->person)[0]['script'])->toBe(['exitCode' => 0, 'output' => "Two issues are older than a week.\n"]);
});

it('skips the run when the script exits 78, with its last line as the headline', function (): void {
    fakeScriptStepSandbox(ScriptStep::NOTHING_TO_DO, "Checked 14 issues.\nNothing is older than a week.\n\n");
    $run = ($this->run)();

    app()->call([new ProceedAutomationRunJob($run->id), 'handle']);

    $run->refresh();
    expect($run->state)->toBe(AutomationRunState::Skipped)
        ->and($run->headline)->toBe('Nothing is older than a week.')
        ->and($run->thread_id)->toBeNull()
        ->and($run->script_exit_code)->toBe(78);
});

it('skips the run on exit 78 even when another step on the card found work', function (): void {
    fakeScriptStepSandbox(ScriptStep::NOTHING_TO_DO, "Not this week.\n");
    $other = Mockery::mock(CodeStep::class);
    $other->shouldReceive('defaults')->andReturn([]);
    $other->shouldReceive('items')->andReturn([new WorkItem('job', 'A slow job', null)]);
    app()->instance(CiTimingStep::class, $other);
    $this->automation->update(['steps' => [['step' => 'ci_timing'], ...$this->automation->steps]]);

    $result = app(AutomationStepGate::class)->run($this->automation->refresh(), 'acme/app', false);

    expect($result->shouldRun)->toBeFalse()->and($result->hasFailed)->toBeFalse()->and($result->say)->toBe('Not this week.');
});

it('lets a check fire again once its script skipped the run in the queued job, and not while a run goes on', function (int $exitCode, bool $isInIncident): void {
    fakeScriptStepSandbox($exitCode, "Nothing new.\n");
    $this->automation->forceFill(['check_state' => ['key' => 'k', 'readings' => [3.0, 12.0], 'inIncident' => true]])->save();
    $run = AutomationRun::factory()->create(['automation_id' => $this->automation->id, 'reason' => AutomationRunReason::Check, 'state' => AutomationRunState::Waiting, 'repository' => 'acme/app', 'acts_for_user_id' => $this->person->id]);

    app()->call([new ProceedAutomationRunJob($run->id), 'handle']);

    expect($this->automation->refresh()->check_state)->toEqual(['key' => 'k', 'readings' => [3, 12], 'inIncident' => $isInIncident]);
})->with([
    'nothing to do' => [ScriptStep::NOTHING_TO_DO, false],
    'went on' => [0, true],
]);

it('leaves a run alone that settled while its script ran, and starts no thread for it', function (): void {
    $run = ($this->run)();
    Process::fake(function (PendingProcess $process) use ($run) {
        $command = is_array($process->command) ? implode(' ', $process->command) : (string) $process->command;

        if (str_contains($command, 'yak-step.out')) {
            $run->forceFill(['state' => AutomationRunState::Failed, 'headline' => 'The steps before the agent did not finish.'])->save();

            return Process::result("Two issues.\n");
        }

        return str_contains($command, 'systemctl is-system-running') ? Process::result('running') : (str_starts_with($command, 'incus info ') ? Process::result('', '', 1) : Process::result());
    });

    app()->call([new ProceedAutomationRunJob($run->id), 'handle']);

    $run->refresh();
    expect($run->state)->toBe(AutomationRunState::Failed)
        ->and($run->headline)->toBe('The steps before the agent did not finish.')
        ->and($run->thread_id)->toBeNull();
});

it('fails the run with a short reason when the script exits otherwise or runs too long', function (int $exitCode, string $errorOutput, string $headline): void {
    fakeScriptStepSandbox($exitCode, "gh: command failed\n", $errorOutput);
    $run = ($this->run)();

    app()->call([new ProceedAutomationRunJob($run->id), 'handle']);

    $run->refresh();
    expect($run->state)->toBe(AutomationRunState::Failed)
        ->and($run->headline)->toBe($headline)
        ->and($run->thread_id)->toBeNull()
        ->and($run->script_exit_code)->toBe($exitCode);
})->with([
    'an error' => [2, '', 'The script exited with code 2: gh: command failed'],
    'its own 124, before the limit' => [124, '', 'The script exited with code 124: gh: command failed'],
    'the time limit' => [124, ScriptStep::TIMED_OUT_MARKER . "\n", 'The script ran longer than 120 seconds.'],
    'the time limit, killed after ignoring TERM' => [137, ScriptStep::TIMED_OUT_MARKER . "\n", 'The script ran longer than 120 seconds.'],
]);

it('marks the time limit only when timeout stopped the script, in real bash', function (string $body, int $exitCode, bool $hasTimedOut, int $limit): void {
    $directory = sys_get_temp_dir() . '/yak-step-' . Str::random(8);
    mkdir($directory);
    file_put_contents("{$directory}/step.sh", $body);

    $result = Process::run(['bash', '-c', ScriptStep::command($directory, "{$directory}/step", limit: $limit, killAfter: 1)]);

    expect($result->exitCode())->toBe($exitCode)
        ->and(str_contains($result->errorOutput(), ScriptStep::TIMED_OUT_MARKER))->toBe($hasTimedOut)
        ->and($result->output())->toStartWith('started');
    File::deleteDirectory($directory);
})->with([
    'stopped by TERM' => ["echo started\nsleep 10\n", 124, true, 1],
    'ignores TERM and is killed' => ["trap '' TERM\necho started\nsleep 10\n", 137, true, 1],
    // Bash counts whole seconds, so a script that ends at once can count as one second: these stay far from their limit.
    'exits 124 by itself' => ["echo started\nexit 124\n", 124, false, 60],
    'exits 137 by itself' => ["echo started\nexit 137\n", 137, false, 60],
]);

it('fails as a broken step, not the time limit, when making the sandbox times out', function (): void {
    $sandboxes = Mockery::mock(IncusSandboxManager::class);
    $sandboxes->shouldReceive('createContainer')->andThrow(new ProcessTimedOutException(new SymfonyTimedOut(new SymfonyProcess(['true']), SymfonyTimedOut::TYPE_GENERAL), new FakeProcessResult));
    $sandboxes->shouldReceive('destroy')->once();
    app()->instance(IncusSandboxManager::class, $sandboxes);

    $result = app(AutomationStepGate::class)->run($this->automation, 'acme/app', false);

    expect($result->hasFailed)->toBeTrue()
        ->and($result->say)->toBe('The step "script" failed, so nothing started.')
        ->and($result->script)->toBeNull();
});

it('fails the run and still removes the sandbox when the sandbox call itself times out', function (): void {
    $sandboxes = Mockery::mock(IncusSandboxManager::class);
    $sandboxes->shouldReceive('createContainer')->once();
    $sandboxes->shouldReceive('run')->with(Mockery::any(), 'cat > /tmp/yak-step.sh', Mockery::any(), Mockery::any(), Mockery::any())->andReturn(new FakeProcessResult);
    $sandboxes->shouldReceive('run')->andThrow(new ProcessTimedOutException(new SymfonyTimedOut(new SymfonyProcess(['true']), SymfonyTimedOut::TYPE_GENERAL), new FakeProcessResult));
    $sandboxes->shouldReceive('destroy')->once()->with(Mockery::pattern('/^script-\d+-[a-z0-9]{8}$/'));
    app()->instance(IncusSandboxManager::class, $sandboxes);

    $result = app(AutomationStepGate::class)->run($this->automation, 'acme/app', false);

    expect($result->hasFailed)->toBeTrue()
        ->and($result->say)->toBe('The script ran longer than 120 seconds.')
        ->and($result->script?->hasTimedOut)->toBeTrue();
});

it('keeps the last 16 KB of what the script printed, so its last line still says why it stopped', function (): void {
    fakeScriptStepSandbox(ScriptStep::NOTHING_TO_DO, str_repeat('a', ScriptStep::OUTPUT_LIMIT_BYTES) . "\nNothing new.\n");

    $result = app(AutomationStepGate::class)->run($this->automation, 'acme/app', false);

    expect(strlen((string) $result->script?->output))->toBe(strlen("[The output was cut to its last 16 KB.]\n") + ScriptStep::OUTPUT_LIMIT_BYTES)
        ->and($result->script?->output)->toStartWith('[The output was cut to its last 16 KB.]')->toEndWith("Nothing new.\n")
        ->and($result->say)->toBe('Nothing new.');
});
it('keeps the payload and the board readable when the script prints bytes that are not UTF-8', function (): void {
    fakeScriptStepSandbox(0, "caf\xe9 is \xff broken\n");
    $run = ($this->run)();

    app()->call([new ProceedAutomationRunJob($run->id), 'handle']);

    $run->refresh();
    expect($run->state)->toBe(AutomationRunState::Running)
        ->and($run->payload)->toContain('caf?')->toContain('broken')
        ->and(json_encode(BoardRunsData::runs($this->automation, $this->person), JSON_THROW_ON_ERROR))->toContain('broken');
});

it('removes the forwarded variables and build credentials from what the script printed', function (): void {
    config(['yak.agent_passthrough_env' => 'NPM_TOKEN']);
    putenv('NPM_TOKEN=npm-secret-value');
    $this->repository->update(['build_credentials' => ['REGISTRY_PASSWORD' => 'registry-secret']]);
    fakeScriptStepSandbox(ScriptStep::NOTHING_TO_DO, "token npm-secret-value\nlogin registry-secret\n");

    $result = app(AutomationStepGate::class)->run($this->automation, 'acme/app', false);
    putenv('NPM_TOKEN');

    expect($result->script?->output)->not->toContain('npm-secret-value')->not->toContain('registry-secret')
        ->and($result->say)->not->toContain('registry-secret');
});

it('runs in a limited sandbox for a public repository', function (): void {
    fakeScriptStepSandbox(0, 'ok');
    $isLimited = fn (): bool => collect(scriptStepSandboxCommands())->contains(fn (string $command): bool => str_contains($command, 'file delete script-') && str_contains($command, 'mcp-config.json'));

    app(AutomationStepGate::class)->run($this->automation, 'acme/app', false);
    expect($isLimited())->toBeFalse();

    $this->repository->update(['github_visibility' => GitHubVisibility::Public]);
    app(AutomationStepGate::class)->run($this->automation, 'acme/app', false);
    expect($isLimited())->toBeTrue();
});

it('queues a card with a script even for a caller that runs other steps itself, such as a check or a follow-up', function (): void {
    Process::fake();

    [$run] = app(AutomationRunner::class)->startFor($this->automation, AutomationRunReason::Check, repository: 'acme/app', reading: 12.0, checkText: 'Open issues went from 4 to 12.');

    expect($run->state)->toBe(AutomationRunState::Waiting);
    Queue::assertPushed(ProceedAutomationRunJob::class, fn (ProceedAutomationRunJob $job): bool => $job->runId === $run->id && $job->checkText === 'Open issues went from 4 to 12.' && $job->queue === 'yak-scripts' && $job->timeout === ProceedAutomationRunJob::SCRIPT_TIMEOUT_SECONDS);
    Process::assertNothingRan();
});

it('never runs the script in a web request: the run goes on in a queued job', function (): void {
    Process::fake();

    $this->actingAs($this->person)->post(route('automations.run-now', $this->automation), ['revision' => $this->automation->revision()])->assertSessionHas('success');

    Queue::assertPushed(ProceedAutomationRunJob::class);
    Process::assertNothingRan();

    // Called from a request after all, the step refuses before it makes a sandbox.
    (fn () => $this->isRunningInConsole = false)->call(app());
    $result = app(AutomationStepGate::class)->run($this->automation, 'acme/app', false);

    expect($result->hasFailed)->toBeTrue()->and($result->say)->toBe('A script runs only in a queued job.');
    Process::assertNothingRan();
});

it('asks for consent again when somebody else adds or changes the script', function (array $steps): void {
    $this->automation->update(['consented_version_id' => app(AutomationVersions::class)->snapshot($this->automation, $this->person)->id]);

    app(AutomationVersions::class)->save($this->automation, ['steps' => $steps], User::factory()->admin()->create());

    $automation = $this->automation->refresh();
    expect($automation->is_active)->toBeFalse()
        ->and($automation->currentVersion->card['steps'][0]['settings']['script'])->toBe(trim($steps[0]['settings']['script']));
})->with([
    'a changed script' => [[['step' => 'script', 'settings' => ['script' => "gh issue list --state all\n"]]]],
    'a script next to another step' => [[['step' => 'script', 'settings' => ['script' => "gh issue list\n"]], ['step' => 'ci_timing', 'settings' => []]]],
]);

it('lets only a person who may edit the automation set a script, never on a built-in or in a proposal', function (): void {
    $steps = ['steps' => [['step' => 'script', 'settings' => ['script' => 'exit 78']]]];

    $this->actingAs(User::factory()->create())->patch(route('automations.update', $this->automation), $steps)->assertForbidden();
    $this->actingAs($this->person)->patch(route('automations.update', $this->automation), $steps)->assertSessionHasNoErrors();
    expect($this->automation->refresh()->steps)->toBe($steps['steps']);
    $this->actingAs($this->person)->patch(route('automations.update', $this->automation), ['steps' => [['step' => 'script', 'settings' => ['script' => str_repeat('a', 20001)]]]])->assertSessionHasErrors('steps');

    $builtIn = app(BuiltInAutomations::class)->row(BuiltInAutomation::FlakyTests);
    $this->actingAs(User::factory()->admin()->create())->patch(route('automations.update', $builtIn), $steps)->assertSessionHasErrors('steps');

    expect(app(AutomationProposal::class)->validate($this->person, ['name' => 'Old issues', 'prompt' => 'Close old issues.', 'trigger' => 'time', 'steps' => [['step' => 'script', 'settings' => ['script' => 'exit 0']]]]))
        ->toContain('A script step is written by a person on the board.');
});
