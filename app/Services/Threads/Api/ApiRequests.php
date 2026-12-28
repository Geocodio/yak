<?php

namespace App\Services\Threads\Api;

use App\DataTransferObjects\ApiRequestInput;
use App\Enums\ApiRequestSender;
use App\Enums\ApiResponseState;
use App\Enums\ThreadOwnerSide;
use App\Enums\ThreadSandboxState;
use App\Exceptions\ApiRequestRefused;
use App\Jobs\Threads\SendApiRequestJob;
use App\Models\Thread;
use App\Models\ThreadApiRequest;
use App\Models\ThreadApiResponse;
use App\Models\User;
use App\Services\Threads\Preview\ThreadPreviewDevServer;
use App\Services\Threads\Preview\ThreadPreviewWaker;
use App\Services\Threads\ThreadEventPublisher;
use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;

/**
 * Creates, resumes, cancels and ends the responses of a thread's API client. A row is created in one transaction
 * and never wakes a sandbox there. The sending is a queued job (SendApiRequestJob), one per row.
 *
 * Every change of a row's state is one conditional update, so two jobs, a cancel and a finishing send never both win.
 * The sandbox is never called while a row lock is held: the lock on the thread row only covers database work.
 */
class ApiRequests
{
    public const MAXIMUM_REQUESTS = 200;

    public const SENDS_AT_ONCE = 3;

    public const KEPT_PER_TURN = 5;

    /** A changing request that waited longer than this for the app is not sent. */
    public const CHANGING_WAIT_SECONDS = 60;

    /** The job runs 340 seconds at most; a row still sending after this was lost with its worker. */
    public const LOST_AFTER_SECONDS = 400;

    /** Closing a thread stops each call with this many host seconds, so a sandbox that is going away does not hold it up. */
    public const CLOSING_STOP_SECONDS = 5;

    public const MAYBE_DONE = 'The app may still have done the work.';

    public const CLOSED = 'This thread is closed. You can read the responses, but not send.';

    public const ON_COMPUTER = 'This thread runs on your computer. Teleport it up to send requests.';

    public const SANDBOX_NOT_CREATED = 'The sandbox is not created yet. Send the request when the preview is ready.';

    public const SANDBOX_REMOVED = 'Restoring starts with fresh data, so old ids may not work.';

    public function __construct(private ThreadEventPublisher $publisher, private SandboxCurl $curl, private ApiRequestCards $cards) {}

    /**
     * A person's send. With `$request` the person edited that request: the server decides whether the send is a new
     * response on it (the person's own request, or nothing changed) or a copy of another sender's request.
     * Without it `$source` only names the request a new one was changed from.
     *
     * @throws ApiRequestRefused
     */
    public function send(Thread $thread, ApiRequestInput $input, ?User $person, string $clientKey, ?ThreadApiRequest $request = null, ?ThreadApiRequest $source = null, ?string $app = null): ThreadApiResponse
    {
        $app = $this->appNamed($thread, $app);

        return $this->create($thread, $input, $clientKey, [
            'sent_by' => ApiRequestSender::Person->value,
            'sent_by_user_id' => $person?->id,
        ], function () use ($thread, $input, $person, $request, $source, $app): ThreadApiRequest {
            if ($request !== null && $request->thread_id === $thread->id && ($this->isOwnedBy($request, $person) || $this->isUnchanged($request, $input))) {
                return $request;
            }

            return ThreadApiRequest::query()->create([
                'thread_id' => $thread->id,
                'app' => $request === null ? $app : $request->app,
                'name' => $this->nameFor($input),
                'created_by' => ApiRequestSender::Person->value,
                'created_by_user_id' => $person?->id,
                'source_request_id' => ($request ?? $source)?->id,
            ]);
        }, $app);
    }

    /**
     * Claude's send: the same name in the same app adds a response to Yak's request. A request of a person is never
     * changed. A new kept request over `$keptPerTurn` in the turn is refused, counted under the thread's row lock.
     *
     * @param  list<string>  $shownPaths  The paths into the JSON answer that the card shows.
     * @param  int|null  $port  Sends to this port on 127.0.0.1 (the default branch in a recording) in place of the app's.
     * @param  string|null  $fingerprintOverride  Stored as the code fingerprint, and never replaced by the job.
     *
     * @throws ApiRequestRefused
     */
    public function sendForYak(Thread $thread, ApiRequestInput $input, string $name, int $expectedStatus, ?int $taskRunId, string $clientKey, ?string $app = null, bool $isKept = true, array $shownPaths = [], int $keptPerTurn = self::KEPT_PER_TURN, ?int $port = null, ?string $fingerprintOverride = null): ThreadApiResponse
    {
        $app = $this->appNamed($thread, $app);

        return $this->create($thread, $input, $clientKey, [
            'sent_by' => ApiRequestSender::Yak->value,
            'task_run_id' => $taskRunId,
            'expected_status' => $expectedStatus,
            'shown_paths' => $shownPaths === [] ? null : $shownPaths,
            'base_branch_port' => $port,
            'code_fingerprint' => $fingerprintOverride,
        ], function () use ($thread, $name, $taskRunId, $app, $isKept, $keptPerTurn): ThreadApiRequest {
            $existing = $isKept ? ThreadApiRequest::query()
                ->where(['thread_id' => $thread->id, 'app' => $app, 'created_by' => ApiRequestSender::Yak->value, 'name' => $name, 'is_kept' => true])
                ->first() : null;

            if ($existing === null && $isKept && $this->keptInTurn($thread, $taskRunId) >= $keptPerTurn) {
                throw new ApiRequestRefused('Keep at most ' . $keptPerTurn . ' requests per turn. Use keep: false to explore.');
            }

            return $existing ?? ThreadApiRequest::query()->create(['thread_id' => $thread->id, 'app' => $app, 'name' => mb_substr($name, 0, 200), 'created_by' => ApiRequestSender::Yak->value, 'is_kept' => $isKept]);
        }, $app);
    }

    /** The kept requests that Claude sent in a turn (no turn means the sends that belong to none). */
    private function keptInTurn(Thread $thread, ?int $turnId): int
    {
        return ThreadApiRequest::query()
            ->where('thread_id', $thread->id)
            ->where('created_by', ApiRequestSender::Yak->value)
            ->where('is_kept', true)
            ->whereHas('responses', fn ($query) => $turnId === null ? $query->whereNull('task_run_id') : $query->where('task_run_id', $turnId))
            ->count();
    }

    /**
     * Queues the waiting rows of a thread whose app is ready. A changing request that waited too long ends as failed.
     */
    public function resumeWaiting(Thread $thread): void
    {
        $isChanged = false;

        foreach (ThreadApiResponse::query()->whereNull('base_branch_port')->where('thread_id', $thread->id)->where('state', ApiResponseState::Waiting->value)->orderBy('id')->get() as $response) {
            if ($response->method !== 'GET' && $response->created_at->lt(now()->subSeconds(self::CHANGING_WAIT_SECONDS))) {
                $isChanged = $this->conclude($response, ApiResponseState::Waiting, ApiResponseState::Failed, ['error' => 'The app is ready now. Send this request again if you still want it.']) || $isChanged;

                continue;
            }

            $isChanged = $this->move($response, ApiResponseState::Waiting, ApiResponseState::Queued) || $isChanged;
        }

        if ($isChanged) {
            $this->startNext($thread);
            $this->publish($thread);
        }
    }

    /** Gives a claimed row back to waiting. False when the row is no longer sending. */
    public function returnToWaiting(ThreadApiResponse $response): bool
    {
        return ThreadApiResponse::query()->whereKey($response->id)->where('state', ApiResponseState::Sending->value)
            ->update(['state' => ApiResponseState::Waiting->value, 'sent_at' => null, 'updated_at' => now()]) === 1;
    }

    /** Ends every row that still waits for the app or for a free place. */
    public function failWaiting(Thread $thread, string $sentence): void
    {
        $waiting = ThreadApiResponse::query()
            ->where('thread_id', $thread->id)
            ->where(fn ($query) => $query
                ->where('state', ApiResponseState::Queued->value)
                ->orWhere(fn ($waitingRows) => $waitingRows->where('state', ApiResponseState::Waiting->value)->whereNull('base_branch_port')));
        $yakTurns = (clone $waiting)->where('sent_by', ApiRequestSender::Yak->value)->pluck('task_run_id', 'id');
        $count = $waiting->update(['state' => ApiResponseState::Failed->value, 'error' => $sentence, 'finished_at' => now(), 'updated_at' => now()]);

        foreach ($yakTurns->keys() as $id) {
            $this->answerClaude($id);
        }

        foreach ($yakTurns->unique() as $turnId) {
            $this->cards->publishQuietly($thread->id, $turnId);
        }

        if ($count > 0) {
            $this->publishQuietly($thread);
        }
    }

    /** Claude's tool call waits for its row to end: the answer is sent once, and a failed send never fails the caller. */
    private function answerClaude(int $responseId): void
    {
        try {
            app(ApiToolAnswer::class)->send(ThreadApiResponse::query()->find($responseId));
        } catch (Throwable $exception) {
            Log::warning('The answer of an API request tool call could not be sent.', ['exception' => $exception::class]);
        }
    }

    /**
     * Ends every row of a closing thread, the ones that were sending too, then stops the curl of those, best
     * effort: the sandbox may be going away and nothing here may fail or slow the close.
     */
    public function failForClosedThread(Thread $thread): void
    {
        $this->inItsOwnTry(fn () => $this->failWaiting($thread, 'This thread was closed before the request was sent.'));

        $stopped = [];

        foreach (ThreadApiResponse::query()->where('thread_id', $thread->id)->where('state', ApiResponseState::Sending->value)->get() as $response) {
            $this->inItsOwnTry(function () use ($response, &$stopped): void {
                if ($this->conclude($response, ApiResponseState::Sending, ApiResponseState::Failed, ['error' => $this->withMaybeDone('This thread was closed while the request was being sent.', $response)], trim: false)) {
                    $stopped[] = $response->public_id;
                }
            });
        }

        foreach ($stopped as $callId) {
            try {
                $this->curl->cancel($thread, $callId, self::CLOSING_STOP_SECONDS);
            } catch (Throwable $exception) {
                Log::warning('An API request could not be stopped while its thread closed.', ['exception' => $exception::class]);
            }
        }

        $this->publishQuietly($thread);
    }

    /**
     * Marks the row canceled first, then stops curl. A final row is left alone.
     */
    public function cancel(ThreadApiResponse $response): void
    {
        for ($attempt = 0; $attempt < 3; $attempt++) {
            $state = ThreadApiResponse::query()->find($response->id)?->state;

            if ($state === null || $state->isFinal()) {
                return;
            }

            $error = $state === ApiResponseState::Sending ? $this->withMaybeDone('Canceled.', $response) : 'Canceled.';

            if (! $this->conclude($response, $state, ApiResponseState::Canceled, ['error' => $error], trim: false)) {
                continue;
            }

            $thread = Thread::withoutGlobalScopes()->find($response->thread_id);

            if ($thread !== null) {
                if ($state === ApiResponseState::Sending) {
                    $this->curl->cancel($thread, $response->public_id);
                }

                $this->startNext($thread);
                $this->publish($thread);
            }

            return;
        }
    }

    /**
     * Ends a row that did not start (waiting or queued) as canceled with `$sentence`, which Claude reads as the
     * answer. False when the row had started or ended in the meantime: nothing was canceled.
     */
    public function cancelUnsent(ThreadApiResponse $response, string $sentence): bool
    {
        foreach ([ApiResponseState::Waiting, ApiResponseState::Queued] as $from) {
            if ($this->conclude($response, $from, ApiResponseState::Canceled, ['error' => $sentence], trim: false)) {
                $thread = Thread::withoutGlobalScopes()->find($response->thread_id);

                if ($thread !== null) {
                    $this->startNext($thread);
                    $this->publish($thread);
                }

                return true;
            }
        }

        return false;
    }

    /**
     * Cancels what is still going and deletes the request with its responses. The delete runs under the thread's
     * row lock and only when nothing is still going; a row added meanwhile is canceled in the next round. The
     * sandbox is called outside the lock, in cancel().
     */
    public function delete(ThreadApiRequest $request): void
    {
        for ($attempt = 0; $attempt < 3; $attempt++) {
            foreach ($request->responses()->get() as $response) {
                $this->cancel($response);
            }

            $isDeleted = DB::transaction(function () use ($request, $attempt): bool {
                Thread::withoutGlobalScopes()->whereKey($request->thread_id)->lockForUpdate()->value('id');

                if ($attempt < 2 && $request->responses()->get()->contains(fn (ThreadApiResponse $response): bool => ! $response->state->isFinal())) {
                    return false;
                }

                $request->delete();

                return true;
            });

            if ($isDeleted) {
                break;
            }
        }

        $this->publishFor($request->thread_id);
    }

    public function rename(ThreadApiRequest $request, string $name): void
    {
        $request->forceFill(['name' => mb_substr(trim($name), 0, 200)])->save();
        $this->publishFor($request->thread_id);
    }

    /**
     * The cache keeps the state of the preview; this is the one place a change of it reaches the waiting rows.
     */
    public static function previewStateChanged(Thread $thread, string $state): void
    {
        try {
            if (! ThreadApiResponse::query()->where('thread_id', $thread->id)->where('state', ApiResponseState::Waiting->value)->exists()) {
                return;
            }

            $requests = app(self::class);

            match ($state) {
                'ready' => $requests->resumeWaiting($thread),
                'failing' => $requests->failWaiting($thread, 'The app did not start, so the request was not sent.'),
                'no_manifest' => $requests->failWaiting($thread, 'This branch has no preview settings, so the request was not sent.'),
                'invalid_manifest' => $requests->failWaiting($thread, 'The preview settings are not valid, so the request was not sent.'),
                default => null,
            };
        } catch (Throwable $exception) {
            Log::warning('Waiting API requests could not follow the preview state.', ['exception' => $exception::class]);
        }
    }

    /**
     * Asks for the preview of a thread that has waiting rows, without waiting on the sandbox, and queues them when it is ready. Used after a row is
     * created and by the sweep. Never runs inside a transaction.
     */
    public function advance(Thread $thread): void
    {
        $outcome = app(ThreadPreviewWaker::class)->requestWake($thread);

        match ($outcome->state) {
            'ready' => $this->resumeWaiting($thread),
            'closed' => $this->failWaiting($thread, 'This thread is closed. The request was not sent.'),
            'local_machine' => $this->failWaiting($thread, self::ON_COMPUTER),
            'destroyed' => $this->failWaiting($thread, self::SANDBOX_REMOVED),
            'no_manifest' => $this->failWaiting($thread, 'This branch has no preview settings, so the request was not sent.'),
            'failing' => $this->failWaiting($thread, 'The app did not start, so the request was not sent.'),
            default => null,
        };
    }

    /**
     * Starts the oldest queued rows that fit under the limit of 3 sends at a time. A job that finds no place does
     * nothing and ends; the send that frees a place calls this. A row may get a second job: the claim lets one send.
     */
    public function startNext(Thread $thread): void
    {
        $free = self::SENDS_AT_ONCE - ThreadApiResponse::query()->where('thread_id', $thread->id)->where('state', ApiResponseState::Sending->value)->count();

        if ($free <= 0) {
            return;
        }

        ThreadApiResponse::query()
            ->where('thread_id', $thread->id)
            ->where('state', ApiResponseState::Queued->value)
            ->orderBy('id')
            ->limit($free)
            ->pluck('id')
            ->each(fn (int $id) => SendApiRequestJob::dispatch($id));
    }

    /**
     * Takes a queued row for sending in one conditional update, under the thread's row lock so the limit of 3
     * holds when sends start together. A waiting row is never claimed: nothing dispatches a job for it, the
     * app becoming ready queues it first. A queued row only starts when it is among the oldest that fit; the
     * rest wait in order, stay visible as queued and can be canceled. They are not checked against the 60
     * seconds of a changing request: that rule applies only at the moment the app becomes ready.
     */
    public function claim(ThreadApiResponse $response): bool
    {
        return DB::transaction(function () use ($response): bool {
            Thread::withoutGlobalScopes()->whereKey($response->thread_id)->lockForUpdate()->value('id');

            $sending = ThreadApiResponse::query()->where('thread_id', $response->thread_id)->where('state', ApiResponseState::Sending->value)->count();
            $ahead = ThreadApiResponse::query()->where('thread_id', $response->thread_id)->where('state', ApiResponseState::Queued->value)->where('id', '<', $response->id)->count();

            if ($sending + $ahead >= self::SENDS_AT_ONCE) {
                return false;
            }

            return ThreadApiResponse::query()
                ->whereKey($response->id)
                ->where('state', ApiResponseState::Queued->value)
                ->update(['state' => ApiResponseState::Sending->value, 'sent_at' => now(), 'updated_at' => now()]) === 1;
        }, 3);
    }

    /**
     * Ends a row that is `$from` and no longer. False when something else ended it first: the result is dropped.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function conclude(ThreadApiResponse $response, ApiResponseState $from, ApiResponseState $to, array $attributes = [], bool $trim = true): bool
    {
        $isConcluded = ThreadApiResponse::query()
            ->whereKey($response->id)
            ->where('state', $from->value)
            ->update([...$attributes, 'state' => $to->value, 'finished_at' => now(), 'updated_at' => now()]) === 1;

        if ($isConcluded && $trim) {
            ThreadApiRequest::query()->find($response->thread_api_request_id)?->trimResponses();
        }

        if ($isConcluded && $response->sent_by === ApiRequestSender::Yak) {
            $this->answerClaude($response->id);
            $this->cards->publishQuietly($response->thread_id, $response->task_run_id);
        }

        return $isConcluded;
    }

    /** Ends rows that stayed sending past the limit, and queues what can start. Run by the sweep. */
    public function sweep(): void
    {
        $threadIds = [];

        $lost = ThreadApiResponse::query()
            ->where('state', ApiResponseState::Sending->value)
            ->where('sent_at', '<', now()->subSeconds(self::LOST_AFTER_SECONDS))
            ->get();

        foreach ($lost as $response) {
            $this->inItsOwnTry(function () use ($response, &$threadIds): void {
                if ($this->conclude($response, ApiResponseState::Sending, ApiResponseState::Failed, ['error' => 'Yak lost the connection. ' . self::MAYBE_DONE])) {
                    $threadIds[$response->thread_id] = true;
                }
            });
        }

        $waiting = ThreadApiResponse::query()->whereNull('base_branch_port')->where('state', ApiResponseState::Waiting->value)->distinct()->pluck('thread_id');
        $queued = ThreadApiResponse::query()->where('state', ApiResponseState::Queued->value)->distinct()->pluck('thread_id');

        foreach (Thread::withoutGlobalScopes()->whereIn('id', $waiting)->get() as $thread) {
            $this->inItsOwnTry(fn () => $this->advance($thread));
        }

        foreach (Thread::withoutGlobalScopes()->whereIn('id', [...$queued, ...array_keys($threadIds)])->get() as $thread) {
            $this->inItsOwnTry(function () use ($thread): void {
                $this->startNext($thread);
                $this->publish($thread);
            });
        }
    }

    /** One thread that fails must not stop the others: only the class name is logged. */
    private function inItsOwnTry(Closure $work): void
    {
        try {
            $work();
        } catch (Throwable $exception) {
            Log::warning('The API request sweep failed for a thread.', ['exception' => $exception::class]);
        }
    }

    /** A failed broadcast never stops the work that called it; only the class name is logged. */
    public function publishQuietly(Thread $thread): void
    {
        $this->inItsOwnTry(fn () => $this->publish($thread));
    }

    public function publish(Thread $thread): void
    {
        $this->publishFor($thread->id);
    }

    public function withMaybeDone(string $sentence, ThreadApiResponse $response): string
    {
        return $response->method === 'GET' ? $sentence : "{$sentence} " . self::MAYBE_DONE;
    }

    /** The page of a thread shows the requests of its sub-threads too, so the parent hears about them as well. */
    private function publishFor(int $threadId): void
    {
        $parentId = Thread::withoutGlobalScopes()->whereKey($threadId)->value('parent_thread_id');

        foreach (array_filter([$threadId, $parentId]) as $id) {
            $this->publisher->append((int) $id, 'api_requests.changed', [], isStored: false);
        }
    }

    /**
     * @param  array<string, mixed>  $sender
     * @param  callable(): ThreadApiRequest  $resolveRequest  runs inside the transaction, under the thread's row lock
     *
     * @throws ApiRequestRefused
     */
    private function create(Thread $thread, ApiRequestInput $input, string $clientKey, array $sender, callable $resolveRequest, string $app): ThreadApiResponse
    {
        if (! Str::isUuid($clientKey)) {
            throw new InvalidArgumentException('The client key must be a UUID.');
        }

        $this->assertCanSend($thread);

        $isNew = false;

        try {
            $response = DB::transaction(function () use ($thread, $input, $clientKey, $sender, $resolveRequest, &$isNew): ThreadApiResponse {
                Thread::withoutGlobalScopes()->whereKey($thread->id)->lockForUpdate()->value('id');

                if (($existing = $this->byClientKey($thread, $clientKey)) !== null) {
                    return $existing;
                }

                $before = ThreadApiRequest::query()->where('thread_id', $thread->id)->where('is_kept', true)->count();
                $request = $resolveRequest();

                if ($before >= self::MAXIMUM_REQUESTS && ThreadApiRequest::query()->where('thread_id', $thread->id)->where('is_kept', true)->count() > $before) {
                    throw new ApiRequestRefused('This thread has ' . self::MAXIMUM_REQUESTS . ' requests. Delete some first.');
                }

                $isNew = true;

                return ThreadApiResponse::query()->create([
                    ...$sender,
                    'thread_api_request_id' => $request->id,
                    'client_key' => $clientKey,
                    'method' => $input->method,
                    'path' => $input->path,
                    'parameters' => $input->parameters,
                    'headers' => $input->headers,
                    'body' => $input->body,
                    'key_label' => $input->keyLabel,
                    'state' => ApiResponseState::Waiting->value,
                ]);
            });
        } catch (UniqueConstraintViolationException) {
            return $this->byClientKey($thread, $clientKey) ?? throw new ApiRequestRefused('This request was sent twice at once. Try again.');
        }

        if ($isNew) {
            $this->publish($thread);

            if ($response->base_branch_port === null) {
                $this->advance($thread);
            } elseif ($this->move($response, ApiResponseState::Waiting, ApiResponseState::Queued)) {
                // The default branch runs on its own port: the preview of this branch is neither woken nor waited for.
                $this->startNext($thread);
            }
        }

        return $response->fresh() ?? $response;
    }

    /** @throws ApiRequestRefused */
    private function assertCanSend(Thread $thread): void
    {
        $thread->refresh();

        if (! $thread->isOpen()) {
            throw new ApiRequestRefused(self::CLOSED);
        }

        if ($thread->owner_side === ThreadOwnerSide::Device) {
            throw new ApiRequestRefused(self::ON_COMPUTER);
        }

        if ($thread->sandbox_state === ThreadSandboxState::None) {
            throw new ApiRequestRefused(self::SANDBOX_NOT_CREATED);
        }

        if (in_array($thread->sandbox_state, [ThreadSandboxState::Destroying, ThreadSandboxState::Destroyed], true)) {
            throw new ApiRequestRefused(self::SANDBOX_REMOVED);
        }
    }

    private function byClientKey(Thread $thread, string $clientKey): ?ThreadApiResponse
    {
        return ThreadApiResponse::query()->where('thread_id', $thread->id)->where('client_key', $clientKey)->first();
    }

    private function move(ThreadApiResponse $response, ApiResponseState $from, ApiResponseState $to): bool
    {
        return ThreadApiResponse::query()->whereKey($response->id)->where('state', $from->value)->update(['state' => $to->value, 'updated_at' => now()]) === 1;
    }

    private function isOwnedBy(ThreadApiRequest $request, ?User $person): bool
    {
        return $person !== null && $request->created_by === ApiRequestSender::Person && $request->created_by_user_id === $person->id;
    }

    /** What the person sends equals what the request was sent with in any of its kept responses, so that an earlier response can be sent again. */
    private function isUnchanged(ThreadApiRequest $request, ApiRequestInput $input): bool
    {
        return $request->responses()->select(['id', 'thread_api_request_id', 'method', 'path', 'parameters', 'headers', 'body', 'key_label'])->get()->contains(fn (ThreadApiResponse $kept): bool => $kept->method === $input->method
            && $kept->path === $input->path
            && $kept->parameters == $input->parameters
            && $kept->headers == $input->headers
            && (string) $kept->body === $input->body
            && $kept->key_label === $input->keyLabel);
    }

    /** The app a send names; none means the default app, which is named in the settings when they declare apps. */
    public function appNamed(Thread $thread, ?string $app): string
    {
        return $app ?? app(ThreadPreviewDevServer::class)->cachedManifest($thread)?->app(null)->name ?? 'default';
    }

    /** The path and what is set, for example `/v1/widgets, color red`. */
    private function nameFor(ApiRequestInput $input): string
    {
        $set = array_map(fn (array $row): string => "{$row['name']} {$row['value']}", array_filter($input->parameters, fn (array $row): bool => $row['isOn']));

        return mb_substr(implode(', ', [$input->path, ...$set]), 0, 200);
    }
}
