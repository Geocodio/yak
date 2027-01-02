<?php

namespace App\Mcp;

use App\Mcp\Tools\AddRepository;
use App\Mcp\Tools\AddToProject;
use App\Mcp\Tools\AnswerDecision;
use App\Mcp\Tools\AnswerQuestion;
use App\Mcp\Tools\ApprovePlan;
use App\Mcp\Tools\AskReviewQuestions;
use App\Mcp\Tools\AssignThreadOwner;
use App\Mcp\Tools\AutomationInventory;
use App\Mcp\Tools\AutomationRuns;
use App\Mcp\Tools\CloseThread;
use App\Mcp\Tools\CreateThread;
use App\Mcp\Tools\DescribeHeldStep;
use App\Mcp\Tools\FindThreads;
use App\Mcp\Tools\FinishRun;
use App\Mcp\Tools\FixCi;
use App\Mcp\Tools\InterruptThread;
use App\Mcp\Tools\LinkLinearIssue;
use App\Mcp\Tools\ListAutomations;
use App\Mcp\Tools\ListDecisions;
use App\Mcp\Tools\ListThreads;
use App\Mcp\Tools\MarkReviewItem;
use App\Mcp\Tools\MergePullRequest;
use App\Mcp\Tools\OfferChoice;
use App\Mcp\Tools\ProposeAutomation;
use App\Mcp\Tools\ProposePlan;
use App\Mcp\Tools\QueueReviewReply;
use App\Mcp\Tools\RaiseDecision;
use App\Mcp\Tools\ReadThread;
use App\Mcp\Tools\RecordReading;
use App\Mcp\Tools\ReportJointTest;
use App\Mcp\Tools\ReportNoteOutcome;
use App\Mcp\Tools\RequestAccess;
use App\Mcp\Tools\RequestDetails;
use App\Mcp\Tools\RequestFollowUpReview;
use App\Mcp\Tools\RequestGitHubLink;
use App\Mcp\Tools\RequestPreview;
use App\Mcp\Tools\RequestRefresh;
use App\Mcp\Tools\RequestReview;
use App\Mcp\Tools\RequestWalkthrough;
use App\Mcp\Tools\ReviewItems;
use App\Mcp\Tools\RunAutomation;
use App\Mcp\Tools\ScheduleFollowUp;
use App\Mcp\Tools\SendApiRequest;
use App\Mcp\Tools\SendMessage;
use App\Mcp\Tools\SetChecklist;
use App\Mcp\Tools\SetMergeOrder;
use App\Mcp\Tools\SetRemainingWork;
use App\Mcp\Tools\SpawnThread;
use App\Mcp\Tools\StartThread;
use App\Mcp\Tools\SuggestChange;
use App\Mcp\Tools\ThreadPullRequest;
use App\Mcp\Tools\ThreadStatus;
use App\Mcp\Tools\UpdateReviewQuestions;
use App\Mcp\Tools\UpdateSteps;
use App\Mcp\Tools\WaitForThread;
use App\Mcp\Tools\YakTool;
use App\Models\Thread;
use App\Services\Threads\PublicRepos\PublicRepoToolRouter;

/**
 * The list of Yak tool classes, the one place a thread's runner and the local endpoint both read.
 */
class YakToolCatalog
{
    /**
     * The order is the order of the hidden list a runner gets.
     *
     * @var list<class-string<YakTool>>
     */
    private const array TOOLS = [
        SpawnThread::class, ProposePlan::class, SetChecklist::class, SetRemainingWork::class, ReportJointTest::class, FinishRun::class, RequestDetails::class, DescribeHeldStep::class,
        AddRepository::class, FindThreads::class, ProposeAutomation::class, ReadThread::class,
        SendMessage::class, ListThreads::class, SetMergeOrder::class, RequestRefresh::class, RaiseDecision::class,
        ReportNoteOutcome::class, UpdateSteps::class, RequestWalkthrough::class, OfferChoice::class,
        ThreadStatus::class, ThreadPullRequest::class, ListDecisions::class,
        AnswerQuestion::class, ApprovePlan::class, InterruptThread::class, CloseThread::class, AnswerDecision::class, RequestAccess::class,
        RequestReview::class, FixCi::class, RequestPreview::class,
        ListAutomations::class, AutomationRuns::class, RunAutomation::class, WaitForThread::class,
        SendApiRequest::class, LinkLinearIssue::class, RequestGitHubLink::class, MergePullRequest::class,
        StartThread::class, ScheduleFollowUp::class, RecordReading::class, SuggestChange::class, AutomationInventory::class, CreateThread::class,
        AddToProject::class, AssignThreadOwner::class,
    ];

    /**
     * The tools of the address turn.
     *
     * @var list<class-string<YakTool>>
     */
    private const array REVIEW_TOOLS = [
        ReviewItems::class, MarkReviewItem::class, QueueReviewReply::class, AskReviewQuestions::class, UpdateReviewQuestions::class, RequestFollowUpReview::class,
    ];

    /** @var list<class-string<YakTool>>|null */
    private static ?array $fake = null;

    /**
     * Replaces the list; for tests. `fake(null)` restores it.
     *
     * @param  list<class-string<YakTool>>|null  $tools
     */
    public static function fake(?array $tools): void
    {
        self::$fake = $tools;
    }

    /**
     * @return list<class-string<YakTool>>
     */
    public static function all(): array
    {
        return self::$fake ?? [...self::TOOLS, ...self::REVIEW_TOOLS];
    }

    public static function find(string $name): ?YakTool
    {
        foreach (self::all() as $class) {
            $tool = app($class);

            if ($tool->name() === $name) {
                return $tool;
            }
        }

        return null;
    }

    /**
     * @return list<array{name: string, description: string, inputSchema: array<string, mixed>, alwaysLoad: bool}>
     */
    public static function forThread(Thread $thread): array
    {
        $listing = [];

        foreach (self::all() as $class) {
            $tool = app($class);

            if (self::isHidden($tool, $thread)) {
                continue;
            }

            $definition = $tool->toArray();
            $listing[] = [
                'name' => $definition['name'],
                'description' => $definition['description'] ?? '',
                'inputSchema' => $definition['inputSchema'] ?? [],
                'alwaysLoad' => $tool->loadedAtStart(),
            ];
        }

        return $listing;
    }

    /**
     * The names of the tools that the runner of this thread does not get, in catalog order.
     *
     * @return list<string>
     */
    public static function hiddenFor(Thread $thread): array
    {
        $hidden = [];

        foreach (self::all() as $class) {
            $tool = app($class);

            if (self::isHidden($tool, $thread)) {
                $hidden[] = $tool->name();
            }
        }

        return $hidden;
    }

    private static function isHidden(YakTool $tool, Thread $thread): bool
    {
        return $tool->hiddenIn($thread) || ($thread->hasPublicRepoLimits() && in_array($tool->name(), PublicRepoToolRouter::HIDDEN_TOOLS, true));
    }
}
