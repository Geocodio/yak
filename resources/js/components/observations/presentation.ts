import {
    ArrowUpRight, CircleCheck, CircleSlash, CircleX, Copy, Gauge, GitMerge, GitPullRequest, GitPullRequestClosed, History, Hourglass, Inbox, ListChecks, LoaderCircle, Mail, MessageCircleQuestionMark,
    MonitorPlay, Repeat, ShieldX, Shuffle, UserCheck, Workflow, type LucideIcon,
} from 'lucide-react';
import { IconBrandGithub, IconBrandSentry } from '@tabler/icons-react';
import type { ComponentType } from 'react';
import type { ObservationRow, ObservationThreadState } from '@/types/observations';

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

type MarkIcon = ComponentType<{ size?: number; className?: string; 'aria-hidden'?: boolean }>;

/** The icon of a source, and the fill and ink it wears on the timeline when Yak opened a thread. */
export type SourceMark = { icon: MarkIcon; fill: string };

const MAIL: SourceMark = { icon: Mail, fill: 'bg-info text-panel' };
const SOURCE_MARKS: Record<string, SourceMark> = {
    ci: { icon: Workflow, fill: 'bg-info text-panel' },
    previews: { icon: MonitorPlay, fill: 'bg-accent text-accent-ink' },
    sentry: { icon: IconBrandSentry, fill: 'bg-brand-sentry text-brand-sentry-ink' },
    email: MAIL,
};

/** Brand marks stand for Sentry and GitHub Actions; the other sources keep Lucide icons in Yak's own colours. */
export function sourceMark(row: Pick<ObservationRow, 'sourceGroup' | 'ciSystem'>): SourceMark {
    if (row.sourceGroup === 'ci' && row.ciSystem === 'github_actions') {
        return { icon: IconBrandGithub, fill: 'bg-brand-github text-brand-github-ink' };
    }

    return SOURCE_MARKS[row.sourceGroup] ?? { icon: Inbox, fill: 'bg-info text-panel' };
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
