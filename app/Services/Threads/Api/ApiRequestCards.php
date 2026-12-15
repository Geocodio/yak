<?php

namespace App\Services\Threads\Api;

use App\Enums\ApiRequestSender;
use App\Models\Thread;
use App\Models\ThreadApiResponse;
use App\Services\Threads\ThreadEventPublisher;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Puts the API requests that Claude sent and kept in a turn into the thread's conversation as a stored
 * `api_requests.card` event; the page keeps the latest event per turn as one card. Every word on the card comes from
 * Yak's rows. The only text from Claude is the name of a request. A card is drawn when a send of its turn ends and
 * again when the thread's code fingerprint changes, for the newest turn only: the cards of older turns keep the state
 * they were drawn with.
 */
class ApiRequestCards
{
    public const SHOWN_CHARACTERS = 120;

    public function __construct(private readonly ThreadEventPublisher $events, private readonly ApiResponseComparison $comparison) {}

    /** A failed publish never stops the work that called it. */
    public function publishQuietly(int $threadId, ?int $turnId, bool $isRedraw = false): void
    {
        try {
            $thread = Thread::withoutGlobalScopes()->find($threadId);

            if ($thread !== null) {
                $this->publish($thread, $turnId, $isRedraw);
            }
        } catch (Throwable $exception) {
            Log::warning('The API requests card could not be published.', ['exception' => $exception::class]);
        }
    }

    /** The card of the thread's newest turn with kept requests, as the code changed after it was drawn. */
    public function republishLatest(Thread $thread): void
    {
        $latest = $this->keptResponses($thread)->orderByDesc('id')->first(['id', 'task_run_id']);

        if ($latest !== null) {
            $this->publishQuietly($thread->id, $latest->task_run_id, isRedraw: true);
        }
    }

    /** A redraw (`isRedraw`) shows the card as the code changed after it was drawn; the page keeps the card where it was. */
    public function publish(Thread $thread, ?int $turnId, bool $isRedraw = false): void
    {
        $card = $this->cardFor($thread, $turnId);

        if ($card !== null) {
            $this->events->append($thread->id, 'api_requests.card', $isRedraw ? [...$card, 'isRedraw' => true] : $card);
        }
    }

    /**
     * @return array{turnId: int|null, lines: array<int, array<string, mixed>>, fingerprint: string|null, isStale: bool}|null
     */
    public function cardFor(Thread $thread, ?int $turnId): ?array
    {
        $responses = $this->keptResponses($thread)
            ->where(fn ($query) => $turnId === null ? $query->whereNull('task_run_id') : $query->where('task_run_id', $turnId))
            ->orderBy('id')
            ->get()
            ->groupBy('thread_api_request_id');

        // Grouping keeps the order of each request's first send in the turn.

        if ($responses->isEmpty()) {
            return null;
        }

        $stored = Thread::withoutGlobalScopes()->whereKey($thread->id)->value('code_fingerprint');
        $fingerprint = is_string($stored) ? $stored : null;
        $lines = $responses->map(fn ($sends) => $this->line($sends->sortByDesc('id')->values()->all()))->values()->all();
        $isStale = $fingerprint !== null && collect($lines)->contains(fn (array $line): bool => $line['codeFingerprint'] !== null && $line['codeFingerprint'] !== $fingerprint);

        return ['turnId' => $turnId, 'lines' => $lines, 'fingerprint' => $fingerprint, 'isStale' => $isStale];
    }

    /**
     * @return Builder<ThreadApiResponse>
     */
    private function keptResponses(Thread $thread)
    {
        return ThreadApiResponse::query()
            ->notBaseBranch()
            ->where('thread_id', $thread->id)
            ->where('sent_by', ApiRequestSender::Yak->value)
            ->whereIn('state', ['answered', 'failed', 'canceled'])
            ->whereHas('request', fn ($query) => $query->where('is_kept', true))
            ->select(['id', 'public_id', 'thread_api_request_id', 'thread_id', 'task_run_id', 'method', 'path', 'expected_status', 'state', 'status', 'content_type', 'body_bytes', 'is_body_cut', 'code_fingerprint', 'shown_paths'])
            ->with('request:id,public_id,name,app');
    }

    /**
     * @param  array<int, ThreadApiResponse>  $sends  Newest first.
     * @return array<string, mixed>
     */
    private function line(array $sends): array
    {
        $request = $sends[0]->request;
        assert($request !== null);
        $newest = $this->withBody($sends[0]);
        $earlier = null;

        foreach (array_slice($sends, 1) as $send) {
            $candidate = $this->withBody($send);

            if ($this->comparison->canCompare($newest, $candidate)) {
                $earlier = $candidate;

                break;
            }
        }

        return [
            'requestId' => $request->public_id,
            'responseId' => $newest->public_id,
            'name' => $request->name,
            'app' => $request->app,
            'method' => $newest->method,
            'path' => $newest->path,
            'expectedStatus' => $newest->expected_status,
            'status' => $newest->status,
            'state' => $newest->state->value,
            'comparison' => $earlier === null ? null : ($this->comparison->isSame($newest, $earlier) ? 'same' : 'changed'),
            'earlierResponseId' => $earlier?->public_id,
            'shows' => $this->shows($newest),
            'codeFingerprint' => $newest->code_fingerprint,
        ];
    }

    /** The list reads no body; the newest send and the one it is compared with are read whole. */
    private function withBody(ThreadApiResponse $response): ThreadApiResponse
    {
        return ThreadApiResponse::query()->findOrFail($response->id);
    }

    /**
     * A path is unknown, not absent, when the body was cut or is not JSON: the card then says it cannot show the value.
     *
     * @return list<array{path: string, value: string|null, isUnknown: bool}>
     */
    private function shows(ThreadApiResponse $response): array
    {
        $body = $response->is_body_cut || $response->response_body === null ? null : json_decode($response->response_body, true);

        return array_map(fn (string $path): array => ['path' => $path, 'value' => is_array($body) ? $this->valueAt($body, $path) : null, 'isUnknown' => ! is_array($body)], $response->shown_paths ?? []);
    }

    /**
     * The value at a dotted path as the page shows it, cut at 120 characters; null when the path is not there.
     *
     * @param  array<mixed>  $body
     */
    private function valueAt(array $body, string $path): ?string
    {
        $value = $body;

        foreach (explode('.', $path) as $segment) {
            if (! is_array($value) || ! array_key_exists($segment, $value)) {
                return null;
            }

            $value = $value[$segment];
        }

        $text = match (true) {
            is_string($value) => $value,
            is_bool($value) => $value ? 'true' : 'false',
            $value === null => 'null',
            default => json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        };

        return mb_substr((string) $text, 0, self::SHOWN_CHARACTERS);
    }
}
