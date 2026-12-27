<?php

namespace App\Jobs\Ask;

use App\Enums\AskMessageState;
use App\Events\AskMessageChanged;
use App\Facades\Prompts;
use App\Models\AskMessage;
use App\Models\AskSandbox;
use App\Models\AskSession;
use App\Models\Connection;
use App\Models\User;
use App\Services\Ask\AskSandboxes;
use App\Services\Ask\AskSessions;
use App\Services\Ask\AskTools;
use App\Services\Automations\ConnectionToolKind;
use App\Services\Connections\ConnectionCaller;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Runs a tool of a conversation that takes time and answers Claude. Without a free place for a sandbox it comes back
 * every second. The payload is encrypted, because the input can repeat what the person asked.
 */
class AnswerAskToolCallJob implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    private const int ASK_AGAIN_SECONDS = 1;

    /** Released on purpose while it waits, so only an exception counts. */
    public int $tries = 0;

    public int $maxExceptions = 1;

    public int $timeout = 600;

    public readonly int $dispatchedAt;

    /**
     * @param  array<string, mixed>  $input
     */
    public function __construct(public readonly int $sessionId, public readonly int $messageId, public readonly string $callId, public readonly string $tool, public readonly array $input)
    {
        $this->dispatchedAt = now()->getTimestamp();
        $this->onQueue('yak-interactive');
    }

    public function retryUntil(): CarbonInterface
    {
        return now()->setTimestamp($this->dispatchedAt)->addSeconds(AskSessions::TOOL_TIMEOUT_SECONDS);
    }

    public function handle(AskTools $tools, AskSandboxes $sandboxes, ConnectionCaller $connections): void
    {
        $session = AskSession::query()->live()->with('user')->find($this->sessionId);
        $message = AskMessage::query()->where('state', AskMessageState::Running)->find($this->messageId);

        // A call of a stopped question never runs for the next one, which can have the same session.
        if ($session?->user === null || $message === null || $session->ask_message_id !== $message->id) {
            return;
        }

        $this->tool === AskTools::CONNECTION_CALL
            ? $this->callConnection($session, $session->user, $tools, $connections)
            : $this->runInRepository($session, $session->user, $message, $tools, $sandboxes);
    }

    private function callConnection(AskSession $session, User $person, AskTools $tools, ConnectionCaller $connections): void
    {
        $connection = Connection::query()->where('slug', (string) ($this->input['connection'] ?? ''))->first();
        $tool = (string) ($this->input['tool'] ?? '');

        if ($connection === null || ! app(ConnectionToolKind::class)->isRead($connection, $tool)) {
            $tools->answer($session, $this->callId, 'This conversation can only use tools that read.', isError: true);

            return;
        }

        $answer = $connections->call($connection, $person, $tool, (array) ($this->input['arguments'] ?? []), callId: $this->callId, isPrivate: true);
        $text = $connection->is_sensitive && ! $answer->isError ? Prompts::render('partials-sensitive-connections') . "\n\n" . $answer->text : $answer->text;
        $tools->answer($session, $this->callId, $text, $answer->isError);
    }

    private function runInRepository(AskSession $session, User $person, AskMessage $message, AskTools $tools, AskSandboxes $sandboxes): void
    {
        $repository = $sandboxes->repositoriesFor($person)->firstWhere('slug', (string) ($this->input['repository'] ?? ''));
        $command = (string) ($this->input['command'] ?? '');

        if ($repository === null || $command === '') {
            $tools->answer($session, $this->callId, $repository === null ? 'The person cannot open a repository with this name.' : 'There is no command.', isError: true);

            return;
        }

        $seconds = min(AskSandboxes::LONGEST_COMMAND_SECONDS, max(1, (int) ($this->input['timeout_seconds'] ?? 60)));
        $result = $sandboxes->run($person, $repository, $command, $seconds);

        if ($result === null) {
            $isStarting = AskSandbox::query()->where('user_id', $person->id)->where('repository_id', $repository->id)->exists();
            $this->showWaiting($message, ($isStarting ? 'Starting a sandbox for ' : 'Waiting for a free sandbox for ') . $repository->slug);
            $this->release(self::ASK_AGAIN_SECONDS);

            return;
        }

        $tools->answer($session, $this->callId, $result['output'], $result['isError']);
    }

    private function showWaiting(AskMessage $message, string $activity): void
    {
        if ($message->activity !== $activity) {
            $message->update(['activity' => mb_substr($activity, 0, 120)]);
            AskMessageChanged::dispatch($message);
        }
    }

    /** Claude always gets an answer, so it can tell the person what did not work. */
    public function failed(?Throwable $exception): void
    {
        $session = AskSession::query()->live()->find($this->sessionId);

        if ($session !== null) {
            app(AskTools::class)->answer($session, $this->callId, $this->tool === AskTools::CONNECTION_CALL
                ? 'The connection did not answer.'
                : 'No sandbox could start for this. Tell the person that Yak could not read the code now.', isError: true);
        }
    }
}
