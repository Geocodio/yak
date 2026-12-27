<?php

namespace App\Enums;

/**
 * Which kind of agent invocation a task_runs row records. A single task
 * can have several: an initial run, a CI retry, a clarification reply.
 * Follow-ups are their own task rows, so a follow-up run is the initial
 * run of that child task, recorded as FollowUp.
 */
enum TaskRunKind: string
{
    case Initial = 'initial';
    case Retry = 'retry';
    case FollowUp = 'follow_up';
    case Clarification = 'clarification';
    case Research = 'research';
    case Review = 'review';
    case Setup = 'setup';
    case RepositoryEvent = 'repository_event';
    /** Claude's own reply after a background agent or workflow finished; nobody sent a prompt. */
    case AgentFollowUp = 'agent_follow_up';
    /** The second, deep pass of a pull request review: a lead agent and its specialists. */
    case ReviewDeep = 'review_deep';
    /** One question in a person's private conversation with Yak. It has no task and no thread, and holds no text of the question. */
    case Ask = 'ask';
}
