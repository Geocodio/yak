import { Button, EmptyState, IconButton, Skeleton, Spinner, TextInput, Tooltip, cn } from '@geocodio/console-ui';
import { Menu as BaseMenu } from '@base-ui/react/menu';
import { router } from '@inertiajs/react';
import { Ellipsis, ExternalLink, FileText, GitPullRequest, Link2, Maximize2, MessageCircleQuestion, Minimize2 } from 'lucide-react';
import { useEffect, useState, type ReactNode } from 'react';
import { Prose } from '@/components/Prose';
import { JobFailure } from '@/components/async/JobFailure';
import { PendingAction } from '@/components/async/PendingAction';
import { YakMarkFace } from '@/components/brand/YakMark';
import { LabelPill, PointsIcon, PriorityIcon, StateIcon, pointsLabel } from '@/components/start/linear/TicketMarks';
import { TicketText } from '@/components/start/linear/TicketText';
import { PersonAvatar } from '@/components/threads/environment/PersonAvatar';
import { useLinearAnswer } from '@/components/threads/linear/useLinearAnswer';
import { useContentEntrance } from '@/lib/useContentEntrance';
import { PRIORITIES } from '@/lib/linearTickets';
import { formatAgoLong, formatDay } from '@/lib/format';
import { linearIssues as searchIssues, linkIssue, unlinkIssue } from '@/routes/reviews';
import type { ActionRun } from '@/types/async';
import type { ReviewIssue, ReviewPageProps, YakReviewData } from '@/types/review-page';
import { AnnotatedText, LostComments } from './AnnotatedText';
import { SEVERITY_DOT } from '@/components/threads/reviews/reviewWords';
import { placeLabel, codePlace } from './place';
import { QuestionsList } from './questions/QuestionsList';
import { firstName, useReview } from './ReviewContext';
import { useFollowedRun } from './useFollowedRun';

/** `countWord` says what the count holds, when it is not open findings. */
export type AboutTab = { key: string; icon: ReactNode; label: string; count?: number; countWord?: string; content: ReactNode };

const prPlace = (line: number): string => `pr:${line}`;

function Description() {
    const { pull } = useReview();

    if (pull.bodyHtml.trim() === '') {
        return <EmptyState title="No description" body={`${pull.isAuthor ? 'You' : firstName(pull.author.name)} wrote nothing here.`} />;
    }

    return (
        <>
            <LostComments prefix="pr:" html={pull.bodyHtml} />
            <AnnotatedText html={pull.bodyHtml} placeOf={prPlace}>
                <Prose html={pull.bodyHtml} className="linear-text" />
            </AnnotatedText>
        </>
    );
}

const Fact = ({ icon, children }: { icon?: ReactNode; children: ReactNode }) => <span className="inline-flex items-center gap-1.5 text-[13px] text-muted">{icon}{children}</span>;

type Unlinking = { start: () => void; isBusy: boolean; isPending: boolean; run: ActionRun | undefined; failure: string | null };

/** Why taking the pull request off the issue in Linear would not remove it from this page. */
const KEPT_BY: Record<ReviewIssue['origin'], string | null> = {
    linear: null,
    text: 'The title, branch or description names this issue. Take it out there to unlink it.',
    thread: 'The thread of this pull request is linked to this issue. Unlink it there.',
};

function IssueMenu({ issue, unlinking }: { issue: ReviewIssue; unlinking: Unlinking }) {
    const keptBy = KEPT_BY[issue.origin];

    return (
        <BaseMenu.Root>
            <BaseMenu.Trigger disabled={unlinking.isBusy} aria-label={`More for ${issue.identifier}`} data-testid="review-issue-menu" className="grid size-7 shrink-0 cursor-pointer place-items-center rounded-control text-muted hover:bg-panel-2 hover:text-body disabled:cursor-default disabled:opacity-40 max-sm:size-9">
                <Ellipsis size={15} aria-hidden />
            </BaseMenu.Trigger>
            <BaseMenu.Portal>
                <BaseMenu.Positioner align="end" sideOffset={4} className="z-50 outline-none">
                    <BaseMenu.Popup className="ui-floating max-w-[260px] min-w-[140px] rounded-card border border-hair bg-panel p-1 shadow-overlay outline-none">
                        <BaseMenu.Item disabled={keptBy !== null} onClick={unlinking.start} className="cursor-pointer rounded-control px-2.5 py-1.5 text-[13px] text-body outline-none data-[disabled]:cursor-default data-[disabled]:text-muted data-[highlighted]:bg-panel-2">
                            Unlink issue
                            {keptBy !== null && <span className="mt-0.5 block text-[12px] text-muted">{keptBy}</span>}
                        </BaseMenu.Item>
                    </BaseMenu.Popup>
                </BaseMenu.Positioner>
            </BaseMenu.Portal>
        </BaseMenu.Root>
    );
}

function Issue({ issue, onRetry, unlinking }: { issue: ReviewIssue; onRetry: () => void; unlinking: Unlinking }) {
    const [placeOf] = useState(() => (line: number) => `issue:${issue.identifier}:${line}`);
    const { data } = issue;
    const entrance = useContentEntrance(data === null && issue.state !== 'unreachable');

    if (data === null) {
        return issue.state === 'unreachable' ? (
            <EmptyState title={`${issue.identifier} did not load`} body="Linear could not be reached." action={<Button onClick={onRetry}>Try again</Button>} />
        ) : (
            <TextSkeleton label={`Loading ${issue.identifier}`} />
        );
    }

    const { ticket } = data;

    return (
        <article className={entrance} data-testid="review-issue">
            <header className="mb-5 border-b border-hair pb-5">
                <div className="flex items-start gap-3">
                    <h2 className="m-0 min-w-0 flex-1 text-[19px] leading-snug font-semibold text-balance">{ticket.title}</h2>
                    <IssueMenu issue={issue} unlinking={unlinking} />
                    <a href={ticket.url} target="_blank" rel="noreferrer" aria-label={`Open ${issue.identifier} in Linear`} className="mt-1 text-muted hover:text-body">
                        <ExternalLink size={15} aria-hidden />
                    </a>
                </div>
                {unlinking.isPending && (
                    <div className="mt-3">
                        <PendingAction run={unlinking.run?.status === 'pending' ? unlinking.run : { status: 'pending', startedAt: new Date().toISOString(), message: null }} status="Unlinking the issue" />
                    </div>
                )}
                {unlinking.failure !== null && (
                    <div className="mt-3">
                        <JobFailure title="The issue is not unlinked" message={unlinking.failure} onRetry={unlinking.start} />
                    </div>
                )}
                <div className="mt-3 flex flex-wrap items-center gap-x-4 gap-y-2">
                    <Fact icon={<StateIcon state={ticket} isNamed={false} />}>{ticket.stateName}</Fact>
                    {PRIORITIES[ticket.priority] !== undefined && <Fact icon={<PriorityIcon priority={ticket.priority} isNamed={false} />}>{PRIORITIES[ticket.priority]}</Fact>}
                    {data.assigneeName !== null && <Fact icon={<PersonAvatar name={data.assigneeName} size={18} />}>{data.assigneeName}</Fact>}
                    {ticket.estimate !== null && <Fact icon={<PointsIcon />}>{pointsLabel(ticket.estimate)}</Fact>}
                    {ticket.labels.map((label) => <LabelPill key={label.name} label={label} />)}
                </div>
                {data.parent !== null && (
                    <p className="m-0 mt-3 text-[12.5px] text-muted">
                        Part of <a href={data.parent.url} target="_blank" rel="noreferrer" className="text-body hover:underline">{data.parent.identifier} {data.parent.title}</a>
                    </p>
                )}
            </header>
            <LostComments prefix={`issue:${issue.identifier}:`} html={data.bodyHtml} />
            {data.bodyHtml.trim() === '' ? (
                <p className="text-[13px] text-muted">This issue has no text.</p>
            ) : (
                <AnnotatedText html={data.bodyHtml} placeOf={placeOf}>
                    <TicketText html={data.bodyHtml} onOpen={() => false} />
                </AnnotatedText>
            )}
            {data.comments.length > 0 && (
                <section className="mt-6 border-t border-hair pt-5">
                    <h3 className="m-0 mb-3 text-[14px] font-semibold">
                        Comments <span className="tnum font-normal text-muted">{data.comments.length}</span>
                    </h3>
                    <div className="flex flex-col gap-2.5">
                        {data.comments.map((comment, index) => (
                            <article key={index} className="rounded-card border border-hair bg-panel p-3">
                                <header className="mb-1.5 flex items-center gap-2 text-[12.5px]">
                                    <PersonAvatar name={comment.author} size={20} />
                                    <span className="font-semibold">{comment.author}</span>
                                    <span className="text-muted">{formatDay(comment.createdAt)}</span>
                                </header>
                                <TicketText html={comment.html} onOpen={() => false} />
                            </article>
                        ))}
                    </div>
                </section>
            )}
        </article>
    );
}

function YakReview({ review }: { review: YakReviewData }) {
    const { showCode, headSha } = useReview();
    const groups = [
        { label: null, findings: review.findings.filter(({ isOpen }) => isOpen) },
        { label: 'Settled', findings: review.findings.filter(({ isOpen }) => !isOpen) },
    ];

    return (
        <div data-testid="review-yak">
            <h2 className="m-0 text-[17px] font-semibold">Yak&apos;s findings</h2>
            <p className="m-0 mt-1 mb-4 text-[12.5px] text-muted">
                {review.submittedAt !== null && `${formatAgoLong(review.submittedAt)}. `}
                {review.sha !== null && review.sha !== headSha && 'There are newer commits. '}
                <a href={review.url} className="text-accent-text hover:underline">Open the whole check</a>
            </p>
            {groups[0].findings.length === 0 && <p className="text-[13px] text-muted">Yak found nothing that is still open.</p>}
            {groups.map(({ label, findings }) => findings.length > 0 && (
                <section key={label ?? 'open'} className="mb-5">
                    {label !== null && <h3 className="m-0 mb-2 text-[12.5px] font-semibold text-muted">{label}</h3>}
                    <ul className="m-0 flex list-none flex-col gap-2 p-0">
                        {findings.map((finding) => (
                            <li key={finding.id}>
                                <button type="button" onClick={() => showCode(finding.file, finding.line)} className={cn('block w-full cursor-pointer rounded-card px-3 py-2.5 text-left text-[13px] outline-offset-2', finding.isOpen ? 'bg-accent-soft hover:brightness-[0.98]' : 'bg-panel-2 text-muted')}>
                                    <span className="flex items-center gap-2 font-mono text-[11.5px] text-muted">
                                        <span aria-hidden className={cn('size-1.5 shrink-0 rounded-pill', SEVERITY_DOT[finding.severity])} />
                                        <span className="truncate">{placeLabel(codePlace(finding.file, 'new', finding.line))}</span>
                                    </span>
                                    <span className="mt-1 block font-medium" dangerouslySetInnerHTML={{ __html: finding.titleHtml }} />
                                </button>
                            </li>
                        ))}
                    </ul>
                </section>
            ))}
            {review.summaryHtml.trim() !== '' && (
                <section className="border-t border-hair pt-4">
                    <h3 className="m-0 mb-2 text-[14px] font-semibold">Summary</h3>
                    <Prose html={review.summaryHtml} className="linear-text" />
                </section>
            )}
        </div>
    );
}

type FoundIssue = { identifier: string; title: string; stateName: string | null };

/** Finds the Linear issue that the pull request is for, and links the two. */
function LinkIssue({ run }: { run: ActionRun | undefined }) {
    const { address } = useReview();
    const [query, setQuery] = useState('');
    const [linking, setLinking] = useState<string | null>(null);
    const { start, isPending, failure } = useFollowedRun(run);
    const wanted = query.trim();
    const { answer, retry } = useLinearAnswer<FoundIssue[]>(wanted.length < 2 ? null : searchIssues.url(address, { query: { q: wanted } }), { delayMs: 250 });
    const entrance = useContentEntrance(answer?.state === 'loading');
    const link = (identifier: string) => {
        setLinking(identifier);
        start(linkIssue(address), { identifier });
    };

    return (
        <div className="flex flex-col gap-3" data-testid="review-link-issue">
            <div>
                <h2 className="m-0 text-[17px] font-semibold">Link issue</h2>
                <p className="m-0 mt-1 text-[13px] text-muted">The review then shows what was asked, next to the change.</p>
            </div>
            <TextInput value={query} onChange={(event) => setQuery(event.target.value)} placeholder="Name or words, such as PLANT-12" aria-label="Find a Linear issue" />
            {failure !== null && <JobFailure title="The issue is not linked" message={failure} />}
            {answer?.state === 'loading' && <Skeleton className="h-9" />}
            {answer?.state === 'unreachable' && <p className="m-0 text-[13px] text-muted">Linear could not be reached. <button type="button" className="cursor-pointer text-accent-text hover:underline" onClick={retry}>Try again</button></p>}
            {answer?.data?.length === 0 && answer.state === 'ready' && <p className={cn('m-0 text-[13px] text-muted', entrance)}>No issue found.</p>}
            <ul className={cn('m-0 flex list-none flex-col gap-1 p-0', entrance)}>
                {(answer?.data ?? []).map((issue) => (
                    <li key={issue.identifier}>
                        <button type="button" disabled={isPending} onClick={() => link(issue.identifier)} className="flex min-h-9 w-full cursor-pointer items-center gap-2.5 rounded-control px-2.5 py-1.5 text-left text-[13px] hover:bg-panel-2 disabled:cursor-default">
                            <span className="shrink-0 font-mono text-[12px] text-muted">{issue.identifier}</span>
                            <span className="min-w-0 flex-1 truncate">{issue.title}</span>
                            {isPending && linking === issue.identifier ? <Spinner size="sm" /> : <span className="shrink-0 text-[12px] text-muted">{issue.stateName}</span>}
                        </button>
                    </li>
                ))}
            </ul>
        </div>
    );
}

export function TextSkeleton({ label }: { label: string }) {
    return (
        <div role="status" aria-label={label} className="flex flex-col gap-3">
            <Skeleton className="h-6 w-4/5" />
            <Skeleton className="h-4 w-1/2" />
            {['w-full', 'w-11/12', 'w-2/3', 'w-full', 'w-3/4'].map((width, index) => <Skeleton key={index} className={cn('h-3.5', width)} />)}
        </div>
    );
}

/** The tabs of the left side in their order. */
export function useAboutTabs({ issues, yakReview, actionRuns, questionCount, address, onTab }: Pick<ReviewPageProps, 'issues' | 'yakReview' | 'actionRuns'> & Pick<PaneProps, 'onTab'> & { questionCount: number; address: { repoSlug: string; number: number } }): AboutTab[] {
    const retry = () => router.reload({ data: { retry: 1 }, only: ['issues'], preserveUrl: true });
    // Kept here and not in the tab, so it stays when the person looks at another tab.
    const [unlinkedIssue, setUnlinkedIssue] = useState<string | null>(null);
    const unlink = useFollowedRun(actionRuns['unlink-issue']);
    // Also a run of before a reload, or of another tab.
    const pendingRun = actionRuns['unlink-issue']?.status === 'pending' ? actionRuns['unlink-issue'] : null;
    const unlinkingOf = (identifier: string): Unlinking => {
        const isThis = unlinkedIssue === identifier;

        return {
            start: () => {
                onTab(identifier);
                setUnlinkedIssue(identifier);
                unlink.start(unlinkIssue(address), { identifier });
            },
            isBusy: unlink.isPending || pendingRun !== null,
            isPending: (isThis && unlink.isPending) || pendingRun?.result?.identifier === identifier,
            run: actionRuns['unlink-issue'],
            failure: isThis ? unlink.failure : null,
        };
    };

    return [
        { key: 'pr', icon: <GitPullRequest size={15} aria-hidden />, label: 'PR description', content: <Description /> },
        ...issues.items.map((issue): AboutTab => ({
            key: issue.identifier,
            icon: issue.data === null ? <FileText size={15} aria-hidden /> : <StateIcon state={issue.data.ticket} isNamed={false} />,
            label: issue.identifier,
            content: <Issue key={issue.identifier} issue={issue} onRetry={retry} unlinking={unlinkingOf(issue.identifier)} />,
        })),
        ...(issues.items.length === 0 && issues.canLink ? [{ key: 'link', icon: <Link2 size={15} aria-hidden />, label: 'Link issue', content: <LinkIssue run={actionRuns['link-issue']} /> }] : []),
        ...(yakReview === null ? [] : [{ key: 'yak', icon: <YakMarkFace className="size-[18px]" />, label: "Yak's findings", count: yakReview.findings.filter(({ isOpen }) => isOpen).length, content: <YakReview review={yakReview} /> }]),
        { key: 'questions', icon: <MessageCircleQuestion size={15} aria-hidden />, label: 'Questions', count: questionCount, countWord: 'asked', content: <QuestionsList /> },
    ];
}

type PaneProps = {
    tabs: AboutTab[];
    tab: string;
    onTab: (key: string) => void;
    isFull: boolean;
    onFull: (isFull: boolean) => void;
    /** Stands under the text and stays in view, such as a field to ask something. */
    footer?: ReactNode;
};

/** What was asked and what was made: the description, the issues and Yak's review. */
export function AboutPane({ tabs, tab, onTab, isFull, onFull, footer }: PaneProps) {
    const { isPhone } = useReview();
    const current = tabs.find(({ key }) => key === tab) ?? tabs.find(({ key }) => !['pr', 'yak', 'questions'].includes(key)) ?? tabs[0];

    // A tab can go: "Link issue" after the link, or an issue after the unlink. The first issue, or "Link issue", takes its place.
    useEffect(() => {
        if (current.key !== tab) {
            onTab(current.key);
        }
    }, [current.key, tab, onTab]);

    return (
        <section className="flex min-h-0 min-w-0 flex-1 flex-col bg-panel" aria-label="About this pull request" data-testid="review-about">
            <div className={cn('flex shrink-0 items-center gap-1 border-b border-hair px-3', isPhone ? 'h-14 overflow-x-auto' : 'h-[45px]')} data-testid="review-about-tabs">
                <div role="tablist" aria-label="About" className={cn('flex h-full min-w-0 flex-1 items-center', isPhone ? 'gap-2' : 'gap-1')}>
                    {tabs.map(({ key, icon, label, count, countWord = 'open' }) => {
                        const isCurrent = key === current.key;
                        const button = (
                            <button
                                key={key}
                                type="button"
                                role="tab"
                                aria-selected={isCurrent}
                                aria-label={count ? `${label}, ${count} ${countWord}` : label}
                                onClick={() => onTab(key)}
                                data-testid={`review-about-tab-${key}`}
                                className={cn(
                                    'relative flex shrink-0 cursor-pointer items-center gap-2 text-[13px] whitespace-nowrap outline-offset-[-3px]',
                                    isPhone ? 'h-9 rounded-pill border border-hair px-3.5' : 'h-full px-2.5',
                                    isCurrent ? 'font-semibold text-body' : 'text-muted hover:text-body',
                                    isCurrent && (isPhone ? 'bg-panel-2' : 'after:absolute after:inset-x-0 after:-bottom-px after:h-0.5 after:bg-accent'),
                                )}
                            >
                                {icon}
                                {(isCurrent || isPhone) && label}
                                {count !== undefined && count > 0 && <span className="tnum rounded-pill bg-accent-soft px-1.5 text-[11.5px] leading-[18px] font-medium text-accent-text">{count}</span>}
                            </button>
                        );

                        return isCurrent || isPhone ? button : <Tooltip key={key} label={label}>{button}</Tooltip>;
                    })}
                </div>
                {!isPhone && (
                    <IconButton label={isFull ? 'Leave the full window' : 'Full window'} onClick={() => onFull(!isFull)}>
                        {isFull ? <Minimize2 size={14} aria-hidden /> : <Maximize2 size={14} aria-hidden />}
                    </IconButton>
                )}
            </div>
            <div role="tabpanel" aria-label={current.label} tabIndex={0} className="relative min-h-0 flex-1 overflow-y-auto overscroll-contain px-6 py-5 outline-offset-[-2px] max-lg:px-4" data-testid="review-about-text">
                <div className={cn(isFull && 'mx-auto max-w-[46rem]')}>{current.content}</div>
            </div>
            {footer}
        </section>
    );
}

