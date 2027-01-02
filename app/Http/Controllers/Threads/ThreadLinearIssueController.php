<?php

namespace App\Http\Controllers\Threads;

use App\DataTransferObjects\ThreadMessageInput;
use App\Enums\MessageDelivery;
use App\Exceptions\ThreadActionRefused;
use App\Http\Controllers\Controller;
use App\Http\Requests\Threads\AnswerThreadLinearIssueRequest;
use App\Http\Requests\Threads\LinkThreadLinearIssueRequest;
use App\Http\Resources\ThreadLinearIssuesData;
use App\Jobs\Threads\AnswerThreadLinearIssueJob;
use App\Jobs\Threads\LinkThreadLinearIssueJob;
use App\Jobs\Threads\UnlinkThreadLinearIssueJob;
use App\Models\ActionRun;
use App\Models\Artifact;
use App\Models\LinearOauthConnection;
use App\Models\Thread;
use App\Models\ThreadLinearIssue;
use App\Models\User;
use App\Services\Linear\ThreadLinearIssues;
use App\Services\Remote\ActionRuns;
use App\Services\Remote\RemoteAudience;
use App\Services\Remote\RemoteRead;
use App\Services\Threads\IdeaPages;
use App\Services\Threads\IdeaTicketTurn;
use App\Services\Threads\ThreadMessageSender;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * Links Linear tickets to a thread family and starts the ticket-creating turn. Nothing here waits on Linear: the
 * search is a remote read and each change is a queued job whose run the page shows.
 *
 * @phpstan-import-type FetchedData from RemoteRead
 */
class ThreadLinearIssueController extends Controller
{
    public const CREATE_MESSAGE = 'Create a Linear ticket from this work.';

    private const SEARCH_FRESH_SECONDS = 60;

    private const PREVIEW_FRESH_SECONDS = 60;

    public function search(Request $request, Thread $thread): JsonResponse
    {
        $this->authorizeDriving($thread);

        $userId = ($request->user() ?? abort(401))->id;
        $query = trim((string) $request->query('q'));

        if ($query === '') {
            return response()->json(['state' => 'ready', 'data' => [], 'updatedAt' => null, 'error' => null]);
        }

        return response()->json($this->read(
            "linear-issue-search:{$thread->id}:{$userId}:" . md5(mb_strtolower($query)),
            self::SEARCH_FRESH_SECONDS,
            static fn (): array => ThreadLinearIssuesData::search($query, User::query()->findOrFail($userId)),
            RemoteAudience::forThread($thread),
            $request->boolean('retry'),
        ));
    }

    /**
     * The hover card of a ticket named in the thread, for everyone who can read the thread.
     */
    public function preview(Request $request, Thread $thread, string $identifier): JsonResponse
    {
        // A hidden thread answers exactly like a missing one.
        abort_unless(Gate::allows('view', $thread), 404);
        $connection = LinearOauthConnection::active() ?? abort(404);
        $user = $request->user() ?? abort(401);
        $userId = $user->id;

        return response()->json($this->read(
            "linear-issue-preview:{$connection->workspace_id}:{$userId}:{$identifier}",
            self::PREVIEW_FRESH_SECONDS,
            static fn (): ?array => ThreadLinearIssuesData::preview($identifier, User::query()->findOrFail($userId)),
            RemoteAudience::forUser($user, ['linearIssuePreview']),
            $request->boolean('retry'),
        ));
    }

    public function store(LinkThreadLinearIssueRequest $request, Thread $thread): RedirectResponse
    {
        $user = $request->user() ?? abort(401);
        $reference = trim((string) $request->validated('issue'));

        ActionRuns::startAndDispatch($thread, LinkThreadLinearIssueJob::kindFor($reference), $user, fn (ActionRun $run) => LinkThreadLinearIssueJob::dispatch($run->id, $thread->id, $user->id, $reference));

        return back();
    }

    public function destroy(Request $request, Thread $thread, ThreadLinearIssue $row): RedirectResponse
    {
        $this->authorizeDriving($thread);
        abort_unless($row->thread_id === $thread->rootThread()->id, 404);

        ActionRuns::startAndDispatch($thread, UnlinkThreadLinearIssueJob::kindFor($row->id), $request->user(), fn (ActionRun $run) => UnlinkThreadLinearIssueJob::dispatch($run->id, $row->id));

        return back();
    }

    public function create(Request $request, Thread $thread, ThreadMessageSender $sender): RedirectResponse
    {
        $this->authorizeDriving($thread);
        $user = $request->user() ?? abort(401);
        $connection = LinearOauthConnection::active();

        if (! ThreadLinearIssuesData::forFamily($thread, $user, app(ThreadLinearIssues::class)->forThread($thread), $connection)['canCreate']) {
            return back()->with('error', $connection === null ? 'Linear is not connected.' : 'You cannot create tickets from this thread.');
        }

        try {
            $input = $thread->is_idea && ! $thread->isChild()
                ? self::ideaTicketInput($request, $thread)
                : new ThreadMessageInput(self::CREATE_MESSAGE, null, null, null, MessageDelivery::Steer, null, queueWithoutRepository: true);
            $result = $sender->send($thread, $user, $input);
        } catch (ThreadActionRefused $refusal) {
            return back()->with('error', $refusal->getMessage());
        }

        return $result->threadId !== null ? redirect()->route('threads.show', $result->threadId) : back();
    }

    /**
     * The ticket of an idea is made from the text that the person has read, so the request names the file and the version they saw.
     *
     * @throws ThreadActionRefused
     */
    private static function ideaTicketInput(Request $request, Thread $idea): ThreadMessageInput
    {
        $requested = $request->string('file')->toString();
        $file = collect(IdeaPages::requestsOf($idea))->first(fn (Artifact $file): bool => $file->public_id === $requested);
        $text = $file === null ? null : IdeaPages::text($file);

        if ($idea->hasPublicRepoLimits()) {
            throw ThreadActionRefused::because(ThreadActionRefused::THREAD_BLOCKED, 'You cannot create tickets from this thread.');
        }

        if ($file === null || blank($text)) {
            throw ThreadActionRefused::because(ThreadActionRefused::THREAD_BLOCKED, 'The text for the ticket is not there yet.');
        }

        if ($request->integer('version') !== $file->currentVersion()) {
            throw ThreadActionRefused::because(ThreadActionRefused::THREAD_BLOCKED, 'The text changed since you opened it. Read it again first.');
        }

        return new ThreadMessageInput(IdeaTicketTurn::message((string) $file->filename), null, IdeaTicketTurn::INTENT, null, MessageDelivery::Steer, null, prompt: IdeaTicketTurn::prompt($file, $text, isAgain: (IdeaTicketTurn::states($idea)[$file->filename] ?? null) === 'missing'));
    }

    public function answer(AnswerThreadLinearIssueRequest $request, Thread $thread, ThreadLinearIssue $row): RedirectResponse
    {
        abort_unless($row->thread_id === $thread->rootThread()->id && $row->check_state === 'asking', 404);

        $moveIt = $request->boolean('move');
        ActionRuns::startAndDispatch($thread, AnswerThreadLinearIssueJob::kindFor($row->id), $request->user(), fn (ActionRun $run) => AnswerThreadLinearIssueJob::dispatch($run->id, $row->id, $moveIt));

        return back();
    }

    /**
     * A read whose last attempt failed waits a minute before the next one, unless a person pressed Try again.
     *
     * @param  Closure(): mixed  $fetch
     * @return FetchedData
     */
    private function read(string $key, int $freshSeconds, Closure $fetch, RemoteAudience $audience, bool $isRetry): array
    {
        $fetched = RemoteRead::read($key, $freshSeconds, $fetch, $audience);

        if ($isRetry && $fetched['state'] === 'unreachable') {
            RemoteRead::retry($key, $fetched);
            $fetched = RemoteRead::read($key, $freshSeconds, $fetch, $audience);
        }

        return $fetched;
    }

    private function authorizeDriving(Thread $thread): void
    {
        // A hidden thread answers exactly like a missing one.
        abort_unless(Gate::allows('view', $thread), 404);
        Gate::authorize('drive', $thread);
    }
}
