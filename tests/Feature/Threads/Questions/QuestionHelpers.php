<?php

use App\DataTransferObjects\AgentRunResult;
use App\DataTransferObjects\ThreadMessageInput;
use App\DataTransferObjects\ThreadMessageResult;
use App\Enums\MessageDelivery;
use App\Http\Resources\ThreadMessagesData;
use App\Jobs\Concerns\AsksClarifyingQuestions;
use App\Jobs\Concerns\GuardsTerminalTaskStatus;
use App\Models\Thread;
use App\Models\User;
use App\Models\YakTask;
use App\Services\Threads\Contracts\BrokerStreams;
use App\Services\Threads\ThreadMessageSender;
use Illuminate\Support\Facades\DB;

function questionRunnerCommands(Thread $thread, string $type): array
{
    return collect(app(BrokerStreams::class)->commands('threads:' . $thread->id))->where('type', $type)->values()->all();
}

function shownQuestionEvents(Thread $thread): array
{
    return DB::table('thread_events')->where('thread_id', $thread->id)->where('type', 'question')->orderBy('sequence')
        ->pluck('payload')->map(fn (string $payload): array => json_decode($payload, true))->all();
}

function typeInComposer(Thread $thread, User $user, string $text): ThreadMessageResult
{
    return app(ThreadMessageSender::class)->send($thread, $user, new ThreadMessageInput($text, null, null, null, MessageDelivery::Steer, null));
}

/** The messages of the person who answers, as the conversation shows them. */
function shownAnswerMessages(Thread $thread, User $user): array
{
    return collect(ThreadMessagesData::for($thread, $user))->where('authorName', 'Test person')->values()->all();
}

/** Ends a turn as the job that ran it does, which parks a question nobody answered in time. */
function finishTurnOfQuestion(YakTask $task): bool
{
    $job = new class($task)
    {
        use AsksClarifyingQuestions, GuardsTerminalTaskStatus;

        public function __construct(public YakTask $task) {}

        public function finish(): bool
        {
            $parked = $this->askIfNeeded(new AgentRunResult('s', 'Stopped.', 0.0, 1, 1, false, ''));
            $this->finishParkingForQuestions();

            return $parked;
        }
    };

    return $job->finish();
}
