<?php

namespace App\Http\Resources;

use App\Enums\RepositoryRole;
use App\Enums\ReviewSkipCode;
use App\Enums\TaskMode;
use App\Enums\TaskStatus;
use App\Jobs\Threads\ResumeDeepReviewJob;
use App\Jobs\Threads\ReviewPullRequestOnceJob;
use App\Models\ClaudeAccount;
use App\Models\PrReview;
use App\Models\PrReviewComment;
use App\Models\PrReviewFinding;
use App\Models\PrReviewRating;
use App\Models\Repository;
use App\Models\Thread;
use App\Models\ThreadRepository;
use App\Models\User;
use App\Models\YakTask;
use App\Services\CoOwner\GitHubWriteAccess;
use App\Services\Remote\RemoteAudience;
use App\Services\Threads\PullRequests\MergeAllPlan;
use App\Services\Threads\PullRequests\MergeOrder;
use App\Services\Threads\ThreadAccess;
use App\Services\Threads\ThreadReviews;
use App\Services\Threads\ThreadTasks;
use App\Support\Markdown;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * What a thread page shows of the reviews of its pull requests: the live state of each one for the Overview rail, the
 * header and the list, and the events of the history for the conversation. Built from the database alone. The array
 * shapes are the source of truth for `ThreadReviews` and its parts in `resources/js/types/reviews.ts`.
 *
 * `failure.kind` is `usage_limit`, `timeout`, `sandbox`, `output` or `other`; `tier.level` is `quick` or `careful`; a finding's `severity` is
 * `must_fix`, `should_fix` or `consider` and its `proof` `reproduced` or `traced`; a teammate's `state` is `approved`,
 * `changes_requested`, `commented` or `requested`. `state` is one of `off`, `skipped`, `none`, `queued`, `reviewing`, `deep_running`, `deep_held`, `reviewed`, `stale`,
 * `failed` and `deep_failed`; see {@see ThreadReviews}. A `glyph` is the small chip of a pull request button or a list
 * row: `tone` is null until a review exists, and `activity` says what Yak is doing now.
 *
 * @phpstan-import-type ReviewRow from ThreadReviews
 * @phpstan-import-type ReviewAddress from ThreadReviewAddressData
 * @phpstan-import-type ReviewTab from ThreadReviewTabData
 * @phpstan-import-type ReviewStatus from ReviewStatusData
 *
 * @phpstan-type ActionRunShape array{id: int, kind: string, status: 'pending'|'done'|'failed', message: ?string, result: array<string, mixed>|null, startedAt: string, finishedAt: ?string}
 * @phpstan-type ReviewGlyph array{tone: 'fail'|'warn'|'ok'|null, mustFix: int, activity: 'running'|'held'|'limit'|null}
 *
 * @phpstan-import-type FindingRating from FindingRatingData
 *
 * @phpstan-type ReviewFindingLine array{id: int, severity: string, isQuestion: bool, file: string, line: int, body: string, proof: ?string, rating: FindingRating}
 * @phpstan-type PullRequestReviewStatus array{
 *     pullRequest: array{number: int, repo: string, url: string, headSha: ?string, title: ?string, state: 'open'|'merged'|'closed', isDraft: bool, closedAt: ?string},
 *     isPrimary: bool,
 *     state: string,
 *     skip: ?array{code: string, reason: string},
 *     round: int,
 *     scope: ?string,
 *     reviewedSha: ?string,
 *     isBehindHead: bool,
 *     verdict: ?string,
 *     counts: array{mustFix: int, shouldFix: int, questions: int, nits: int},
 *     findings: array{open: int, addressed: int, total: int, notPosted: int},
 *     deep: ?array{state: string, heldUntil: ?string, percent: ?int, done: ?int, total: ?int},
 *     failure: ?array{kind: string, resetsAt: ?string, message: ?string},
 *     tier: ?array{level: string, reasons: list<array{code: string, text: string}>},
 *     teammates: list<array{login: string, name: string, state: string, openThreads: int}>,
 *     startedAt: ?string,
 *     settingsUrl: ?string,
 *     runLogUrl: string,
 *     rowId: ?int,
 *     canAskToFix: bool,
 *     canRequestReview: bool,
 *     canReviewOnce: bool,
 *     reviewOnce: ?ActionRunShape,
 *     canResumeDeep: bool,
 *     resumeDeep: ?ActionRunShape,
 *     glyph: ?ReviewGlyph,
 *     status: ReviewStatus,
 * }
 * @phpstan-type ReviewEvent array{
 *     key: string,
 *     kind: 'review_posted'|'deep_finished'|'commits_after_review'|'review_stopped'|'deep_stopped',
 *     at: string,
 *     pullRequest: array{number: int, url: string, repo: string},
 *     sha: ?string,
 *     round: int,
 *     confirmed: int,
 *     isFollowUp: bool,
 *     verdict: ?string,
 *     verdictTone: 'fail'|'warn'|'ok'|null,
 *     summaryHtml: string,
 *     githubUrl: ?string,
 *     totalFindings: int,
 *     mustFix: int,
 *     findings: list<ReviewFindingLine>,
 *     added: int,
 *     withdrawn: int,
 *     failure: ?array{kind: string, resetsAt: ?string, message: ?string},
 * }
 */
final class ThreadReviewsData
{
    private const SEVERITY_ORDER = ['must_fix' => 0, 'should_fix' => 1, 'consider' => 2];

    /**
     * @return array{pullRequests: list<PullRequestReviewStatus>, events: list<ReviewEvent>, address?: ReviewAddress, tabs?: list<ReviewTab>, mergeAll?: array{numbers: list<int>, openCount: int}}
     */
    public static function for(Thread $thread, ?User $viewer): array
    {
        $rows = app(ThreadReviews::class)->forThread($thread);

        if ($rows === []) {
            return ['pullRequests' => [], 'events' => []];
        }

        $urls = array_map(fn (array $row): string => $row['pullRequest']['url'], $rows);
        $pullRequestRows = ThreadRepository::query()->with('thread')->whereIn('pull_request_url', $urls)->where('role', '!=', RepositoryRole::Context->value)->orderBy('id')->get()->keyBy(fn (ThreadRepository $held): string => $held->pull_request_url . '|' . $held->thread_id);
        $repositories = Repository::query()->whereIn('slug', array_unique(array_map(fn (array $row): string => $row['pullRequest']['repo'], $rows)))->get()->keyBy('slug');
        $reviews = PrReview::query()->withoutGlobalScopes()->whereIn('pr_url', $urls)->orderBy('id')->get()->groupBy('pr_url');
        $allFindings = PrReviewFinding::query()->whereIn('pr_url', $urls)->orderBy('id')->get();
        $findings = $allFindings->groupBy('pr_url');
        $ratings = FindingRatingData::ratingsOf($viewer, $allFindings->modelKeys());
        $tasks = YakTask::query()->withoutGlobalScopes()->where('mode', TaskMode::Review)->whereIn('pr_url', $urls)->orderByDesc('id')->get()->groupBy('pr_url');
        $pullRequestTask = $viewer !== null && $thread->hasRepository() && app(ThreadAccess::class)->canDrive($viewer, $thread) ? ThreadTasks::pullRequestTask($thread) : null;
        $requestableUrl = $pullRequestTask !== null && TaskDetailData::actions($pullRequestTask, $pullRequestTask, null, false)['canRequestReview'] ? $pullRequestTask->pr_url : null;
        $onceRuns = ActionRunData::forKinds($thread, ['review-once:*'], 5);
        $resumeRuns = ActionRunData::forKinds($thread, ['resume-deep:*'], 5);
        $canAdminister = $viewer?->can('create', [ClaudeAccount::class, true]) === true;

        $confirmed = PrReviewComment::query()->whereIn('resolved_in_review_id', $reviews->flatten()->pluck('id')->all())->where('resolution_status', 'fixed')->pluck('resolved_in_review_id')->countBy();
        $shown = [];

        foreach ($rows as $row) {
            $pullRequestRow = $pullRequestRows->get($row['pullRequest']['url'] . '|' . $row['threadId']);

            if ($pullRequestRow !== null) {
                $shown[$row['pullRequest']['url']] = ['row' => $pullRequestRow, 'review' => $row];
            }
        }

        $statuses = ReviewStatusData::forEach($shown);
        $pullRequests = [];
        $events = [];

        foreach ($shown as $url => ['row' => $pullRequestRow, 'review' => $row]) {
            $repository = $repositories->get($row['pullRequest']['repo']);
            $allReviews = $reviews->get($url, new Collection);
            $urlReviews = $allReviews->whereNull('dismissed_at')->values();
            $urlTasks = $tasks->get($url, new Collection);
            $current = $urlReviews->last();

            $once = ReviewPullRequestOnceJob::kind($row['pullRequest']['repo'], $row['pullRequest']['number']);
            $status = self::status($row, $pullRequestRow, $statuses[$url], $repository, $current, $urlTasks->first(), $requestableUrl === $url, $onceRuns[$once] ?? null, $canAdminister);
            $status['resumeDeep'] = $resumeRuns[ResumeDeepReviewJob::kind($row['pullRequest']['repo'], $row['pullRequest']['number'])] ?? null;
            $status['canResumeDeep'] = $status['canResumeDeep'] && $viewer !== null && app(ThreadAccess::class)->canDrive($viewer, $thread);
            $status['canReviewOnce'] = $status['canReviewOnce'] && $viewer !== null && $repository !== null && app(ThreadAccess::class)->canDrive($viewer, $thread)
                && app(GitHubWriteAccess::class)->forPage($repository, $viewer, RemoteAudience::forThread($thread)) === 'write';
            $status['canAskToFix'] = $viewer !== null && $thread->isOpen() && $pullRequestRow->thread_id === $thread->id && ($pullRequestRow->ci_status === 'failing' || $pullRequestRow->pull_request_mergeable_state === 'dirty') && app(ThreadAccess::class)->canDrive($viewer, $thread);
            $pullRequests[] = $status;
            array_push($events, ...self::events($row, $allReviews, $findings->get($url, new Collection), $urlTasks->first(), $viewer, $ratings, $confirmed));
        }

        usort($events, fn (array $a, array $b): int => strcmp($a['at'], $b['at']));

        $address = ThreadReviewAddressData::for($thread, $viewer, $rows);

        $feedback = ThreadFeedbackData::forEach($thread, $shown, $statuses, $viewer);
        $tabs = [];

        foreach (ThreadReviewTabData::for($thread, $viewer, $rows, $address['isAddressing']) as $tab) {
            $tab['status'] = $statuses[$tab['url']];
            $tab['feedback'] = $feedback[$tab['url']];
            $tabs[] = $tab;
        }

        return ['pullRequests' => $pullRequests, 'events' => $events, 'address' => $address, 'tabs' => $tabs, ...self::mergeAll($thread, $statuses)];
    }

    /**
     * What "Merge all" of a main thread would merge now, in merge order. Left out when that is fewer than two.
     *
     * @param  array<string, ReviewStatus>  $statuses  by pull request URL
     * @return array{mergeAll?: array{numbers: list<int>, openCount: int}}
     */
    private static function mergeAll(Thread $thread, array $statuses): array
    {
        $rows = $thread->isRoot() ? app(MergeOrder::class)->forMenu($thread) : new Collection;
        $open = $rows->filter(fn (ThreadRepository $row): bool => $row->hasOpenPullRequest())->values();

        if ($open->count() < 2) {
            return [];
        }

        ThreadRepository::loadChecksSettings($open);
        $plan = app(MergeAllPlan::class)->for($thread, $rows, $open->mapWithKeys(fn (ThreadRepository $row): array => [$row->id => ($statuses[(string) $row->pull_request_url] ?? ReviewStatusData::for($row))['key']])->all());
        $numbers = array_values($open->filter(fn (ThreadRepository $row): bool => $plan[$row->id]['isIncluded'])->map(fn (ThreadRepository $row): int => (int) $row->pull_request_number)->all());

        return count($numbers) < 2 ? [] : ['mergeAll' => ['numbers' => $numbers, 'openCount' => $open->count()]];
    }

    /**
     * The chip a pull request button or a list row shows for a review row; null when there is nothing to show.
     *
     * @param  ReviewRow  $row
     * @return ReviewGlyph|null
     */
    public static function glyph(array $row): ?array
    {
        $isLimit = in_array($row['state'], ['failed', 'deep_failed'], true) && ($row['failure']['kind'] ?? null) === 'usage_limit';
        $activity = match (true) {
            in_array($row['state'], ['reviewing', 'deep_running'], true) => 'running',
            $row['state'] === 'deep_held' => 'held',
            $isLimit => 'limit',
            default => null,
        };
        $tone = self::tone($row);

        return $tone === null && $activity === null ? null : ['tone' => $tone, 'mustFix' => $row['counts']['mustFix'], 'activity' => $activity];
    }

    /**
     * The tone of a review: red while a must-fix stands or the verdict asks for changes, amber for suggestions, green
     * otherwise; null before any review.
     *
     * @param  ReviewRow  $row
     * @return 'fail'|'warn'|'ok'|null
     */
    private static function tone(array $row): ?string
    {
        if ($row['round'] === 0) {
            return null;
        }

        return self::verdictTone($row['verdict'], $row['counts']['mustFix'], $row['counts']['shouldFix']);
    }

    /**
     * Yak's verdict as people read it. The verdict is Yak's opinion, and its GitHub review is usually a comment, so the
     * label only says "Approved" or "Changes requested" when Yak submitted that review on GitHub.
     *
     * @param  array<string, mixed>|null  $riskAssessment
     */
    public static function verdictLabel(?string $verdict, ?array $riskAssessment): ?string
    {
        $words = strtolower((string) $verdict);

        return match (true) {
            $verdict === null => null,
            ($riskAssessment['event'] ?? null) === 'APPROVE' => 'Approved',
            ($riskAssessment['event'] ?? null) === 'REQUEST_CHANGES' => 'Changes requested',
            str_contains($words, 'request') => 'Changes needed',
            str_contains($words, 'suggestion') => 'Looks good, with suggestions',
            str_contains($words, 'approve') => 'Looks good',
            default => $verdict,
        };
    }

    /**
     * @return 'fail'|'warn'|'ok'
     */
    private static function verdictTone(?string $verdict, int $mustFix, int $shouldFix): string
    {
        $words = strtolower((string) $verdict);

        return match (true) {
            $mustFix > 0, str_contains($words, 'request') => 'fail',
            $shouldFix > 0, str_contains($words, 'suggestion') => 'warn',
            default => 'ok',
        };
    }

    /**
     * @param  ReviewRow  $row
     * @param  ReviewStatus  $reviewStatus
     * @param  ActionRunShape|null  $onceRun  the latest "Review this PR once" run of this pull request
     * @return PullRequestReviewStatus
     */
    private static function status(array $row, ?ThreadRepository $pullRequestRow, array $reviewStatus, ?Repository $repository, ?PrReview $current, ?YakTask $latestTask, bool $canRequestReview, ?array $onceRun, bool $canAdminister): array
    {
        $state = in_array($pullRequestRow?->pull_request_state, ['merged', 'closed'], true) ? $pullRequestRow->pull_request_state : 'open';
        $isDraft = $pullRequestRow?->pull_request_is_draft === true || ($row['skip']['code'] ?? null) === ReviewSkipCode::Draft->value;
        $skipCode = $row['state'] === 'off' ? ReviewSkipCode::ReviewDisabled->value : ($row['state'] === 'skipped' ? $row['skip']['code'] ?? null : null);
        $isSelfReviewOff = $skipCode === ReviewSkipCode::YakAuthoredSelfReviewOff->value;

        $deep = $row['deep'];

        if ($deep !== null && $current !== null) {
            $candidates = array_values(array_filter((array) ($current->pipeline['deep']['prove']['candidates'] ?? []), is_array(...)));
            $deep = [...$deep, 'done' => $candidates === [] ? null : count(array_filter($candidates, fn (array $candidate): bool => ($candidate['outcome'] ?? null) !== null)), 'total' => $candidates === [] ? null : count($candidates)];
        } elseif ($deep !== null) {
            $deep = [...$deep, 'done' => null, 'total' => null];
        }

        $names = ReviewStatusData::names(array_column($row['teammates'], 'login'));
        $startedAt = $row['state'] === 'reviewing' && $latestTask !== null ? ($latestTask->started_at ?? $latestTask->created_at)?->toIso8601String() : null;

        return [
            'pullRequest' => [...$row['pullRequest'], 'title' => $pullRequestRow?->pull_request_title, 'state' => $state, 'isDraft' => $isDraft, 'closedAt' => $pullRequestRow?->pull_request_closed_at?->toIso8601String()],
            'isPrimary' => $row['isPrimary'],
            'state' => $row['state'],
            'skip' => $row['skip'],
            'round' => $row['round'],
            'scope' => $row['scope'],
            'reviewedSha' => $row['reviewedSha'],
            'isBehindHead' => $row['isBehindHead'],
            'verdict' => self::verdictLabel($row['verdict'], $current?->risk_assessment),
            'counts' => $row['counts'],
            'findings' => $row['findings'],
            'deep' => $deep,
            'failure' => $row['failure'],
            'tier' => $row['tier'],
            'teammates' => array_map(fn (array $teammate): array => [...$teammate, 'name' => $names[$teammate['login']]], $row['teammates']),
            'rowId' => $pullRequestRow?->id,
            'canAskToFix' => false,
            'startedAt' => $startedAt,
            'settingsUrl' => match (true) {
                $row['state'] === 'off' && $repository !== null => route('repos.settings.show', ['repository' => $repository, 'section' => 'review']),
                $isSelfReviewOff && $canAdminister => route('settings.limits'),
                default => null,
            },
            'runLogUrl' => route('pr-reviews.for-pr', ['repoSlug' => $row['pullRequest']['repo'], 'prNumber' => $row['pullRequest']['number']]),
            'canRequestReview' => $canRequestReview,
            'canReviewOnce' => $state === 'open' && ! $isDraft && $skipCode !== null && ! in_array($skipCode, [ReviewSkipCode::Draft->value, ReviewSkipCode::RepositoryInactive->value], true),
            'reviewOnce' => $onceRun,
            'canResumeDeep' => $state === 'open' && $row['state'] === 'deep_held',
            'resumeDeep' => null,
            'glyph' => self::glyph($row),
            'status' => $reviewStatus,
        ];
    }

    /**
     * The history of one pull request's reviews: each posted round, each deep review that finished, the commits that
     * came after the last review, and a review that stopped.
     *
     * @param  ReviewRow  $row
     * @param  Collection<int, PrReview>  $reviews  every round of the pull request, oldest first; the history also names those a later one dismissed
     * @param  Collection<int, PrReviewFinding>  $findings
     * @param  Collection<int, PrReviewRating>  $ratings  the viewer's, by finding id
     * @param  Collection<int, int>  $confirmed  how many comments each review found fixed, by review id
     * @return list<ReviewEvent>
     */
    private static function events(array $row, Collection $reviews, Collection $findings, ?YakTask $latestTask, ?User $viewer, Collection $ratings, Collection $confirmed): array
    {
        $pullRequest = ['number' => $row['pullRequest']['number'], 'url' => $row['pullRequest']['url'], 'repo' => $row['pullRequest']['repo']];
        $events = [];

        $reviews = $reviews->where('id', '<=', $reviews->whereNull('dismissed_at')->last()->id ?? 0)->values();

        $mustFix = fn (Collection $set): int => $set->filter(fn (PrReviewFinding $finding): bool => ! $finding->is_question && $finding->severity === 'must_fix')->count();

        foreach ($reviews as $index => $review) {
            $own = $findings->where('pr_review_id', $review->id);
            $postedAt = $review->pipeline['posted_first_at'] ?? ($review->submitted_at ?? $review->created_at)?->toIso8601String();
            $fast = $own->where('source', PrReviewFinding::SOURCE_FAST)->where('placement', '!=', PrReviewFinding::PLACEMENT_CAPPED);

            $events[] = self::event($pullRequest, "review-{$review->id}", 'review_posted', (string) $postedAt, [
                'sha' => $review->commit_sha_reviewed,
                'round' => $index + 1,
                'confirmed' => $confirmed->get($review->id, 0),
                'isFollowUp' => $index > 0,
                'verdict' => self::verdictLabel($review->verdict, $review->risk_assessment),
                'verdictTone' => self::verdictTone($review->verdict, $mustFix($fast), $fast->filter(fn (PrReviewFinding $finding): bool => ! $finding->is_question && $finding->severity === 'should_fix')->count()),
                'summaryHtml' => Markdown::toHtml($review->summary),
                'githubUrl' => $review->github_review_id === null ? null : "{$review->pr_url}#pullrequestreview-{$review->github_review_id}",
                'totalFindings' => $fast->count(),
                'mustFix' => $mustFix($fast),
                'findings' => $review->dismissed_at === null ? self::lines($fast, $viewer, $ratings) : [],
            ]);

            $deepStatus = $review->deep_review['status'] ?? null;

            if ($deepStatus === 'done') {
                $added = $own->where('source', PrReviewFinding::SOURCE_DEEP)->where('placement', '!=', PrReviewFinding::PLACEMENT_CAPPED);

                $events[] = self::event($pullRequest, "deep-{$review->id}", 'deep_finished', (string) ($review->pipeline['deep']['finished_at'] ?? $review->updated_at?->toIso8601String()), [
                    'sha' => $review->commit_sha_reviewed,
                    'round' => $index + 1,
                    'added' => $added->count(),
                    'withdrawn' => $own->where('source', PrReviewFinding::SOURCE_FAST)->where('resolution_status', 'withdrawn')->count(),
                    'totalFindings' => $added->count(),
                    'mustFix' => $mustFix($added),
                    'findings' => $review->dismissed_at === null ? self::lines($added, $viewer, $ratings) : [],
                ]);
            }
        }

        $last = $reviews->last();

        if ($row['state'] === 'stale' && $last !== null) {
            // The pushes are not dated; the line follows the last thing the review itself did.
            $lastAt = collect($events)->pluck('at')->max();
            $events[] = self::event($pullRequest, "commits-{$last->id}", 'commits_after_review', Carbon::parse((string) $lastAt)->addSecond()->toIso8601String(), ['sha' => $last->commit_sha_reviewed]);
        }

        if ($row['state'] === 'failed' && $latestTask !== null && $latestTask->status === TaskStatus::Failed) {
            $events[] = self::event($pullRequest, "stopped-{$latestTask->id}", 'review_stopped', (string) (($latestTask->completed_at ?? $latestTask->updated_at)?->toIso8601String()), ['failure' => $row['failure']]);
        }

        if ($row['state'] === 'deep_failed' && $last !== null) {
            $events[] = self::event($pullRequest, "deep-stopped-{$last->id}", 'deep_stopped', (string) $last->updated_at?->toIso8601String(), ['sha' => $last->commit_sha_reviewed, 'failure' => $row['failure']]);
        }

        return $events;
    }

    /**
     * @param  array{number: int, url: string, repo: string}  $pullRequest
     * @param  'review_posted'|'deep_finished'|'commits_after_review'|'review_stopped'|'deep_stopped'  $kind
     * @param  array{sha?: ?string, round?: int, confirmed?: int, isFollowUp?: bool, verdict?: ?string, verdictTone?: 'fail'|'warn'|'ok'|null, summaryHtml?: string, githubUrl?: ?string, totalFindings?: int, mustFix?: int, findings?: list<ReviewFindingLine>, added?: int, withdrawn?: int, failure?: ?array{kind: string, resetsAt: ?string, message: ?string}}  $fields
     * @return ReviewEvent
     */
    private static function event(array $pullRequest, string $key, string $kind, string $at, array $fields): array
    {
        return [
            'key' => "{$pullRequest['number']}-{$key}",
            'kind' => $kind,
            'at' => $at,
            'pullRequest' => $pullRequest,
            'sha' => null,
            'round' => 0,
            'confirmed' => 0,
            'isFollowUp' => false,
            'verdict' => null,
            'verdictTone' => null,
            'summaryHtml' => '',
            'githubUrl' => null,
            'totalFindings' => 0,
            'mustFix' => 0,
            'findings' => [],
            'added' => 0,
            'withdrawn' => 0,
            'failure' => null,
            ...$fields,
        ];
    }

    /**
     * The open findings, the most severe first, each as the one line the conversation shows.
     *
     * @param  Collection<int, PrReviewFinding>  $findings
     * @param  Collection<int, PrReviewRating>  $ratings
     * @return list<ReviewFindingLine>
     */
    private static function lines(Collection $findings, ?User $viewer, Collection $ratings): array
    {
        $open = $findings
            ->filter(fn (PrReviewFinding $finding): bool => $finding->isOpen())
            ->sortBy(fn (PrReviewFinding $finding): array => [$finding->is_question ? 1 : 0, self::SEVERITY_ORDER[$finding->severity] ?? 3, $finding->id]);
        $lines = [];

        foreach ($open as $finding) {
            $lines[] = [
                'id' => $finding->id,
                'severity' => $finding->severity,
                'isQuestion' => $finding->is_question,
                'file' => $finding->file_path,
                'line' => $finding->line_number,
                'body' => self::sentence($finding->body),
                'proof' => in_array($finding->proof_status, ['reproduced', 'traced'], true) ? $finding->proof_status : null,
                'rating' => FindingRatingData::for($finding, $viewer, $ratings),
            ];
        }

        return $lines;
    }

    /**
     * The first sentence of a finding, without its code blocks or its bold lead, in at most 240 characters. Inline
     * code keeps its backticks.
     */
    public static function sentence(string $body): string
    {
        $text = (string) preg_replace('/```.*?```/s', ' ', $body);
        $text = (string) preg_replace('/^\s*\*\*[^*\n]{1,40}\*\*[\s:.\-—]*/u', '', $text);
        $text = trim((string) preg_replace('/\s+/u', ' ', str_replace(['**', '__'], '', $text)));

        if (preg_match('/^(.+?[.!?])(?:\s|$)/u', $text, $first) === 1) {
            $text = $first[1];
        }

        return Str::limit($text, 240);
    }
}
