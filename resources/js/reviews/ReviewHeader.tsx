import { Popover } from '@base-ui/react/popover';
import { Badge, IconButton, Spinner, Tooltip, cn, toast } from '@geocodio/console-ui';
import { Link } from '@inertiajs/react';
import { AppWindow, ArrowLeft, Check, CircleMinus, Copy, ExternalLink, FileDiff, GitBranch, GitMerge, GitPullRequest, GitPullRequestClosed, GitPullRequestDraft, CirclePlay, SquareTerminal, UserPlus, X } from 'lucide-react';
import { useState, type ReactNode } from 'react';
import { PersonAvatar } from '@/components/threads/environment/PersonAvatar';
import { REVIEWS_URL } from '@/commandPalette/globalActions';
import { formatAgoLong } from '@/lib/format';
import { ask } from '@/routes/reviews';
import type { PossibleReviewer, ReviewCheck, ReviewedPull } from '@/types/review-page';
import { useQuestions } from './questions/context';
import { useReview } from './ReviewContext';
import type { FollowedRun } from './useFollowedRun';

export type RightTab = 'app' | 'terminal' | 'video' | 'files';

export const RIGHT_TABS: Record<RightTab, { label: string; icon: ReactNode }> = {
    app: { label: 'App', icon: <AppWindow size={14} aria-hidden /> },
    terminal: { label: 'Terminal', icon: <SquareTerminal size={14} aria-hidden /> },
    video: { label: 'Video', icon: <CirclePlay size={14} aria-hidden /> },
    files: { label: 'Files', icon: <FileDiff size={14} aria-hidden /> },
};

const POPUP = 'ui-popup w-[20rem] max-w-[calc(100vw-1.5rem)] max-h-[min(28rem,var(--available-height))] overflow-y-auto rounded-card border border-hair bg-panel p-1.5 text-[13px] shadow-overlay outline-none';
const FACT = 'inline-flex min-w-0 cursor-pointer items-center gap-1.5 rounded-control px-1 -mx-1 py-0.5 text-[12.5px] whitespace-nowrap text-muted hover:bg-panel-2 hover:text-body data-popup-open:bg-panel-2';

function FactMenu({ label, trigger, children, open, onOpenChange, className, testId }: { label: string; trigger: ReactNode; children: ReactNode; open?: boolean; onOpenChange?: (open: boolean) => void; className?: string; testId: string }) {
    return (
        <Popover.Root open={open} onOpenChange={onOpenChange}>
            <Popover.Trigger className={cn(FACT, className)} aria-label={label} data-testid={testId}>{trigger}</Popover.Trigger>
            <Popover.Portal>
                <Popover.Positioner sideOffset={6} align="start" collisionPadding={12} className="z-50">
                    <Popover.Popup className={POPUP} aria-label={label}>{children}</Popover.Popup>
                </Popover.Positioner>
            </Popover.Portal>
        </Popover.Root>
    );
}

const CHECK_ICON: Record<ReviewCheck['state'], ReactNode> = {
    failing: <X size={14} strokeWidth={2.5} role="img" aria-label="Fails" className="shrink-0 text-fail" />,
    running: <Spinner size="sm" className="shrink-0 text-info" />,
    passing: <Check size={14} strokeWidth={2.5} role="img" aria-label="Passes" className="shrink-0 text-ok" />,
    skipped: <CircleMinus size={14} role="img" aria-label="Skipped" className="shrink-0 text-muted" />,
};
const CHECK_ORDER: ReviewCheck['state'][] = ['failing', 'running', 'passing', 'skipped'];

/** The checks in a few words, the worst first. */
export function checksSummary(checks: ReviewCheck[]): { tone: 'fail' | 'info' | 'ok' | 'faint'; label: string } {
    const failing = checks.filter(({ state }) => state === 'failing');
    const running = checks.filter(({ state }) => state === 'running');

    if (failing.length > 0) {
        return { tone: 'fail', label: failing.length === 1 ? `${failing[0].name} fails` : `${failing.length} checks fail` };
    }

    return running.length > 0 ? { tone: 'info', label: 'Checks run' } : checks.length === 0 ? { tone: 'faint', label: 'No checks' } : { tone: 'ok', label: 'Checks pass' };
}

const DOT: Record<ReturnType<typeof checksSummary>['tone'], string> = { fail: 'bg-fail', info: 'bg-info', ok: 'bg-ok', faint: 'bg-faint' };

function Checks({ checks }: { checks: ReviewCheck[] }) {
    const { tone, label } = checksSummary(checks);
    const { ask } = useQuestions();
    const [isOpen, setIsOpen] = useState(false);
    const askWhy = (name: string) => {
        setIsOpen(false);
        // The name comes from the pull request, so it goes as quoted words and never as part of the question.
        ask({ place: 'all', quote: `Check: ${name}` }, 'Why does this check fail?');
    };

    return (
        <FactMenu open={isOpen} onOpenChange={setIsOpen} label={`Checks: ${label}`} testId="review-checks" trigger={<><span aria-hidden className={cn('size-2 shrink-0 rounded-pill', DOT[tone])} /><span className="max-w-48 truncate @max-[18rem]:sr-only">{label}</span></>}>
            {checks.length === 0 && <p className="m-0 px-2 py-1.5 text-muted">No checks ran for this commit.</p>}
            <ul className="m-0 list-none p-0">
                {[...checks].sort((first, next) => CHECK_ORDER.indexOf(first.state) - CHECK_ORDER.indexOf(next.state)).map((check, index) => (
                    <li key={`${check.name}:${index}`} className="flex min-h-8 items-center gap-2.5 rounded-control px-2 py-1">
                        {CHECK_ICON[check.state]}
                        <span className="min-w-0 flex-1 truncate" title={check.name}>{check.name}</span>
                        {check.state === 'failing' && <button type="button" onClick={() => askWhy(check.name)} className="shrink-0 cursor-pointer rounded-control px-1.5 py-0.5 text-[12px] font-medium text-accent-text hover:bg-panel-2">Ask Yak why</button>}
                        {check.url !== null && <a href={check.url} target="_blank" rel="noreferrer" aria-label={`Open ${check.name}`} className="text-muted hover:text-body"><ExternalLink size={13} aria-hidden /></a>}
                    </li>
                ))}
            </ul>
        </FactMenu>
    );
}

const REVIEWER_STATE = { waiting: 'Not reviewed yet', approved: 'Approved', changes_requested: 'Asked for changes', commented: 'Commented', dismissed: 'Review dismissed' } as const;
const REVIEWER_DOT = { waiting: 'bg-faint', approved: 'bg-ok', changes_requested: 'bg-fail', commented: 'bg-info', dismissed: 'bg-faint' } as const;

/** What a possible reviewer did here and what waits for them. */
export function reviewerFacts({ recentCommits, waitingReviews }: PossibleReviewer): { commits: string; waits: string } {
    return { commits: `${recentCommits} of the last 100 commits here`, waits: waitingReviews === 0 ? 'Nothing waits' : `${waitingReviews} ${waitingReviews === 1 ? 'review waits' : 'reviews wait'}` };
}

function People({ pull, reviewers, asking, open, onOpenChange }: { pull: ReviewedPull; reviewers: PossibleReviewer[]; asking: FollowedRun; open: boolean; onOpenChange: (open: boolean) => void }) {
    const { address } = useReview();
    const [asked, setAsked] = useState<string | null>(null);
    const askFor = (login: string) => {
        setAsked(login);
        asking.start(ask(address), { login });
    };
    const known = new Set(pull.reviewers.map(({ person }) => person.login));
    const others = reviewers.filter(({ login }) => !known.has(login));

    return (
        <FactMenu
            label={pull.reviewers.length === 0 ? 'Ask a reviewer' : `Reviewers: ${pull.reviewers.map(({ person }) => person.name).join(', ')}`}
            testId="review-people"
            open={open}
            onOpenChange={onOpenChange}
            trigger={pull.reviewers.length === 0 ? <><UserPlus size={14} aria-hidden /><span className="@max-[24rem]:hidden">Ask a reviewer</span></> : (
                <span className="flex shrink-0 -space-x-1.5">
                    {pull.reviewers.slice(0, 4).map(({ person, state }) => (
                        <span key={person.login} className="relative rounded-pill ring-2 ring-panel">
                            <PersonAvatar name={person.name} avatarUrl={person.avatarUrl} size={20} />
                            <span aria-hidden className={cn('absolute -right-0.5 -bottom-0.5 size-2 rounded-pill ring-2 ring-panel', REVIEWER_DOT[state])} />
                        </span>
                    ))}
                </span>
            )}
        >
            {pull.reviewers.map(({ person, state }) => (
                <div key={person.login} className="flex min-h-9 items-center gap-2.5 px-2 py-1">
                    <PersonAvatar name={person.name} avatarUrl={person.avatarUrl} size={20} />
                    <span className="min-w-0 flex-1 truncate">{person.name}</span>
                    <span className="text-[12px] text-muted">{REVIEWER_STATE[state]}</span>
                </div>
            ))}
            {pull.state === 'open' && others.length > 0 && (
                <>
                    <p className={cn('m-0 px-2 pt-2 pb-1 text-[12px] font-medium text-muted', pull.reviewers.length > 0 && 'mt-1 border-t border-hair')}>Ask a reviewer</p>
                    {others.map((person) => (
                        <button key={person.login} type="button" disabled={asking.isPending} onClick={() => askFor(person.login)} className="flex min-h-10 w-full cursor-pointer items-center gap-2.5 rounded-control px-2 py-1 text-left hover:bg-panel-2 disabled:cursor-default">
                            <PersonAvatar name={person.name} avatarUrl={person.avatarUrl} size={20} />
                            <span className="min-w-0 flex-1">
                                <span className="block truncate">{person.name}</span>
                                <span className="block text-[11.5px] text-muted">{reviewerFacts(person).commits}</span>
                            </span>
                            {asking.isPending && asked === person.login ? <Spinner size="sm" /> : <span className="text-[12px] text-muted">{reviewerFacts(person).waits}</span>}
                        </button>
                    ))}
                </>
            )}
            {pull.reviewers.length === 0 && others.length === 0 && <p className="m-0 px-2 py-1.5 text-muted">Yak knows nobody here to ask yet. Ask somebody on GitHub.</p>}
            {asking.failure !== null && <p role="alert" className="m-0 px-2 py-1.5 text-fail">{asking.failure}</p>}
        </FactMenu>
    );
}

function stateOf({ state, isDraft }: ReviewedPull): { icon: ReactNode; label: string; tone: string } {
    if (state === 'merged') {
        return { icon: <GitMerge size={13} aria-hidden />, label: 'Merged', tone: 'text-merged' };
    }
    if (state === 'closed') {
        return { icon: <GitPullRequestClosed size={13} aria-hidden />, label: 'Closed', tone: 'text-fail' };
    }

    return isDraft ? { icon: <GitPullRequestDraft size={13} aria-hidden />, label: 'Draft', tone: 'text-muted' } : { icon: <GitPullRequest size={13} aria-hidden />, label: 'Open', tone: 'text-ok' };
}

type Props = {
    repositoryName: string;
    reviewers: PossibleReviewer[];
    asking: FollowedRun;
    isAskOpen: boolean;
    onAskOpen: (isOpen: boolean) => void;
    tabs: RightTab[];
    tab: RightTab;
    onTab: (tab: RightTab) => void;
    /** The button that finishes the review, on a screen with room for it. */
    finish: ReactNode;
};

export function ReviewHeader({ repositoryName, reviewers, asking, isAskOpen, onAskOpen, tabs, tab, onTab, finish }: Props) {
    const { pull, isPhone } = useReview();
    const state = stateOf(pull);

    return (
        <header className="flex shrink-0 items-center gap-3 border-b border-hair bg-panel px-4 py-2.5 max-lg:border-b-0 max-lg:px-3" data-testid="review-header">
            <Link href={REVIEWS_URL} aria-label="All reviews" className="grid size-8 shrink-0 place-items-center rounded-control text-muted hover:bg-panel-2 hover:text-body max-lg:size-10">
                <ArrowLeft size={16} aria-hidden />
            </Link>
            <div className="@container min-w-0 flex-1">
                <h1 className="m-0 truncate text-[15.5px] leading-snug font-semibold" title={pull.title} dangerouslySetInnerHTML={{ __html: pull.titleHtml }} />
                <div className="mt-0.5 flex min-w-0 items-center gap-x-3 text-[12.5px] text-muted max-lg:gap-x-2.5">
                    <span className={cn('flex items-center gap-1 font-medium', state.tone)}>{state.icon}{state.label}</span>
                    <a href={pull.url} target="_blank" rel="noreferrer" title="Open on GitHub" className="font-mono text-[12px] whitespace-nowrap hover:text-body hover:underline">{repositoryName} #{pull.number}</a>
                    {pull.isAuthor && <Badge className="shrink-0 whitespace-nowrap @max-[24rem]:hidden">Self-review</Badge>}
                    <span className="flex items-center gap-1.5 whitespace-nowrap @max-[29rem]:hidden">
                        <PersonAvatar name={pull.author.name} avatarUrl={pull.author.avatarUrl} size={18} />
                        {pull.isAuthor ? 'You' : pull.author.name}, {formatAgoLong(pull.createdAt)}
                    </span>
                    {!isPhone && (
                        <FactMenu label={`Branch ${pull.headBranch}`} testId="review-branch" className="shrink font-mono text-[12px] @max-[38rem]:hidden" trigger={<><GitBranch size={13} aria-hidden className="shrink-0" /><span className="max-w-56 truncate">{pull.headBranch}</span></>}>
                            <p className="m-0 px-2 py-1.5 text-muted">
                                <span className="font-mono text-[12px] break-all text-body">{pull.headBranch}</span> goes into <span className="font-mono text-[12px] text-body">{pull.baseBranch}</span>
                            </p>
                            <button type="button" className="flex h-9 w-full cursor-pointer items-center gap-2.5 rounded-control px-2 text-left hover:bg-panel-2" onClick={() => void navigator.clipboard.writeText(pull.headBranch).then(() => toast.success('Branch copied'), () => toast.error('The browser did not allow it.'))}>
                                <Copy size={13} aria-hidden /> Copy the branch
                            </button>
                            <a href={pull.url} target="_blank" rel="noreferrer" className="flex h-9 items-center gap-2.5 rounded-control px-2 hover:bg-panel-2">
                                <ExternalLink size={13} aria-hidden /> Open on GitHub
                            </a>
                        </FactMenu>
                    )}
                    <span className="tnum font-mono text-[12px] whitespace-nowrap @max-[23rem]:hidden"><span className="text-ok">+{pull.additions}</span> <span className="text-fail">-{pull.deletions}</span></span>
                    <Checks checks={pull.checks} />
                    <People pull={pull} reviewers={reviewers} asking={asking} open={isAskOpen} onOpenChange={onAskOpen} />
                </div>
            </div>
            {!isPhone && (
                <>
                    <Tooltip label="Keyboard shortcuts">
                        <IconButton label="Keyboard shortcuts" onClick={() => window.dispatchEvent(new CustomEvent('yak:open-shortcuts'))}>
                            <span className="grid size-5 place-items-center rounded-chip border border-hair font-mono text-[11px]">?</span>
                        </IconButton>
                    </Tooltip>
                    {tabs.length > 1 && (
                        <div role="tablist" aria-label="The change" className="flex shrink-0 gap-0.5 rounded-control bg-panel-2 p-0.5">
                            {tabs.map((key) => (
                                <button key={key} id={`review-tab-${key}`} type="button" role="tab" aria-selected={tab === key} onClick={() => onTab(key)} data-testid={`review-tab-${key}`} className={cn('flex h-7 cursor-pointer items-center gap-1.5 rounded-[6px] px-3 text-[12.5px]', tab === key ? 'bg-panel font-semibold shadow-sm' : 'text-muted hover:text-body')}>
                                    {RIGHT_TABS[key].icon}
                                    {RIGHT_TABS[key].label}
                                    {key === 'files' && <span className="tnum rounded-pill bg-accent-soft px-1.5 text-[11.5px] leading-[18px] font-medium text-accent-text">{pull.fileCount}</span>}
                                </button>
                            ))}
                        </div>
                    )}
                    {finish}
                </>
            )}
        </header>
    );
}

