<?php

use App\Jobs\Ask\AdvanceAskJob;
use App\Models\AskMessage;
use App\Models\AskSession;
use App\Models\ClaudeAccount;
use App\Models\User;
use App\Services\Ask\AskConversation;
use App\Services\Ask\AskDriver;
use App\Services\Ask\AskRoom;
use App\Services\Ask\AskSessions;
use App\Services\Threads\Contracts\BrokerStreams;
use App\Services\Threads\FakeBrokerStreams;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;

/** Turns Ask Yak on, with a shared account, a room that runs and a host where every Incus command works. */
function askWorld(): void
{
    config(['yak.ask.enabled' => true, 'yak.sandbox.runner_bundle_path' => '/nowhere']);
    ClaudeAccount::factory()->system()->default()->create(['name' => 'Shared']);
    Queue::fake();
    // The loop keeps one driver for its whole life; each run of the command in a test uses the same one.
    app()->singleton(AskDriver::class);
    askHost();
}

/**
 * @param  array<string, mixed>  $commands  answers of commands, by a part of the command; the first that fits wins
 */
function askHost(array $commands = []): void
{
    $commands += [
        'incus list ' . AskRoom::PREFIX => AskRoom::name() . ",RUNNING\n",
        'ip -4 -o addr show' => "2: eth0    inet 10.30.0.9/24 brd 10.30.0.255 scope global eth0\n",
        'ls /sys/class/net' => "lo\n",
    ];

    Process::fake(function (PendingProcess $process) use ($commands) {
        $command = askCommand($process);

        foreach ($commands as $part => $answer) {
            if (str_contains($command, $part)) {
                return $answer instanceof Closure ? $answer($command) : (is_string($answer) ? Process::result($answer) : $answer);
            }
        }

        return Process::result('');
    });
}

function askCommand(PendingProcess $process): string
{
    return is_array($process->command) ? implode(' ', $process->command) : str_replace("'", '', (string) $process->command);
}

/** Asks and hands the question to Claude, as the queue does. */
function askYak(User $person, string $question = 'What does Yak do?', ?string $pagePath = null): AskMessage
{
    $message = app(AskConversation::class)->ask($person, $question, $pagePath);
    askHandOver($person);

    return $message->refresh();
}

function askSessionOf(User $person): ?AskSession
{
    return AskSession::query()->live()->where('user_id', $person->id)->latest('id')->first();
}

/**
 * Plays lines of Claude, or of the broker, and runs the loop that applies them.
 *
 * @param  array<string, mixed>  ...$lines
 */
function askClaudeSays(AskSession $session, array ...$lines): void
{
    static $sequence = 0;
    /** @var FakeBrokerStreams $streams */
    $streams = app(BrokerStreams::class);

    foreach ($lines as $line) {
        $streams->pushOut($session->channel(), 1, ++$sequence, $line, str_starts_with($line['type'], 'broker'));
    }

    Artisan::call('yak:thread-drivers', ['--once' => true]);
}

/** @return array<string, mixed> */
function askClaudeWrites(string $text): array
{
    return ['type' => 'stream_event', 'event' => ['type' => 'content_block_delta', 'delta' => ['type' => 'text_delta', 'text' => $text]]];
}

/** @return array<string, mixed> */
function askClaudeBegins(): array
{
    return ['type' => 'stream_event', 'event' => ['type' => 'message_start']];
}

/** @return array<string, mixed> */
function askClaudeAnswers(string $text, float $totalCost = 0.01, array $extra = []): array
{
    return ['type' => 'result', 'subtype' => 'success', 'is_error' => false, 'result' => $text, 'session_id' => 's1', 'total_cost_usd' => $totalCost, 'num_turns' => 1, ...$extra];
}

/** @return list<array<string, mixed>> */
function askCommandsTo(AskSession $session, ?string $type = null): array
{
    /** @var FakeBrokerStreams $streams */
    $streams = app(BrokerStreams::class);
    $commands = $streams->commands($session->channel());

    return array_values($type === null ? $commands : array_filter($commands, fn (array $command): bool => $command['type'] === $type));
}

/** Runs the queued hand-over that the end of a question asked for. */
function askNext(User $person): void
{
    expect(askHandOvers($person))->toBeGreaterThan(app()->bound("ask.handed.{$person->id}") ? app("ask.handed.{$person->id}") : 0, 'Nothing asked for the next hand-over');
    askHandOver($person);
}

/** Runs the hand-over and remembers how many were asked for, so {@see askNext()} sees whether a new one came. */
function askHandOver(User $person): void
{
    app()->instance("ask.handed.{$person->id}", askHandOvers($person));
    app(AskSessions::class)->advance($person);
}

function askHandOvers(User $person): int
{
    return Queue::pushed(AdvanceAskJob::class, fn (AdvanceAskJob $job): bool => $job->personId === $person->id)->count();
}
