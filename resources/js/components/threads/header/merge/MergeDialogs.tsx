import { AlertDialog } from '@base-ui/react/alert-dialog';
import { Dialog } from '@base-ui/react/dialog';
import { cn } from '@geocodio/console-ui';
import { usePage } from '@inertiajs/react';
import { IconBrandGithub } from '@tabler/icons-react';
import { ArrowRight, Check, CircleX, FileEdit, GitBranch, GitMerge, ListOrdered, Lock, RefreshCw, ShieldOff, Sparkles, TriangleAlert, UserPlus, Users, X, ExternalLink, ShieldAlert } from 'lucide-react';
import { useState, type FormEvent, type ReactNode } from 'react';
import { Fold } from '@/components/Fold';
import { YakMarkFace } from '@/components/brand/YakMark';
import { PersonAvatar } from '@/components/threads/environment/PersonAvatar';
import type { SharedProps } from '@/types/shared';
import type { MergeBlocker, PullRequestRow } from '@/types/thread-pull-requests';
import type { PullRequestFlow } from './PullRequestFlow';
import { blockerProgress, defaultMethod, earlierOpen, holdReason, methodLabel } from './mergeFlow';
import { ActionButton, ActionLink, Chip, Spinner } from './ui';

type ShellProps = { title: string; onClose: () => void; width?: string; isAlert?: boolean; testId: string; children: ReactNode };

/** The modal frame of the boards: 12 pixel corners, a hairline, the overlay shadow. Focus, Escape and the backdrop come from Base UI. */
function Shell({ title, onClose, width = 'w-[34rem]', isAlert = false, testId, children }: ShellProps) {
    const Parts = isAlert ? AlertDialog : Dialog;

    return (
        <Parts.Root open onOpenChange={(open) => !open && onClose()}>
            <Parts.Portal>
                <Parts.Backdrop className="ui-backdrop fixed inset-0 z-50 bg-black/30" />
                <Parts.Popup aria-label={title} data-testid={testId} className={cn('ui-popup fixed top-1/2 left-1/2 z-50 max-w-[calc(100vw-1.5rem)] -translate-x-1/2 -translate-y-1/2 overflow-hidden rounded-[12px] border border-hair-strong bg-panel shadow-overlay outline-none', width)}>
                    {children}
                </Parts.Popup>
            </Parts.Portal>
        </Parts.Root>
    );
}

function Tile({ tone, className, children }: { tone: string; className?: string; children: ReactNode }) {
    return <span className={cn('flex size-9 shrink-0 items-center justify-center rounded-[10px]', tone, className)}>{children}</span>;
}

function Header({ tone, icon, title, subtitle, onClose }: { tone: string; icon: ReactNode; title: string; subtitle: ReactNode; onClose: () => void }) {
    return (
        <div className="flex items-start gap-3 px-5 pt-[18px] pb-3.5">
            <Tile tone={tone}>{icon}</Tile>
            <div className="min-w-0">
                <div className="text-[15px] leading-[1.3] font-semibold text-body">{title}</div>
                <div className="mt-0.5 text-[11.5px] text-muted">{subtitle}</div>
            </div>
            <ActionButton variant="ghost" size="sm" aria-label="Close" onClick={onClose} className="ml-auto">
                <X size={14} aria-hidden />
            </ActionButton>
        </div>
    );
}

function Footer({ children, className }: { children: ReactNode; className?: string }) {
    return <div className={cn('flex items-center justify-end gap-2 border-t border-hair bg-sidebar px-5 py-3', className)}>{children}</div>;
}

const KIND_LOOK: Record<MergeBlocker['kind'], { icon: typeof CircleX; tone: string }> = {
    failing_check: { icon: CircleX, tone: 'bg-fail-soft text-fail' },
    conflicts: { icon: GitMerge, tone: 'bg-fail-soft text-fail' },
    behind: { icon: GitBranch, tone: 'bg-info-soft text-info' },
    missing_approval: { icon: Users, tone: 'bg-brand-soft text-brand' },
    draft: { icon: FileEdit, tone: 'bg-panel-2 text-muted' },
    other: { icon: TriangleAlert, tone: 'bg-warn-soft text-warn' },
};

const CLEARED_LABEL: Partial<Record<MergeBlocker['kind'], string>> = {
    failing_check: 'Required checks passed',
    conflicts: 'Conflicts resolved',
    behind: 'Branch is up to date',
    missing_approval: 'Approved',
    draft: 'Ready for review',
};

/** The people of this install who can be asked for a review: a search box over a list to tick. Those already asked are marked and not offered. */
export function ReviewerList({ people, requested, picked, search, onSearch, onToggle, canRemove = false, hasSearch = true }: { /** Those already asked can be unticked; they are then in `picked`. */ canRemove?: boolean; hasSearch?: boolean; people: { login: string; name: string; avatarUrl: string | null }[]; requested: string[]; picked: string[]; search: string; onSearch: (value: string) => void; onToggle: (login: string) => void }) {
    const needle = search.trim().toLowerCase();
    const shown = people.filter((person) => needle === '' || person.name.toLowerCase().includes(needle) || person.login.toLowerCase().includes(needle));

    return (
        <div className="flex flex-col gap-1.5">
            {hasSearch && <input value={search} onChange={(event) => onSearch(event.target.value)} placeholder="Search people" aria-label="Search people to ask for a review" autoFocus data-testid="review-search" className="h-7 min-w-0 rounded-[6px] border border-hair-strong bg-panel px-2 text-[12px] text-body outline-none placeholder:text-faint focus:border-brand" />}
            <ul className="m-0 flex max-h-36 list-none flex-col overflow-y-auto p-0" data-testid="review-people">
                {shown.map((person) => {
                    const isRequested = requested.some((login) => login.toLowerCase() === person.login.toLowerCase());
                    const isLocked = isRequested && !canRemove;

                    return (
                        <li key={person.login}>
                            <label className={cn('flex h-7 items-center gap-2 rounded-[6px] px-1.5 text-[12px] hover:bg-panel-2', canRemove && 'h-8 text-[13px] max-sm:h-11', isLocked ? 'cursor-default text-muted' : 'cursor-pointer text-body')}>
                                <input type="checkbox" checked={isLocked || picked.includes(person.login)} disabled={isLocked} onChange={() => onToggle(person.login)} data-testid={`review-person-${person.login}`} />
                                <PersonAvatar name={person.name} avatarUrl={person.avatarUrl} size={18} />
                                <span className="min-w-0 flex-1 truncate">{person.name}</span>
                                <span className="font-mono text-[11px] text-muted">{isLocked ? 'Asked' : person.login}</span>
                            </label>
                        </li>
                    );
                })}
                {shown.length === 0 && <li className="px-1.5 py-1 text-[12px] text-muted">Nobody matches</li>}
            </ul>
        </div>
    );
}

type CardProps = { flow: PullRequestFlow; row: PullRequestRow; blocker: MergeBlocker; isCleared: boolean; isRunning: boolean };

/** One thing in the way: an icon tile, what and why, and the fix with a hover line about what it does. */
function BlockerCard({ flow, row, blocker, isCleared, isRunning }: CardProps) {
    const [isPicking, setIsPicking] = useState(false);
    const [reviewers, setReviewers] = useState('');
    const [picked, setPicked] = useState<string[]>([]);
    const [search, setSearch] = useState('');
    const people = (flow.data?.reviewerOptions ?? []).filter((person) => person.login.toLowerCase() !== row.authorLogin?.toLowerCase());
    const look = KIND_LOOK[blocker.kind];
    const Icon = isCleared ? Check : look.icon;
    const hintId = `fix-hint-${row.rowId}-${blocker.kind}`;
    const isRequestingReview = blocker.fix === 'request_review' && flow.isChanging(row, 'request-review');
    const requested = row.approval.requestedReviewers;
    const sendReview = (event: FormEvent) => {
        event.preventDefault();
        const logins = people.length > 0 ? picked : reviewers.split(/[\s,]+/).map((login) => login.replace(/^@/, '')).filter(Boolean);

        if (logins.length > 0) {
            flow.change(row, 'request-review', { reviewers: logins });
            setIsPicking(false);
            setReviewers('');
            setPicked([]);
            setSearch('');
        }
    };

    const fix = ((): { button: ReactNode; hint: string } | null => {
        if (isCleared) {
            return null;
        }

        if (blocker.fix === null) {
            return blocker.kind === 'other'
                ? { hint: 'Asks GitHub for the merge again.', button: <ActionButton size="sm" aria-describedby={hintId} onClick={(event) => flow.startMerge(row, { method: flow.dialog?.method ?? defaultMethod(row), keepsOpen: flow.dialog?.keepsOpen, trigger: event.currentTarget })} data-testid="blocker-try-again"><RefreshCw size={13} aria-hidden />Try again</ActionButton> }
                : null;
        }

        if (isRunning) {
            const label = blocker.fix === 'ask_yak' ? 'Yak is fixing it' : blocker.fix === 'update_branch' ? 'Updating' : 'Requesting';

            return {
                hint: '',
                button: (
                    <span className="inline-flex items-center gap-1.5 pr-1 text-[12px] font-medium text-info" data-testid={`blocker-running-${blocker.kind}`}>
                        <Spinner />
                        {label}
                    </span>
                ),
            };
        }

        if (blocker.fix === 'ask_yak') {
            return { hint: `Yak starts a fix in this thread and pushes to #${row.number}. This closes; come back once it lands.`, button: <ActionButton variant="accent" size="sm" aria-describedby={hintId} onClick={() => flow.askToFix(row)} data-testid="fix-ask-yak"><Sparkles size={13} aria-hidden />Ask Yak to fix</ActionButton> };
        }

        if (blocker.fix === 'update_branch') {
            return { hint: `GitHub merges the base branch into ${row.branch ?? 'the branch'}. This list updates when it lands.`, button: <ActionButton variant="info" size="sm" aria-describedby={hintId} onClick={() => flow.change(row, 'update-branch')} data-testid="fix-update-branch"><RefreshCw size={13} aria-hidden />Update branch</ActionButton> };
        }

        return { hint: 'Pick someone. GitHub asks them for a review.', button: <ActionButton variant="brand" size="sm" aria-describedby={hintId} aria-expanded={isPicking} onClick={() => setIsPicking((open) => !open)} data-testid="fix-request-review"><UserPlus size={13} aria-hidden />Request review</ActionButton> };
    })();

    const detail = isCleared ? null : blocker.fix === 'request_review' && requested.length > 0 ? `${blocker.detail} · asked ${requested.join(', ')}` : blocker.detail;

    return (
        <div
            data-testid={`blocker-${blocker.kind}`}
            data-cleared={isCleared}
            className={cn('group grid grid-cols-[32px_minmax(0,1fr)_auto] items-center gap-x-3 gap-y-2 rounded-[10px] border border-hair px-3 py-[11px] transition-colors duration-150 motion-reduce:transition-none', isCleared ? 'bg-sidebar' : 'bg-panel hover:border-accent/35 hover:bg-accent/[0.04] focus-within:border-accent/35')}
        >
            <span className={cn('flex size-8 items-center justify-center rounded-[8px]', isCleared ? 'bg-ok-soft text-ok' : look.tone)}>
                <Icon size={16} strokeWidth={2.2} aria-hidden />
            </span>
            <div className="min-w-0">
                <div className={cn('flex min-w-0 items-center gap-1.5 text-[13px] font-medium', isCleared ? 'text-muted' : 'text-body')}>
                    <span className="truncate">{isCleared ? (CLEARED_LABEL[blocker.kind] ?? blocker.label) : blocker.label}</span>
                    {blocker.kind === 'failing_check' && !isCleared && <Chip tone="fail">Required</Chip>}
                </div>
                {detail !== null && detail !== '' && <div className="mt-px truncate text-[11.5px] text-muted">{detail}</div>}
            </div>
            {isCleared ? <Chip tone="ok">Cleared</Chip> : isRequestingReview ? <span className="inline-flex items-center gap-1.5 pr-1 text-[12px] font-medium text-info"><Spinner />Requesting</span> : fix?.button}
            <Fold isOpen={isPicking && !isCleared} className="col-span-2 col-start-2">
                    <form onSubmit={sendReview} className="flex flex-col gap-2" data-testid="review-picker">
                        {people.length > 0 ? (
                            <ReviewerList people={people} requested={requested} picked={picked} search={search} onSearch={setSearch} onToggle={(login) => setPicked((current) => (current.includes(login) ? current.filter((item) => item !== login) : [...current, login]))} />
                        ) : (
                            <input
                                value={reviewers}
                                onChange={(event) => setReviewers(event.target.value)}
                                placeholder="GitHub username"
                                aria-label="GitHub username to ask for a review"
                                autoFocus
                                data-testid="review-reviewers"
                                className="h-7 min-w-0 rounded-[6px] border border-hair-strong bg-panel px-2 text-[12px] text-body outline-none placeholder:text-faint focus:border-brand"
                            />
                        )}
                        <ActionButton type="submit" variant="brand" size="sm" className="self-end" disabled={people.length > 0 && picked.length === 0} data-testid="review-send">Send</ActionButton>
                    </form>
            </Fold>
            {fix !== null && fix.hint !== '' && !isPicking && (
                <div id={hintId} className="col-span-2 col-start-2 hidden items-center gap-1.5 text-[11.5px] text-muted group-focus-within:flex group-hover:flex" data-testid="fix-hint">
                    <ArrowRight size={12} aria-hidden className="shrink-0" />
                    {fix.hint}
                </div>
            )}
        </div>
    );
}

function Meter({ states }: { states: ('on' | 'run' | 'off')[] }) {
    return (
        <div className="flex gap-[3px]" aria-hidden data-testid="blocker-meter">
            {states.map((state, index) => (
                <span key={index} data-state={state} className={cn('h-1 flex-1 rounded-[2px]', state === 'on' ? 'bg-ok' : state === 'run' ? 'bg-info/45 motion-safe:animate-pulse' : 'bg-panel-2')} />
            ))}
        </div>
    );
}

const rowSubtitle = (row: PullRequestRow) => (
    <>
        {row.title} <span className="font-mono">· {row.repo}</span>
    </>
);

function GitHubLink({ href, label = 'GitHub' }: { href: string; label?: string }) {
    return (
        <ActionLink variant="ghost" size="sm" href={href} target="_blank" rel="noreferrer" className="mr-auto">
            <ExternalLink size={12} aria-hidden />
            {label}
        </ActionLink>
    );
}

function BlockedDialog({ flow, row, isBypass }: { flow: PullRequestFlow; row: PullRequestRow; isBypass: boolean }) {
    const dialog = flow.dialog!;
    const blockers = dialog.result?.blockers ?? [];
    const progress = blockerProgress(blockers, row, dialog.seen);
    const method = dialog.method ?? defaultMethod(row);
    const keepsOpen = dialog.keepsOpen;
    const staysOpen = flow.data !== null && (holdReason(flow.data, [row.rowId]) !== null || (keepsOpen ?? flow.data.afterMerge.remainingWork !== null));
    const isRunning = (blocker: MergeBlocker) => (blocker.fix === 'ask_yak' && flow.isAsked(row)) || (blocker.fix === 'update_branch' && flow.isChanging(row, 'update-branch')) || (blocker.fix === 'request_review' && flow.isChanging(row, 'request-review'));
    const states = blockers.map((blocker, index) => (progress.cleared[index] ? 'on' : isRunning(blocker) ? 'run' : 'off') as 'on' | 'run' | 'off');
    const title = isBypass ? `Bypass and merge #${row.number}?` : `#${row.number} can't merge yet`;

    return (
        <Shell title={title} onClose={flow.closeDialog} testId={isBypass ? 'merge-dialog-bypass' : 'merge-dialog-blocked'}>
            <Header
                tone="bg-fail-soft text-fail"
                icon={isBypass ? <ShieldOff size={18} strokeWidth={2.2} aria-hidden /> : <GitMerge size={18} strokeWidth={2.2} aria-hidden />}
                title={title}
                subtitle={rowSubtitle(row)}
                onClose={flow.closeDialog}
            />
            {!isBypass && (
                <div className="flex flex-col gap-[7px] px-5 pb-3.5">
                    <div className="flex justify-between text-[11.5px] text-muted">
                        <span className="tnum" data-testid="blocker-count">
                            <strong className="font-semibold text-body">{progress.clearedCount} of {progress.total}</strong> cleared
                        </span>
                        <span>Merge unlocks when all are clear</span>
                    </div>
                    <Meter states={states} />
                </div>
            )}
            <div className="flex flex-col gap-2 px-5 pb-[18px]">
                {blockers.map((blocker, index) => (
                    <BlockerCard key={`${blocker.kind}-${index}`} flow={flow} row={row} blocker={blocker} isCleared={progress.cleared[index]} isRunning={isRunning(blocker)} />
                ))}
                {isBypass && (
                    <div className="mt-1 flex items-start gap-3 rounded-[10px] bg-fail-soft px-3.5 py-3" data-testid="bypass-panel">
                        <ShieldAlert size={16} strokeWidth={2.2} aria-hidden className="mt-0.5 shrink-0 text-fail" />
                        <div className="text-[12.5px] leading-normal">
                            <div className="font-semibold text-body">You can skip these rules</div>
                            <div className="text-muted">
                                You&apos;re {/^[aeiou]/i.test(dialog.result?.bypassRole ?? '') ? 'an' : 'a'} {dialog.result?.bypassRole ?? 'admin'} on <span className="font-mono">{row.repo}</span>. GitHub records the bypass under your name.
                            </div>
                        </div>
                    </div>
                )}
                <div className="text-[11.5px] text-muted" data-testid="after-merge">The thread {staysOpen ? 'stays open' : 'closes'} after the merge.</div>
            </div>
            <Footer>
                <GitHubLink href={row.url} />
                <ActionButton onClick={flow.closeDialog}>{isBypass ? 'Cancel' : 'Close'}</ActionButton>
                {isBypass ? (
                    <ActionButton variant="danger" onClick={(event) => flow.startMerge(row, { method, keepsOpen, bypass: true, trigger: event.currentTarget })} data-testid="bypass-and-merge">
                        <ShieldOff size={13} strokeWidth={2.2} aria-hidden />
                        Bypass and merge
                    </ActionButton>
                ) : (
                    <>
                        {dialog.result?.canMergeAnyway === true && (
                            <ActionButton onClick={(event) => flow.startMerge(row, { method, keepsOpen, force: true, trigger: event.currentTarget })} data-testid="merge-anyway">
                                Merge anyway
                            </ActionButton>
                        )}
                    <ActionButton variant="go" disabled={!progress.isAllCleared} onClick={(event) => flow.startMerge(row, { method, keepsOpen, trigger: event.currentTarget })} data-testid="merge-when-clear">
                        {progress.isAllCleared ? <GitMerge size={13} strokeWidth={2.4} aria-hidden /> : <Lock size={13} strokeWidth={2.4} aria-hidden />}
                        {methodLabel(row, method)}
                    </ActionButton>
                    </>
                )}
            </Footer>
        </Shell>
    );
}

function HeadMovedDialog({ flow, row }: { flow: PullRequestFlow; row: PullRequestRow }) {
    const sha = flow.dialog?.result?.headSha;

    return (
        <Shell title={`A new commit landed on #${row.number}`} onClose={flow.closeDialog} width="w-[26rem]" isAlert testId="merge-dialog-head-moved">
            <div className="flex items-start gap-3 px-[18px] pt-4 pb-3.5">
                <Tile tone="bg-warn-soft text-warn" className="size-[30px] rounded-[8px]">
                    <GitBranch size={15} strokeWidth={2.2} aria-hidden />
                </Tile>
                <div>
                    <div className="text-[13px] font-semibold text-body">A new commit landed on #{row.number}</div>
                    <div className="mt-0.5 text-[12px] leading-normal text-muted">Yak merges only what you saw. Look at it first.</div>
                </div>
            </div>
            <Footer className="px-[18px] py-2.5">
                <ActionButton size="sm" onClick={flow.closeDialog}>Close</ActionButton>
                <ActionLink variant="primary" size="sm" href={sha ? `${row.url}/commits/${sha}` : `${row.url}/commits`} target="_blank" rel="noreferrer" onClick={flow.closeDialog} data-testid="show-commit">Show the commit</ActionLink>
            </Footer>
        </Shell>
    );
}

function RefusedDialog({ flow, row }: { flow: PullRequestFlow; row: PullRequestRow }) {
    const reason = flow.dialog?.result?.reason;

    return (
        <Shell title="GitHub refused the merge" onClose={flow.closeDialog} width="w-[26rem]" isAlert testId="merge-dialog-refused">
            <div className="flex items-start gap-3 px-[18px] pt-4 pb-3.5">
                <Tile tone="bg-fail-soft text-fail" className="size-[30px] rounded-[8px]">
                    <X size={15} strokeWidth={2.4} aria-hidden />
                </Tile>
                <div className="min-w-0">
                    <div className="text-[13px] font-semibold text-body">GitHub refused the merge</div>
                    <div className="mt-0.5 text-[12px] leading-normal text-muted" data-testid="refused-reason">{reason ?? 'GitHub gave no reason.'}</div>
                </div>
            </div>
            <Footer className="px-[18px] py-2.5">
                <ActionLink variant="ghost" size="sm" href={row.url} target="_blank" rel="noreferrer" className="mr-auto">Open on GitHub</ActionLink>
                <ActionButton size="sm" onClick={flow.closeDialog}>Close</ActionButton>
            </Footer>
        </Shell>
    );
}

function NoTokenDialog({ flow, row }: { flow: PullRequestFlow; row: PullRequestRow | null }) {
    const { isDesktopSession } = usePage<SharedProps>().props;
    const points = ['GitHub shows you as the one who merged', 'Your branch rules and bypass rights apply', 'Used only when you click Merge or Draft'];

    return (
        <Shell title="Merge as yourself" onClose={flow.closeDialog} width="w-[26rem]" testId="merge-dialog-no-token">
            <div className="flex items-center justify-center gap-2.5 px-5 pt-[26px] pb-2">
                <Tile tone="bg-accent-soft text-accent-text" className="size-11 rounded-[12px]">
                    <YakMarkFace className="size-7" />
                </Tile>
                <span aria-hidden className="w-[34px] border-t-2 border-dotted border-hair-strong" />
                <Tile tone="bg-[light-dark(#1f2328,#f0f2f4)] text-[light-dark(#ffffff,#1f2328)]" className="size-11 rounded-[12px]">
                    <IconBrandGithub size={22} stroke={2} aria-hidden />
                </Tile>
            </div>
            <div className="px-5 pt-2 pb-1 text-center">
                <div className="text-[15px] font-semibold text-body">Merge as yourself</div>
                <div className="mt-0.5 text-[12.5px] text-muted">{isDesktopSession ? 'The Yak app cannot connect accounts. Open Yak in your browser, connect GitHub there, and come back to merge.' : `Connect GitHub once.${row?.number != null ? ` Then #${row.number} merges.` : ''}`}</div>
            </div>
            <ul className="m-0 mx-5 mt-3 mb-[18px] flex list-none flex-col gap-2 rounded-[10px] bg-sidebar px-3.5 py-3 text-[12.5px] text-body">
                {points.map((point) => (
                    <li key={point} className="flex items-center gap-[9px]">
                        <Check size={14} strokeWidth={2.6} aria-hidden className="shrink-0 text-ok" />
                        {point}
                    </li>
                ))}
            </ul>
            <Footer>
                <ActionButton variant="ghost" className={isDesktopSession ? undefined : 'mr-auto'} onClick={flow.closeDialog}>{isDesktopSession ? 'Close' : 'Cancel'}</ActionButton>
                {!isDesktopSession && (
                    <ActionButton variant="github" onClick={() => flow.continueWithGitHub(row, flow.dialog?.method ?? null)} data-testid="continue-with-github">
                        <IconBrandGithub size={13} stroke={2.2} aria-hidden />
                        Continue with GitHub
                    </ActionButton>
                )}
            </Footer>
        </Shell>
    );
}

function OutOfOrderDialog({ flow, row }: { flow: PullRequestFlow; row: PullRequestRow }) {
    const rows = flow.data?.pullRequests ?? [];
    const earlier = earlierOpen(rows, row.rowId);
    const method = flow.dialog?.method ?? defaultMethod(row);
    const keepsOpen = flow.dialog?.keepsOpen;
    const inOrder = [...earlier, row];
    const numbers = earlier.map((candidate) => `#${candidate.number}`).join(' and ');

    return (
        <Shell title={`Merge #${row.number} before ${numbers}?`} onClose={flow.closeDialog} testId="merge-dialog-out-of-order">
            <Header
                tone="bg-warn-soft text-warn"
                icon={<ListOrdered size={18} strokeWidth={2.2} aria-hidden />}
                title={`Merge #${row.number} before ${numbers}?`}
                subtitle={`The plan merges ${[...earlier, row].map((candidate) => candidate.repo).join(', then ')}.`}
                onClose={flow.closeDialog}
            />
            <div className="flex flex-col gap-2 px-5 pb-[18px]">
                <div className="flex flex-col overflow-hidden rounded-[10px] border border-hair">
                    {earlier.map((candidate, index) => (
                        <div key={candidate.rowId} className="flex items-center gap-2.5 border-b border-hair px-3 py-2.5">
                            <span className="tnum flex size-5 items-center justify-center rounded-full bg-ok-soft text-[11px] font-semibold text-ok">{index + 1}</span>
                            <div className="min-w-0 flex-1">
                                <div className="truncate text-[12.5px]"><span className="font-mono text-muted">#{candidate.number}</span> {candidate.title}</div>
                                <div className="text-[11.5px] text-muted"><span className="font-mono">{candidate.repo}</span> · {candidate.merge.isMergeable ? 'ready to merge' : 'not ready yet'}</div>
                            </div>
                        </div>
                    ))}
                    <div className="flex items-center gap-2.5 bg-warn-soft px-3 py-2.5">
                        <span className="tnum flex size-5 items-center justify-center rounded-full bg-panel text-[11px] font-semibold text-warn">{earlier.length + 1}</span>
                        <div className="min-w-0 flex-1">
                            <div className="truncate text-[12.5px]"><span className="font-mono text-muted">#{row.number}</span> {row.title}</div>
                            <div className="text-[11.5px] text-muted"><span className="font-mono">{row.repo}</span> · the one you picked</div>
                        </div>
                        <Chip tone="warn">Out of order</Chip>
                    </div>
                </div>
                <div className="text-[12.5px] leading-normal text-muted">Merged first, #{row.number} can point main at code that isn&apos;t there yet.</div>
            </div>
            <Footer>
                <ActionButton variant="ghost" className="mr-auto" onClick={flow.closeDialog}>Cancel</ActionButton>
                <ActionButton onClick={(event) => flow.startMerge(row, { method, keepsOpen, trigger: event.currentTarget })} data-testid="merge-anyway">Merge #{row.number} anyway</ActionButton>
                <ActionButton variant="go" onClick={(event) => flow.startMerge(inOrder[0], { method, keepsOpen, trigger: event.currentTarget, chain: inOrder.slice(1).map((candidate) => candidate.rowId) })} data-testid="merge-in-order">
                    Merge {earlier.map((candidate) => `#${candidate.number}`).join(', ')}, then #{row.number}
                </ActionButton>
            </Footer>
        </Shell>
    );
}

/** Every dialog of a merge. At most one is open; it says what happened and what can be done about it. */
export function MergeDialogs({ flow }: { flow: PullRequestFlow }) {
    const dialog = flow.dialog;

    if (dialog === null || dialog.kind === null) {
        return null;
    }

    const row = flow.data?.pullRequests.find((candidate) => candidate.rowId === dialog.rowId) ?? null;

    if (dialog.kind === 'no_token') {
        return <NoTokenDialog flow={flow} row={row} />;
    }

    if (row === null) {
        return null;
    }

    switch (dialog.kind) {
        case 'head_moved':
            return <HeadMovedDialog flow={flow} row={row} />;
        case 'refused':
            return <RefusedDialog flow={flow} row={row} />;
        case 'out_of_order':
            return <OutOfOrderDialog flow={flow} row={row} />;
        case 'bypass':
            return <BlockedDialog flow={flow} row={row} isBypass />;
        default:
            return <BlockedDialog flow={flow} row={row} isBypass={false} />;
    }
}

