<?php

namespace App\Http\Controllers\Threads;

use App\Http\Controllers\Controller;
use App\Http\Resources\ThreadAccessRequestData;
use App\Http\Resources\ThreadAgentsData;
use App\Http\Resources\ThreadAppNotesData;
use App\Http\Resources\ThreadCardsData;
use App\Http\Resources\ThreadPageData;
use App\Http\Resources\ThreadQueueData;
use App\Http\Resources\ThreadQueuedMessagesData;
use App\Http\Resources\ThreadRecapData;
use App\Http\Resources\ThreadRequestData;
use App\Http\Resources\ThreadRunLogData;
use App\Http\Resources\ThreadShowData;
use App\Models\TaskRun;
use App\Models\Thread;
use App\Services\Threads\SlashCommands;
use App\Services\Threads\ThreadCiChecks;
use App\Services\Threads\ThreadTasks;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class ThreadController extends Controller
{
    public function show(Request $request, Thread $thread): Response
    {
        // A hidden thread answers exactly like a missing one.
        abort_unless(Gate::allows('view', $thread), 404);

        $entryId = $request->query('log');

        $page = ThreadShowData::build($thread, $request->user() ?? abort(401));
        $page['thread']['hasRepository'] = $thread->hasRepository();

        return Inertia::render('Threads/Show', [
            ...$page,
            'accessRequests' => ThreadAccessRequestData::openFor($thread, $request->user()),
            'pullRequest' => ThreadPageData::webPullRequest($thread),
            ...self::repositoryQuestionProps($thread, $request, $page['card']),
            ...self::ciChecksProps($thread, $request, $page['card'], $page['stopped']),
            ...(($waitingProgress = ThreadRequestData::waitingForRepositoryProgress($thread)) === null ? [] : ['progress' => $waitingProgress]),
            ...(($appNotes = ThreadAppNotesData::for($thread)) === null ? [] : ['appNotes' => $appNotes]),
            'turnAnchors' => $thread->is_legacy ? [] : ThreadShowData::turnAnchors($thread),
            'isExpiredCoOwnerStop' => ! $thread->is_legacy && ($head = ThreadTasks::head($thread)) !== null && ThreadCardsData::isExpiredCoOwnerStop($head),
            'queuedMessages' => $queuedMessages = ThreadQueuedMessagesData::for($thread, $request->user()),
            'queue' => ThreadQueueData::for($thread, $request->user(), $queuedMessages),
            'runs' => $runs = ThreadRunLogData::runs($thread),
            'recap' => ThreadRecapData::for($thread, $request->user(), $runs),
            'agents' => ThreadAgentsData::for($thread),
            'slashCommands' => app(SlashCommands::class)->forThread($thread),
            'openLog' => (is_string($entryId) && ctype_digit($entryId) ? ThreadRunLogData::locate($thread, (int) $entryId) : null) ?? $this->openRun($request, $thread),
        ]);
    }

    /**
     * The web page's wider repository question and the card it makes; empty when the shared props already say it.
     *
     * @return array<string, mixed>
     */
    private static function repositoryQuestionProps(Thread $thread, Request $request, ?string $sharedCard): array
    {
        $question = ThreadCardsData::webRepositoryQuestion($thread, $request->user() ?? abort(401));

        if ($question === null) {
            return [];
        }

        return in_array($sharedCard, [null, 'repository_question'], true) ? ['repositoryQuestion' => $question, 'card' => 'repository_question'] : [];
    }

    /**
     * The GitHub checks of a thread that waits on or stopped at CI, and the card they make in place of the generic stop.
     *
     * @param  array{kind: string}|null  $stopped
     * @return array<string, mixed>
     */
    private static function ciChecksProps(Thread $thread, Request $request, ?string $sharedCard, ?array $stopped): array
    {
        if (! in_array($sharedCard, [null, 'stopped'], true) || ($stopped['kind'] ?? null) === 'cancelled') {
            return ['ciChecks' => null];
        }

        $ciChecks = ThreadCiChecks::for($thread, $request->user());

        return $ciChecks === null ? ['ciChecks' => null] : ['ciChecks' => $ciChecks, 'card' => 'ci_checks'];
    }

    /**
     * A `?run=` address opens the full log of that run of the thread, on its first step.
     *
     * @return array{runId: string, entryId: null}|null
     */
    private function openRun(Request $request, Thread $thread): ?array
    {
        $runId = $request->query('run');

        if ($thread->is_legacy || ! is_string($runId) || ! ctype_digit($runId) || ! TaskRun::query()->where('thread_id', $thread->id)->whereKey((int) $runId)->exists()) {
            return null;
        }

        return ['runId' => $runId, 'entryId' => null];
    }
}
