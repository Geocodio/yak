<?php

namespace App\Jobs\Connections;

use App\DataTransferObjects\YakToolResult;
use App\Facades\Prompts;
use App\Http\Resources\PersonRefData;
use App\Models\Connection;
use App\Models\Thread;
use App\Models\User;
use App\Services\Connections\ConnectionCaller;
use App\Services\Connections\ConnectionSensitivity;
use App\Services\Threads\PublicRepos\PublicRepoConnectionGate;
use App\Services\Threads\ThreadEventPublisher;
use App\Services\Threads\ThreadTurns;
use App\Services\Threads\YakToolAnswers;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Makes one connection call and answers the runner once. The payload holds ids and the agent's arguments, never a token.
 */
class CallConnectionJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 40;

    /**
     * @param  array<string, mixed>  $arguments
     */
    public function __construct(
        public readonly int $threadId,
        public readonly string $callId,
        public readonly int $connectionId,
        public readonly ?int $userId,
        public readonly string $tool,
        public readonly array $arguments,
    ) {}

    public function handle(ConnectionCaller $caller, YakToolAnswers $answers): void
    {
        $thread = Thread::query()->withoutGlobalScopes()->find($this->threadId);
        $connection = Connection::query()->find($this->connectionId);

        if ($thread === null || $connection === null) {
            return;
        }

        $lock = Cache::lock('connection-call:' . $this->threadId . ':' . $this->callId, $this->timeout + 10);

        if (! $lock->get()) {
            return;
        }

        try {
            $record = DB::table('thread_tool_calls')->where('thread_id', $thread->id)->where('call_id', $this->callId)->first();

            // A call that was answered, or belongs to a runner that is gone, runs nothing.
            if ($record === null || $record->answered_at !== null || (int) $record->generation !== $thread->runner_generation) {
                return;
            }

            if (app(PublicRepoConnectionGate::class)->offReason($thread->refresh(), mayAskGitHub: true, connection: $connection) !== null) {
                $answers->answer($thread, $this->callId, new YakToolResult(true, 'This thread works in a public repo, so connection_call is off. Ask the person for what you need with request_details.'));

                return;
            }

            $person = $this->userId === null ? null : User::query()->find($this->userId);
            $sentence = app(ConnectionSensitivity::class)->guard($thread, $connection, $person, $thread->runs()->max('id'));

            if ($sentence !== null) {
                $answers->answer($thread, $this->callId, new YakToolResult(true, $sentence));

                return;
            }

            $answer = $caller->call($connection, $person, $this->tool, $this->arguments, $thread->id, $this->callId);

            if (! $answer->isError) {
                $this->recordRead($thread, $connection, $person);
            }

            $answers->answer($thread, $this->callId, new YakToolResult($answer->isError, $connection->is_sensitive && ! $answer->isError ? Prompts::render('partials-sensitive-connections') . "\n\n" . $answer->text : $answer->text));
        } finally {
            $lock->release();
        }
    }

    /**
     * One quiet line for each connection and turn: "Yak read Analytics with the account of Priya Shah".
     */
    private function recordRead(Thread $thread, Connection $connection, ?User $person): void
    {
        $actor = $person === null ? null : PersonRefData::for($thread, $person);
        $turnId = ThreadTurns::activeTurn($thread)->id ?? 0;

        if ($actor === null || ! Cache::add("connection-read:{$thread->id}:{$turnId}:{$connection->id}", true, 3600)) {
            return;
        }

        app(ThreadEventPublisher::class)->append($thread->id, 'action', ['kind' => 'connection.read', 'actor' => $actor, 'forPerson' => null, 'text' => $connection->name]);
    }
}
