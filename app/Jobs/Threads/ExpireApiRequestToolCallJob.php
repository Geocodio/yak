<?php

namespace App\Jobs\Threads;

use App\DataTransferObjects\YakToolResult;
use App\Models\Thread;
use App\Models\ThreadApiResponse;
use App\Services\Threads\Api\ApiRequests;
use App\Services\Threads\Api\ApiToolAnswer;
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

    /** The runner gives up at 120 seconds; this is when Yak answers first. */
    public const DELAY_SECONDS = 100;

    public int $tries = 1;

    public function __construct(public readonly int $threadId, public readonly string $callId)
    {
        // The default queue has short jobs only, so the job is not held behind a send that lasts minutes.
        $this->onQueue('default');
    }

    public function handle(YakToolAnswers $answers, ApiRequests $requests, ApiToolAnswer $toolAnswer): void
    {
        $thread = Thread::query()->withoutGlobalScopes()->find($this->threadId);
        $response = ThreadApiResponse::query()->where('thread_id', $this->threadId)->where('client_key', $this->callId)->first();

        if ($thread === null || $response === null) {
            return;
        }

        // A row that did not start is canceled first, and the cancel is the answer. When the send went out in the
        // meantime the cancel finds nothing to cancel and the answer follows the row as it is now.
        if (! $response->state->isFinal() && $requests->cancelUnsent($response, 'The app was not ready after ' . self::SECONDS . ' seconds, so the request was not sent. Wait a moment, then call send_api_request again.')) {
            $toolAnswer->send($response->fresh(), isLastTry: true);

            return;
        }

        $response = $response->fresh();

        // A final row whose answer was not sent yet (the send failed) is answered again; the claim makes it once.
        if ($response === null || $response->state->isFinal()) {
            $toolAnswer->send($response, isLastTry: true);

            return;
        }

        $answers->answer($thread, $this->callId, new YakToolResult(true, 'The request is still being sent, and the app has not answered after ' . self::SECONDS . ' seconds. '
            . ($response->request?->is_kept === false ? 'It is not kept, so its answer is lost: call send_api_request again if you need it.' : 'Read its answer in the request list, or call send_api_request again.')));
    }
}
