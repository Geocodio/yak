<?php

namespace App\Jobs\Threads;

use App\DataTransferObjects\YakToolResult;
use App\Enums\ApiResponseState;
use App\Models\Thread;
use App\Models\ThreadApiResponse;
use App\Services\Threads\Api\ApiRequests;
use App\Services\Threads\YakToolAnswers;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;

/**
 * Answers a `send_api_request` call after 100 seconds, before the runner gives up at 120. A row that still waits for
 * the app or a free place is canceled so that it is not sent after the answer. A row that is sending keeps going.
 */
class ExpireApiRequestToolCallJob implements ShouldQueue
{
    use Dispatchable, Queueable;

    public const SECONDS = 100;

    public int $tries = 1;

    public function __construct(public readonly int $threadId, public readonly string $callId) {}

    public function handle(YakToolAnswers $answers, ApiRequests $requests): void
    {
        $thread = Thread::query()->withoutGlobalScopes()->find($this->threadId);
        $response = ThreadApiResponse::query()->where('thread_id', $this->threadId)->where('client_key', $this->callId)->first();

        if ($thread === null || $response === null || $response->state->isFinal()) {
            return;
        }

        $isSending = $response->state === ApiResponseState::Sending;

        $answers->answer($thread, $this->callId, new YakToolResult(true, $isSending
            ? 'The request is still being sent, and the app has not answered after ' . self::SECONDS . ' seconds. Read its answer in the request list, or call send_api_request again.'
            : 'The app was not ready after ' . self::SECONDS . ' seconds, so the request was not sent. Wait a moment, then call send_api_request again.'));

        if (! $isSending) {
            $requests->cancel($response);
        }
    }
}
