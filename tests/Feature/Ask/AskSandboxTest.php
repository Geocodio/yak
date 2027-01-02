<?php

use App\Channels\GitHub\AppService;
use App\Enums\AskMessageState;
use App\Enums\AskSandboxState;
use App\Enums\GitHubVisibility;
use App\Jobs\Ask\AnswerAskToolCallJob;
use App\Jobs\Ask\PrepareAskSandboxJob;
use App\Models\AskMessage;
use App\Models\AskSandbox;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\User;
use App\Services\Ask\AskConversation;
use App\Services\Ask\AskRoom;
use App\Services\Ask\AskSandboxes;
use App\Services\Threads\SandboxCapacity;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Process\Exceptions\ProcessTimedOutException;
use Illuminate\Process\Factory as ProcessFactory;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Symfony\Component\Process\Exception\ProcessTimedOutException as SymfonyTimedOutException;
use Symfony\Component\Process\Process as SystemProcess;

require_once __DIR__ . '/../../Support/AskHelpers.php';

beforeEach(function (): void {
    askWorld();
    $this->person = User::factory()->create();
    $this->repository = Repository::factory()->create(['slug' => 'acme/widgets', 'sandbox_snapshot' => 'yak-tpl-widgets/v3', 'default_branch' => 'main', 'github_visibility' => GitHubVisibility::Private]);
    $this->github = $this->mock(AppService::class, function ($mock): void {
        $mock->shouldReceive('getScopedInstallationToken')->andReturn('ghs_readonlytoken')->byDefault();
        $mock->shouldReceive('revokeInstallationToken')->byDefault();
        $mock->shouldReceive('getPullRequestOrFail')->andReturn(['base' => ['sha' => 'base999']])->byDefault();
    });
    config(['yak.channels.github.installation_id' => 7]);
});

function askSandbox(User $person, Repository $repository, AskSandboxState $state = AskSandboxState::Awake, int $quietMinutes = 0): AskSandbox
{
    return AskSandbox::query()->create(['user_id' => $person->id, 'repository_id' => $repository->id, 'container' => 'yak-ask-box-' . Str::lower(Str::random(8)), 'state' => $state, 'last_used_at' => now()->subMinutes($quietMinutes)]);
}

/** Runs the queued tool call of the open question. Returns the job, so a test can look at its release. */
function askToRunInRepository(User $person, array $input): Job
{
    $session = askSessionOf($person);
    askClaudeSays($session, ['type' => 'yak.tool_call', 'call_id' => (string) Str::uuid(), 'tool' => 'run_in_repository', 'input' => $input]);
    /** @var AnswerAskToolCallJob $job */
    $job = Queue::pushed(AnswerAskToolCallJob::class)->last();
    $queueJob = Mockery::mock(Job::class);
    $queueJob->shouldReceive('release')->andReturnNull();
    $job->setJob($queueJob);
    app()->call([$job, 'handle']);

    return $queueJob;
}

test('only a question that names a repository starts its sandbox early, when a place is free', function (): void {
    askYak($this->person, 'What should we call it?');
    askYak(User::factory()->create(), 'Is acme/widgets-old or mywidgets still used?');
    $known = User::factory()->create();
    askSandbox($known, $this->repository);
    askYak($known, 'How do widgets log in?');
    Queue::assertNotPushed(PrepareAskSandboxJob::class);

    askYak(User::factory()->create(), 'How do widgets log in?');
    Queue::assertPushed(PrepareAskSandboxJob::class, fn (PrepareAskSandboxJob $job): bool => $job->repositoryId === $this->repository->id && $job->pullRequest === 0);

    Queue::fake();
    config(['yak.ask.places' => 1]);
    askYak(User::factory()->create(), 'And acme/widgets?');
    Queue::assertNotPushed(PrepareAskSandboxJob::class);
});

test('a question on a thread starts the sandbox of its repository, but not of a thread the person cannot read', function (string $visibility, bool $isStarted): void {
    $thread = Thread::factory()->create(['repo' => 'acme/widgets', 'visibility' => $visibility, 'created_by_user_id' => User::factory()]);

    askYak($this->person, 'Why?', "/threads/{$thread->public_id}");

    Queue::assertPushed(PrepareAskSandboxJob::class, $isStarted ? 1 : 0);
})->with([['team', true], ['private', false]]);

test('the early start makes the sandbox of that person and repository', function (): void {
    app()->call([new PrepareAskSandboxJob($this->person->id, $this->repository->id), 'handle']);

    expect(AskSandbox::query()->sole())->user_id->toBe($this->person->id)->repository_id->toBe($this->repository->id)->state->toBe(AskSandboxState::Awake);
});

test('a command runs on the new code, in a copy that has lost its network, and the token is not in any command', function (): void {
    askHost([' rg login' => "app/Login.php\n"]);
    $this->github->shouldReceive('getScopedInstallationToken')->once()->with(7, ['widgets'], ['contents' => 'read', 'metadata' => 'read'])->andReturn('ghs_readonlytoken');
    $this->github->shouldReceive('revokeInstallationToken')->once()->with('ghs_readonlytoken');
    askYak($this->person, 'Where is the code?');
    askToRunInRepository($this->person, ['repository' => 'acme/widgets', 'command' => 'rg login']);
    expect($this->person->askMessages()->sole()->repository_ids)->toBe([$this->repository->id]);

    expect(askCommandsTo(askSessionOf($this->person), 'tool_result')[0])->content->toBe('app/Login.php')->is_error->toBeFalse()
        ->and(AskSandbox::query()->sole()->container)->toStartWith('yak-ask-box-');
    $order = [];
    Process::assertDidntRun(function ($process) use (&$order): bool {
        $command = askCommand($process);

        foreach (['copy' => 'incus copy yak-tpl-widgets/v3 yak-ask-box-', 'private access' => '/home/yak/mcp-config.json', 'memory' => 'limits.memory=', 'code' => 'https://github.com/acme/widgets.git', 'cut' => 'eth0 none', 'check' => '/sys/class/net', 'run' => 'rg login'] as $name => $part) {
            if (str_contains($command, $part)) {
                $order[] = $name;
            }
        }

        return str_contains($command, 'ghs_readonlytoken');
    });
    Process::assertRan(fn ($process): bool => str_contains(askCommand($process), 'setpriv --reuid=1001 --regid=1001 --init-groups -- bash -c') && str_contains(askCommand($process), 'core.hooksPath=/dev/null'));
    expect(array_values(array_unique($order)))->toBe(['copy', 'memory', 'private access', 'code', 'cut', 'check', 'run']);
    Process::assertRan(fn ($process): bool => str_contains(askCommand($process), 'setpriv --reuid=1001 --regid=1001 --init-groups -- timeout --kill-after=5 60 bash -c rg login'));
});

test('a public repository needs no token', function (): void {
    $this->repository->update(['github_visibility' => GitHubVisibility::Public]);
    $this->github->shouldReceive('getScopedInstallationToken')->never();
    $this->github->shouldReceive('revokeInstallationToken')->never();

    app(AskSandboxes::class)->run($this->person, $this->repository, 'ls', 5);

    expect(AskSandbox::query()->sole()->state)->toBe(AskSandboxState::Awake);
});

test('a sandbox of a pull request holds its commit and its base, and is made again for a newer commit', function (): void {
    askHost(['git rev-parse HEAD' => "head111\n"]);
    $sandboxes = app(AskSandboxes::class);

    $first = $sandboxes->sandboxFor($this->person, $this->repository, 7, null);
    expect($first)->head_sha->toBe('head111')->pull_request_number->toBe(7);
    Process::assertRan(fn ($process): bool => str_ends_with(askCommand($process), 'https://github.com/acme/widgets.git refs/pull/7/head base999'));

    expect($sandboxes->sandboxFor($this->person, $this->repository, 7, 'head111')->id)->toBe($first->id);
    expect($sandboxes->sandboxFor($this->person, $this->repository, 7, 'head222')->id)->not->toBe($first->id)
        ->and(AskSandbox::query()->count())->toBe(1);
});

test('a sandbox is never of another person, and code older than an hour means a new one', function (): void {
    $sandboxes = app(AskSandboxes::class);
    $mine = $sandboxes->sandboxFor($this->person, $this->repository);

    expect($sandboxes->sandboxFor(User::factory()->create(), $this->repository)->id)->not->toBe($mine->id);
    $this->travel(59)->minutes();
    expect($sandboxes->sandboxFor($this->person, $this->repository)->id)->toBe($mine->id);
    $this->travel(1)->minutes();
    expect($sandboxes->sandboxFor($this->person, $this->repository)->id)->not->toBe($mine->id)->and($mine->fresh())->toBeNull();
});

test('a sandbox that another worker makes, or a host without memory, means waiting', function (): void {
    $starting = askSandbox($this->person, $this->repository, AskSandboxState::Starting);

    expect(app(AskSandboxes::class)->run($this->person, $this->repository, 'ls', 5))->toBeNull();

    $starting->delete();
    $this->partialMock(SandboxCapacity::class)->shouldReceive('ramBelowFloor')->andReturnTrue();
    expect(app(AskSandboxes::class)->run($this->person, $this->repository, 'ls', 5))->toBeNull()->and(AskSandbox::query()->count())->toBe(0);
    Process::assertNothingRan();
});

test('a sandbox that still has a network is never used', function (): void {
    askHost(['ls /sys/class/net' => "default via 10.30.0.1 dev eth0\neth0\nlo\n", 'device add' => Process::result('', 'exists', 1)]);

    expect(fn () => app(AskSandboxes::class)->run($this->person, $this->repository, 'ls', 5))->toThrow(RuntimeException::class, 'still has a network')
        ->and(AskSandbox::query()->count())->toBe(0);
    Process::assertRan(fn ($process): bool => str_starts_with(askCommand($process), 'incus config device remove yak-ask-box-'));
    Process::assertRan(fn ($process): bool => str_starts_with(askCommand($process), 'incus delete yak-ask-box-'));
    Process::assertDidntRun(fn ($process): bool => str_ends_with(askCommand($process), 'bash -c ls'));
});

test('a fetch that fails throws without the token', function (): void {
    askHost(['https://github.com/' => Process::result('', 'denied for ghs_readonlytoken', 1)]);

    expect(fn () => app(AskSandboxes::class)->run($this->person, $this->repository, 'ls', 5))
        ->toThrow(fn (RuntimeException $exception) => expect($exception->getMessage())->toContain('could not get the code')->not->toContain('ghs_readonlytoken'))
        ->and(AskSandbox::query()->count())->toBe(0);
});

test('code that could not be fetched is never answered from, also when the template has an older copy', function (bool $isReachable): void {
    $directory = sys_get_temp_dir() . '/ask-fetch-' . Str::random(8);
    File::makeDirectory("{$directory}/bin", recursive: true);
    File::put("{$directory}/bin/ip", "#!/bin/sh\necho default via 10.0.0.1\n");
    File::put("{$directory}/bin/sleep", "#!/bin/sh\n");
    exec("chmod +x {$directory}/bin/*");
    $git = 'git -c user.name=Yak -c user.email=yak@example.com -C';
    exec("git init -q -b main {$directory}/origin && echo old > {$directory}/origin/code && {$git} {$directory}/origin add . && {$git} {$directory}/origin commit -qm old"
        . " && git clone -q {$directory}/origin {$directory}/workspace && echo new > {$directory}/origin/code && {$git} {$directory}/origin commit -qam new");

    app(AskSandboxes::class)->run($this->person, $this->repository, 'ls', 5);
    $command = [];
    Process::assertRan(function ($process) use (&$command): bool {
        $isFetch = str_contains(askCommand($process), 'https://github.com/acme/widgets.git');
        $command = $isFetch ? $process->command : $command;

        return $isFetch;
    });

    // The script runs here with real git; GitHub's address leads to the local copy, or to nothing.
    $script = new SystemProcess(array_slice($command, array_search('bash', $command, true)), "{$directory}/workspace", [
        'PATH' => "{$directory}/bin:" . getenv('PATH'),
        'GIT_CONFIG_COUNT' => '1',
        'GIT_CONFIG_KEY_0' => "url.{$directory}/" . ($isReachable ? 'origin' : 'missing') . '.insteadOf',
        'GIT_CONFIG_VALUE_0' => 'https://github.com/acme/widgets.git',
    ]);
    $exitCode = $script->setInput("token\n")->run();
    $code = trim(File::get("{$directory}/workspace/code"));
    File::deleteDirectory($directory);

    expect([$exitCode === 0, $code])->toBe($isReachable ? [true, 'new'] : [false, 'old']);
})->with(['GitHub answers' => true, 'GitHub does not answer' => false]);

test('a command keeps its exit code and only the start and the end of a long output', function (string $command, int $exitCode, int $length, string $start, string $end): void {
    app(AskSandboxes::class)->run($this->person, $this->repository, $command, 5);
    $ran = [];
    Process::assertRan(function ($process) use (&$ran, $command): bool {
        $isCommand = str_ends_with(askCommand($process), $command);
        $ran = $isCommand ? $process->command : $ran;

        return $isCommand;
    });

    // Runs here for real, with a program that stands in for Incus and runs what comes after its own and setpriv's options.
    $directory = sys_get_temp_dir() . '/ask-incus-' . Str::random(8);
    File::makeDirectory($directory);
    File::put("{$directory}/incus", "#!/bin/bash\nwhile [ \"\$1\" != timeout ]; do shift; done\nexec \"\$@\"\n");
    chmod("{$directory}/incus", 0755);
    $script = new SystemProcess($ran, null, ['PATH' => "{$directory}:" . getenv('PATH')]);

    expect($script->run())->toBe($exitCode)->and($script->getOutput())->toHaveLength($length)->toStartWith($start)->toEndWith($end);
    File::deleteDirectory($directory);
})->with([
    'short' => ['echo out; echo error >&2; exit 3', 3, 10, "out\n", "error\n"],
    'long' => ['echo first; head -c 5000000 /dev/zero | tr "\\0" x; echo last', 0, 120000, "first\n", "last\n"],
]);

test('Claude gets the output without secrets, cut in the middle, with how the command ended', function (): void {
    askHost([
        ' cat large' => str_repeat('a', 60_000) . str_repeat('b', 60_000),
        ' cat key' => 'ghp_abcdefghijklmnopqrstuvwxyz0123456789',
        ' slow' => Process::result('part', '', 124),
        ' broken' => Process::result('', 'no such file', 2),
    ]);
    $run = fn (string $command): array => app(AskSandboxes::class)->run($this->person, $this->repository, $command, 5);
    $large = $run('cat large')['output'];

    expect(strlen($large))->toBeLessThan(31_000)->and($large)->toStartWith('aaa')->toContain('[Cut here')->toEndWith('bbb')
        ->and($run('cat key')['output'])->toBe('[redacted]')
        ->and($run('slow'))->toBe(['output' => "part\n[The command was stopped after 5 seconds.]", 'isError' => true])
        ->and($run('broken'))->toBe(['output' => "no such file\n[Exit code 2]", 'isError' => true])
        ->and($run('true'))->toBe(['output' => '[No output]', 'isError' => false]);
});

test('a sandbox that does not answer gives Claude an error, and nothing keeps the command', function (): void {
    askHost([' rg zanzibar' => fn () => throw new ProcessTimedOutException(new SymfonyTimedOutException(new SystemProcess(['rg', 'zanzibar']), SymfonyTimedOutException::TYPE_GENERAL), Process::result(''))]);
    askYak($this->person);
    askToRunInRepository($this->person, ['repository' => 'acme/widgets', 'command' => 'rg zanzibar']);

    expect(askCommandsTo(askSessionOf($this->person), 'tool_result')[0])->is_error->toBeTrue()->content->toContain('did not answer after 60 seconds')->not->toContain('zanzibar');
});

test('a command needs a text, and gets at most three minutes', function (): void {
    askYak($this->person);
    askToRunInRepository($this->person, ['repository' => 'acme/widgets']);
    expect(askCommandsTo(askSessionOf($this->person), 'tool_result')[0])->content->toBe('There is no command.')->is_error->toBeTrue();

    askToRunInRepository($this->person, ['repository' => 'acme/widgets', 'command' => 'ls -a', 'timeout_seconds' => 999]);
    askToRunInRepository($this->person, ['repository' => 'acme/widgets', 'command' => 'ls -b', 'timeout_seconds' => -1]);

    Process::assertRan(fn ($process): bool => str_contains(askCommand($process), 'timeout --kill-after=5 180 bash -c ls -a'));
    Process::assertRan(fn ($process): bool => str_contains(askCommand($process), 'timeout --kill-after=5 1 bash -c ls -b'));
});

test('a sleeping sandbox wakes for the next command and is not made again', function (): void {
    $sandbox = askSandbox($this->person, $this->repository, AskSandboxState::Asleep, 5);
    app(AskSandboxes::class)->run($this->person, $this->repository, 'ls', 5);

    Process::assertRan(fn ($process): bool => askCommand($process) === "incus resume {$sandbox->container}");
    Process::assertDidntRun(fn ($process): bool => str_contains(askCommand($process), 'incus copy'));
    expect($sandbox->refresh())->state->toBe(AskSandboxState::Awake)->and($sandbox->last_used_at->equalTo(now()))->toBeTrue();
});

test('a full house gives the place of the one that slept longest, and else the question waits and can be stopped', function (): void {
    config(['yak.ask.places' => 1]);
    $busy = askSandbox(User::factory()->create(), $this->repository);
    $message = askYak($this->person);
    askToRunInRepository($this->person, $input = ['repository' => 'acme/widgets', 'command' => 'ls'])->shouldHaveReceived('release')->once();

    expect($message->refresh()->activity)->toBe('Waiting for a free sandbox for acme/widgets')->and(askCommandsTo(askSessionOf($this->person), 'tool_result'))->toBe([]);

    $busy->update(['state' => AskSandboxState::Asleep]);
    askToRunInRepository($this->person, $input);
    expect(AskSandbox::query()->pluck('user_id')->all())->toBe([$this->person->id]);

    app(AskConversation::class)->stop($message);
    Process::swap(new ProcessFactory);
    askHost();
    app()->call([Queue::pushed(AnswerAskToolCallJob::class)->last(), 'handle']);
    Process::assertNothingRan();
});

test('a waiting command of a stopped question does not run for the next question of the same session', function (): void {
    config(['yak.ask.places' => 0]);
    $stopped = askYak($this->person);
    askToRunInRepository($this->person, ['repository' => 'acme/widgets', 'command' => 'ls']);
    app(AskConversation::class)->stop($stopped);
    askClaudeSays(askSessionOf($this->person), askClaudeAnswers(''));
    $next = askYak($this->person, 'Next?');
    config(['yak.ask.places' => 1]);

    app()->call([Queue::pushed(AnswerAskToolCallJob::class)->last(), 'handle']);
    // Nor does a call whose question is not the one of the session.
    $other = AskMessage::factory()->create(['state' => AskMessageState::Running]);
    app()->call([new AnswerAskToolCallJob(askSessionOf($this->person)->id, $other->id, 'x', 'run_in_repository', ['repository' => 'acme/widgets', 'command' => 'ls']), 'handle']);

    expect($next->state)->toBe(AskMessageState::Running)->and(AskSandbox::query()->count())->toBe(0)
        ->and(askCommandsTo(askSessionOf($this->person), 'tool_result'))->toBe([]);
});

test('the sweep puts quiet sandboxes to sleep, deletes old and stuck ones and what no row knows', function (): void {
    askHost(['incus list yak-ask-box-' => "yak-ask-box-orphan\n"]);
    $new = askSandbox($this->person, $this->repository, quietMinutes: 2);
    $quiet = askSandbox(User::factory()->create(), $this->repository, quietMinutes: 3);
    $old = askSandbox(User::factory()->create(), $this->repository, AskSandboxState::Asleep, 31);
    $starting = askSandbox(User::factory()->create(), $this->repository, AskSandboxState::Starting, 60);
    $stuck = askSandbox(User::factory()->create(), $this->repository, AskSandboxState::Starting);
    $stuck->forceFill(['created_at' => now()->subSeconds(601)])->save();
    $starting->forceFill(['created_at' => now()->subSeconds(599)])->save();

    app(AskSandboxes::class)->sweep();

    expect($new->refresh()->state)->toBe(AskSandboxState::Awake)->and($quiet->refresh()->state)->toBe(AskSandboxState::Asleep)
        ->and($starting->fresh())->not->toBeNull()
        ->and(AskSandbox::query()->whereKey([$old->id, $stuck->id])->count())->toBe(0);
    Process::assertRan(fn ($process): bool => askCommand($process) === 'incus delete yak-ask-box-orphan --force');
});

test('a sandbox with a command in it is neither put to sleep nor deleted', function (): void {
    $sandbox = askSandbox($this->person, $this->repository, quietMinutes: 31);
    Cache::lock("ask:sandbox:{$sandbox->id}", 60)->get();

    app(AskSandboxes::class)->sweep();

    expect($sandbox->fresh()?->state)->toBe(AskSandboxState::Awake);
});

test('a sandbox that cannot sleep does not keep the others awake or an orphan alive', function (): void {
    $broken = askSandbox($this->person, $this->repository, quietMinutes: 3);
    $quiet = askSandbox(User::factory()->create(), $this->repository, quietMinutes: 3);
    askHost(['incus list yak-ask-box-' => "yak-ask-box-orphan\nyak-ask-box-second\n", "incus pause {$broken->container}" => Process::result('', 'no', 1), 'incus delete yak-ask-box-orphan' => Process::result('', 'no', 1)]);

    app(AskSandboxes::class)->sweep();

    expect($quiet->refresh()->state)->toBe(AskSandboxState::Asleep)->and($broken->refresh()->state)->toBe(AskSandboxState::Awake);
    Process::assertRan(fn ($process): bool => askCommand($process) === 'incus delete yak-ask-box-second --force');
});

test('when a thread needs memory, the sleeping sandboxes go and those in use stay', function (): void {
    $asleep = askSandbox($this->person, $this->repository, AskSandboxState::Asleep, 5);
    $awake = askSandbox(User::factory()->create(), $this->repository);
    $this->partialMock(SandboxCapacity::class, function ($mock): void {
        $mock->shouldReceive('ramBelowFloor')->andReturnUsing(fn (): bool => AskSandbox::query()->count() > 1);
        $mock->shouldReceive('evictionCandidate')->never();
        $mock->shouldReceive('destroyCandidates')->andReturn(collect());
    });

    $this->artisan('yak:thread-sandboxes')->assertSuccessful();

    expect(AskSandbox::query()->pluck('id')->all())->toBe([$awake->id]);
    Process::assertRan(fn ($process): bool => askCommand($process) === "incus delete {$asleep->container} --force");
});

test('a room of an earlier version goes when its last session ended', function (): void {
    askHost(['incus list ' . AskRoom::PREFIX => AskRoom::name() . ",RUNNING\nyak-ask-room-old,RUNNING\nother,RUNNING\n"]);
    askYak($this->person);
    askSessionOf($this->person)->update(['room' => 'yak-ask-room-old']);
    expect(app(AskRoom::class)->deleteOld())->toBe(0);

    askSessionOf($this->person)->update(['ended_at' => now()]);
    expect(app(AskRoom::class)->deleteOld())->toBe(1);
    Process::assertRan(fn ($process): bool => askCommand($process) === 'incus delete yak-ask-room-old --force');
});

test('the sweep keeps a room that is still being made', function (): void {
    $swept = null;
    $made = false;
    $room = AskRoom::name();
    askHost([
        'incus list ' . AskRoom::PREFIX => function () use (&$made, $room) {
            return Process::result($made ? "{$room},RUNNING\n" : '');
        },
        'incus start' => function () use (&$swept, &$made) {
            $made = true;
            // A deploy changes the version meanwhile, so only the live session still protects this room.
            config(['yak.sandbox.base_version' => 'next']);
            $swept = app(AskRoom::class)->deleteOld();

            return Process::result('');
        },
    ]);

    askYak($this->person);

    expect($swept)->toBe(0)->and(askSessionOf($this->person)->room)->toBe($room);
});

test('a finished room is used as it is, and a missing one is made from the base template with nothing private', function (): void {
    app(AskRoom::class)->ensure();
    Process::assertDidntRun(fn ($process): bool => str_contains(askCommand($process), 'incus copy'));

    Process::swap(new ProcessFactory);
    askHost(['incus list ' . AskRoom::PREFIX => '']);
    app(AskRoom::class)->ensure();

    Process::assertRan(fn ($process): bool => str_starts_with(askCommand($process), 'incus copy yak-base') && str_contains(askCommand($process), AskRoom::name()));
    Process::assertRan(fn ($process): bool => str_contains(askCommand($process), 'incus file delete ' . AskRoom::name() . '/home/yak/mcp-config.json'));
    Process::assertRan(fn ($process): bool => str_starts_with(askCommand($process), 'incus config set ' . AskRoom::name() . ' limits.memory='));
    Process::assertRan(fn ($process): bool => str_contains(askCommand($process), 'install -d -m 711 /ask'));
});

test('a room that a killed worker left half made or stopped is made again', function (string $state, string $check): void {
    askHost(['incus list ' . AskRoom::PREFIX => AskRoom::name() . ",{$state}\n", 'test -d /ask' => $check]);
    $room = app(AskRoom::class)->ensure();

    Process::assertRan(fn ($process): bool => askCommand($process) === "incus delete {$room} --force");
    Process::assertRan(fn ($process): bool => str_starts_with(askCommand($process), 'incus copy yak-base'));
})->with([['RUNNING', "unfinished\n"], ['STOPPED', '']]);

test('a room without the runner of this version is never used, because an older one gives Claude its own tools', function (string $installed, bool $canPush, bool $isUsed): void {
    $directory = sys_get_temp_dir() . '/ask-runner-' . Str::random(8);
    File::makeDirectory($directory);
    foreach (['deps', 'src'] as $part) {
        File::put("{$directory}/{$part}.version", "new\n");
        File::put("{$directory}/{$part}.tgz", '');
    }
    config(['yak.sandbox.runner_bundle_path' => $directory]);
    Cache::put('runner-delivery:' . AskRoom::name(), 'new:new', 3600);
    // An earlier room with this name had its delivery, and the runner of the template is whole.
    askHost([
        'incus list ' . AskRoom::PREFIX => '',
        'incus file push' => Process::result('', $canPush ? '' : 'no', $canPush ? 0 : 1),
        'tar -xzf' => function () use (&$installed) {
            $installed = "new\nnew\n";

            return Process::result('');
        },
        '.deps-version 2>' => function () use (&$installed) {
            return Process::result($installed);
        },
    ]);

    $room = rescue(fn () => app(AskRoom::class)->ensure(), null, false);
    File::deleteDirectory($directory);

    expect($room !== null)->toBe($isUsed);
    $isUsed ?: Process::assertRan(fn ($process): bool => str_starts_with(askCommand($process), 'incus delete ' . AskRoom::PREFIX));
})->with([
    'the push fails' => ["old\nold\n", false, false],
    'the push works' => ["old\nold\n", true, true],
    'the template has it already' => ["new\nnew\n", false, true],
]);
