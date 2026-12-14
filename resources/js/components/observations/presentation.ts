import {
    ArrowUpRight, CircleCheck, CircleSlash, CircleX, Copy, Gauge, GitMerge, GitPullRequest, GitPullRequestClosed, History, Hourglass, Inbox, ListChecks, LoaderCircle, Mail, MessageCircleQuestionMark,
    MonitorPlay, Repeat, ShieldX, Shuffle, TriangleAlert, UserCheck, Workflow, type LucideIcon,
} from 'lucide-react';
import type { ObservationThreadState } from '@/types/observations';

/** Icons by the reason key that the server sends; a reason without one gets the plain "no action" mark. */
const REASON_ICONS: Record<string, LucideIcon> = {
    'opened-a-thread': ArrowUpRight,
    'already-on-it': Repeat,
    'left-to-the-flaky-test-scan': Shuffle,
    'same-cause-as-another-preview': Copy,
    'daily-limit-reached': Gauge,
    'hourly-limit-reached': Gauge,
    'too-many-at-once': Hourglass,
    'already-investigated': ListChecks,
    'already-passing-again': CircleCheck,
    'a-pull-request-already-fixes-it': GitPullRequest,
    'not-a-trusted-run': ShieldX,
    'sender-not-verified': ShieldX,
    'unknown-sender': ShieldX,
    'temporary-error': History,
    'not-sent-to-yak': Mail,
    'automatic-email': Mail,
    'unreadable-email': Mail,
};

export function reasonIcon(reason: string): LucideIcon {
    return REASON_ICONS[reason] ?? CircleSlash;
}

const SOURCE_ICONS: Record<string, LucideIcon> = { ci: Workflow, previews: MonitorPlay, sentry: TriangleAlert, email: Mail };

export function sourceIcon(sourceGroup: string): LucideIcon {
    return SOURCE_ICONS[sourceGroup] ?? Inbox;
}

/** `pill` marks the states that wait for a person or went wrong; the rest stay quiet text. */
export const THREAD_STATES: Record<ObservationThreadState, { label: string; icon: LucideIcon; ink: string; pill?: string }> = {
    answer: { label: 'Waiting for an answer', icon: MessageCircleQuestionMark, ink: 'text-warn', pill: 'bg-warn-soft' },
    approval: { label: 'Waiting for approval', icon: UserCheck, ink: 'text-warn', pill: 'bg-warn-soft' },
    review: { label: 'Ready for review', icon: GitPullRequest, ink: 'text-ok', pill: 'bg-ok-soft' },
    failed: { label: 'Failed', icon: CircleX, ink: 'text-fail', pill: 'bg-fail-soft' },
    working: { label: 'Working', icon: LoaderCircle, ink: 'text-info' },
    ci: { label: 'Waiting for CI', icon: LoaderCircle, ink: 'text-info' },
    merged: { label: 'Merged', icon: GitMerge, ink: 'text-merged' },
    declined: { label: 'Pull request closed', icon: GitPullRequestClosed, ink: 'text-muted' },
    finished: { label: 'No pull request', icon: CircleCheck, ink: 'text-muted' },
    closed: { label: 'Thread closed', icon: CircleSlash, ink: 'text-muted' },
    stopped: { label: 'Stopped', icon: CircleSlash, ink: 'text-muted' },
};
