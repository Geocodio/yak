<?php

namespace App\Services\Threads\Api;

use App\DataTransferObjects\YakToolResult;
use App\Enums\ApiRequestSender;
use App\Enums\ApiResponseState;
use App\Models\Thread;
use App\Models\ThreadApiRequest;
use App\Models\ThreadApiResponse;
use App\Services\Threads\YakToolAnswers;
use Throwable;

/**
 * Answers Claude's `send_api_request` call from the stored row, which is already redacted: the row has status, headers,
 * size and the body, never a test key. A request that was not kept ends with its answer. The call id is the client key.
 */
class ApiToolAnswer
{
    public const BODY_BYTES = 32768;

    public function __construct(private readonly YakToolAnswers $answers) {}

    /** A hidden request is deleted once its answer was sent, or at the last try when `$isLastTry`. */
    public function send(?ThreadApiResponse $response, bool $isLastTry = false): void
    {
        if ($response === null || $response->sent_by !== ApiRequestSender::Yak || ! $response->state->isFinal()) {
            return;
        }

        $thread = Thread::withoutGlobalScopes()->find($response->thread_id);

        try {
            if ($thread !== null) {
                $this->answers->answer($thread, $response->client_key, $this->resultFor($response));
            }
        } catch (Throwable $exception) {
            if ($isLastTry) {
                $this->discard($response);
            }

            throw $exception;
        }

        $this->discard($response);
    }

    private function discard(ThreadApiResponse $response): void
    {
        ThreadApiRequest::query()->whereKey($response->thread_api_request_id)->where('is_kept', false)->delete();
    }

    public function resultFor(ThreadApiResponse $response): YakToolResult
    {
        if ($response->state !== ApiResponseState::Answered) {
            return new YakToolResult(true, $response->error ?? 'The request did not finish.');
        }

        $lines = ["Status {$response->status}" . ($response->duration_ms === null ? '' : " ({$response->duration_ms} ms)")];

        foreach (json_decode((string) $response->response_headers, true) ?: [] as $header) {
            $lines[] = "{$header['name']}: {$header['value']}";
        }

        $lines[] = '';
        $body = $response->response_body;

        if ($body === null) {
            $lines[] = $response->body_bytes === 0 ? 'The body is empty.' : "The body is not text ({$response->content_type}, {$response->body_bytes} bytes).";
        } else {
            $shown = mb_strcut($body, 0, self::BODY_BYTES);
            $lines[] = "Body, {$response->body_bytes} bytes" . (strlen($shown) < $response->body_bytes ? ', the first ' . strlen($shown) . ' shown' : '') . ':';
            $lines[] = $shown;
        }

        return new YakToolResult(false, implode("\n", $lines));
    }
}
