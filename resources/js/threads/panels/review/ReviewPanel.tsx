import { router } from '@inertiajs/react';
import { Button, Skeleton, cn } from '@geocodio/console-ui';
import { Lock } from 'lucide-react';
import { useEffect, useMemo, useRef, useState, type ReactNode } from 'react';
import { isConversationOpen } from '@/commandPalette/ShortcutListener';
import { usePullRequestFlow } from '@/components/threads/header/merge/PullRequestFlow';
import { useContentEntrance } from '@/lib/useContentEntrance';
import { useElementWidth } from '@/lib/useElementWidth';
import { resumeDeep as resumeDeepRoute } from '@/routes/threads/reviews';
import type { PanelProps } from '@/threads/panels';
import type { ReviewTabItem, ReviewTeammate } from '@/types/reviews';
import { ItemMeta, ReviewItemDetail } from './ReviewItemDetail';
import { ErrorLine, Sentence, StatusMark } from './ReviewParts';
import { ReviewQuestion } from './ReviewQuestion';
import { AssignReviewer } from './AssignReviewer';
import { ReviewWaitTip } from './ReviewWaitTip';
import { FailedChecks, FixAnywayButton, KeepFixingButton, STATUS_DOT, STATUS_SURFACE, STATUS_TEXT, StatusButton, StatusIcon, statusWords } from './ReviewStatusParts';
import { CompareView, RoundView } from './ReviewViews';
import { useReviewCodeActions } from './reviewFocus';
import { focusOf, groupsOf, itemOf, itemView, nameOf, shownSteps, viewsOf, type Mark, type ReviewView } from './reviewTab';
import { useItemActions, useLoopAction } from './useReviewActions';
import { useReviewFindings } from './useReviewCode';

/** Below this width the tab is one column: the status, the selected item, then the list. */
const STACK_BELOW = 640;

const QUIET = 'inline-flex h-8 cursor-pointer items-center rounded-control px-3 text-[13px] font-medium whitespace-nowrap text-muted hover:bg-panel hover:text-body focus-visible:outline-2 focus-visible:outline-accent disabled:cursor-default disabled:opacity-60 max-sm:h-11';

/** The tab before the page has the reviews: the real layout in placeholders. */
function LoadingTab() {
    return (
        <section className="flex min-h-0 flex-1 flex-col bg-app" aria-label="Review" aria-busy="true" data-testid="review-tab-loading">
            <div className="flex items-center gap-3.5 border-b border-hair bg-panel-2 px-5 py-4">
                <Skeleton className="size-10 rounded-[12px]" />
                <div className="grid gap-2">
                    <Skeleton className="h-4 w-40" />
                    <Skeleton className="h-3 w-24" />
                </div>
            </div>
            <div className="grid gap-4 px-5 py-4" aria-hidden>
                {[0, 1, 2].map((row) => <Skeleton key={row} className="h-3 w-4/5" />)}
            </div>
        </section>
    );
}

function PullRequestSwitcher({ views, current, onSelect }: { views: ReviewView[]; current: ReviewView; onSelect: (url: string) => void }) {
    return (
        <div role="tablist" aria-label="Pull requests" className="flex shrink-0 gap-1 overflow-x-auto border-b border-hair bg-panel px-3 py-2 [scrollbar-width:none]" data-testid="review-pr-switcher">
            {views.map((view) => {
                const isOn = view === current;
                const { number, repo, url } = view.review.pullRequest;

                return (
                    <button key={url} type="button" role="tab" aria-selected={isOn} onClick={() => onSelect(url)} title={statusWords(view.status).title} className={cn('inline-flex h-8 cursor-pointer items-center gap-1.5 rounded-control border px-2.5 text-[12.5px] whitespace-nowrap max-sm:h-11', isOn ? 'border-hair-strong bg-panel text-body shadow-card' : 'border-transparent text-muted hover:bg-panel-2 hover:text-body')} data-testid={`review-pr-${number}`}>
                        <span aria-hidden className={cn('size-2 rounded-pill', STATUS_DOT[view.status.tone])} />
                        <span className="font-mono text-[11.5px] font-semibold">#{number}</span>
                        {repo.split('/').pop()}
                    </button>
                );
            })}
        </div>
    );
}

/** The quiet things a person can do about a review besides its one button. */
function QuietActions({ threadId, view, onRefusal }: { threadId: string; view: ReviewView; onRefusal: (reason: string | null) => void }) {
    const { review, status } = view;
    const { number, repo, url } = review.pullRequest;
    const flow = usePullRequestFlow();
    const loop = useLoopAction(threadId);
    const codeActions = useReviewCodeActions();
    const [isResuming, setIsResuming] = useState(false);
    const menuId = codeActions?.mergeMenuId ?? null;
    const canMergeEarly = ['needs_you', 'reviewing', 'fixing', 'checking', 'unreviewed_commits', 'reviewed'].includes(status.key);
    const canReviewAgain = review.isPrimary && status.stop === null && ['needs_you', 'reply', 'reviewed'].includes(status.key);

    return (
        <>
            {status.key === 'unreviewed_commits' && codeActions !== null && <button type="button" onClick={() => codeActions.openRange({ number, repo })} className={QUIET} data-testid="review-view-changes">View changes</button>}
            {status.key === 'failed' && <a href={review.runLogUrl} className={QUIET} data-testid="review-view-log">View log</a>}
            {(status.key === 'off' || status.key === 'skipped') && review.settingsUrl !== null && <a href={review.settingsUrl} className={QUIET} data-testid="review-settings">Review settings</a>}
            {status.key === 'deep_waiting' && review.canResumeDeep && (
                <Button
                    variant="secondary"
                    pending={isResuming || review.resumeDeep?.status === 'pending'}
                    onClick={() => {
                        setIsResuming(true);
                        router.post(resumeDeepRoute.url([threadId, number]), { repo }, { preserveScroll: true, onFinish: () => setIsResuming(false) });
                    }}
                    className="max-sm:h-11"
                    data-testid="review-resume-deep"
                >
                    Start now
                </Button>
            )}
            {canMergeEarly && (menuId === null ? <a href={url} target="_blank" rel="noreferrer" className={QUIET} data-testid="review-merge-early">Merge…</a> : <button type="button" onClick={() => flow.setOpenMenu(menuId)} className={QUIET} data-testid="review-merge-early">Merge…</button>)}
            {status.key === 'ready' && status.people.canAssign && <AssignReviewer view={view} place="review-status-assign" label="Assign reviewer" variant="tertiary" className="max-sm:h-11" />}
            {canReviewAgain && (
                <button
                    type="button"
                    disabled={loop.isPending}
                    onClick={() => {
                        onRefusal(null);
                        void loop.start({ number, repo }, 'review').then(onRefusal);
                    }}
                    className={QUIET}
                    data-testid="review-again"
                >
                    {loop.isPending ? 'Starting…' : 'Review again'}
                </button>
            )}
        </>
    );
}

/** The status on top of the tab: the same words as the header and the bar, with the tab's one button. */
function Hero({ threadId, view, canAct, canDrive, isQuestionShown, onSelect }: { threadId: string; view: ReviewView; canAct: boolean; canDrive: boolean; /** The question stands right below on a narrow tab, so the button to it is left out there. */ isQuestionShown: boolean; onSelect: (key: string) => void }) {
    const [refusal, setRefusal] = useState<string | null>(null);
    const { title, detail } = statusWords(view.status);
    const failedRun = [view.review.reviewOnce, view.review.resumeDeep].find((run) => run?.status === 'failed');
    const problem = refusal ?? failedRun?.message ?? null;

    return (
        <header className={cn('flex shrink-0 flex-wrap items-center gap-x-3.5 gap-y-2.5 border-b border-hair px-5 py-[18px] transition-colors duration-300 motion-reduce:transition-none @max-[640px]:px-4 @max-[640px]:py-3', STATUS_SURFACE[view.status.tone])} data-testid="review-status" data-status={view.status.key}>
            <span className={cn('grid size-10 flex-none place-items-center rounded-[12px] bg-panel', STATUS_TEXT[view.status.tone])}>
                <StatusIcon status={view.status} size={20} />
            </span>
            <div className="min-w-0 flex-1 basis-40">
                <h2 className="m-0 text-[20px] leading-[26px] font-semibold tracking-[-0.01em] text-body" role="status" data-testid="review-status-title">{title}</h2>
                {detail === null ? <FailedChecks view={view} testId="review-status-detail" /> : <p className="m-0 text-[12.5px] leading-[18px] text-muted" data-testid="review-status-detail">{detail}<ReviewWaitTip status={view.status} /></p>}
                {problem !== null && <ErrorLine testId="review-status-refusal">{problem}</ErrorLine>}
            </div>
            {!canDrive && (
                <span className="inline-flex items-center gap-1.5 text-[12.5px] text-muted" data-testid="review-view-only">
                    <Lock size={12} aria-hidden />
                    View only
                </span>
            )}
            {canAct && (
                <div className="ml-auto flex flex-wrap items-center justify-end gap-1 empty:hidden @max-[640px]:[&>*]:flex-1 @max-[640px]:[&>*]:justify-center">
                    <QuietActions threadId={threadId} view={view} onRefusal={setRefusal} />
                    <KeepFixingButton threadId={threadId} view={view} variant="secondary" onRefusal={setRefusal} testId="review-status-keep-fixing" className="max-sm:h-11" />
                    <FixAnywayButton view={view} testId="review-status-fix-anyway" className="max-sm:h-11" />
                    {!isQuestionShown && <StatusButton threadId={threadId} view={view} isPrimary={view.status.key !== 'reply'} onSelect={onSelect} onRefusal={setRefusal} testId="review-status-action" className="max-sm:h-11" />}
                </div>
            )}
        </header>
    );
}

type Voice = { key: string; name: string; words: string; mark: Mark; tone: ReviewView['status']['tone'] };

function teammateVoice(teammate: ReviewTeammate, isWorking: boolean): Voice {
    const voice = { key: `teammate-${teammate.login}`, name: teammate.name };

    if (teammate.state === 'approved') {
        return { ...voice, words: 'Approved', mark: 'check', tone: 'good' };
    }

    if (teammate.openThreads > 0) {
        const comments = `${teammate.openThreads} ${teammate.openThreads === 1 ? 'comment' : 'comments'}`;

        return { ...voice, words: isWorking ? `${comments}, being fixed` : comments, mark: isWorking ? 'spin' : 'ring', tone: isWorking ? 'work' : 'idle' };
    }

    return { ...voice, words: { requested: 'Assigned', changes_requested: 'Asked for changes', commented: 'Commented' }[teammate.state], mark: 'ring', tone: 'idle' };
}

function yakVoice({ status }: ReviewView): Voice {
    const { counts, key, tone } = status;
    const isDone = key === 'ready' || key === 'reviewed';
    const words = (() => {
        switch (key) {
            case 'reviewing': return 'Reviewing';
            case 'fixing': return 'Fixing';
            case 'resolving': return 'Fixing the conflict';
            case 'checking': return 'Checking the fixes';
            case 'deep_waiting': return 'Deep review waits';
            case 'paused': return 'Paused';
            case 'failed': return 'Failed';
            case 'needs_you':
            case 'reply': return [counts.questions > 0 ? `${counts.questions} ${counts.questions === 1 ? 'question' : 'questions'}` : null, counts.stuck > 0 ? `${counts.stuck} not fixed` : null].filter(Boolean).join(', ') || `${counts.replies} ${counts.replies === 1 ? 'reply' : 'replies'} ready`;
            case 'blocked': return `${counts.toFix} to fix`;
            case 'ready':
            case 'reviewed': return status.blockers.some(({ kind }) => kind === 'findings') ? 'Reviewed' : 'Looks good';
            case 'unreviewed_commits': return 'New commits';
            default: return 'Not reviewed';
        }
    })();

    return { key: 'yak', name: 'Yak', words, mark: isDone ? 'check' : tone === 'work' ? (key === 'deep_waiting' ? 'ring' : 'spin') : tone === 'you' ? 'dot' : 'ring', tone: isDone ? 'good' : tone };
}

function checksVoice({ tab: { checks } }: ReviewView): Voice | null {
    const voice = { key: 'checks', name: 'Checks' };

    switch (checks.state) {
        case 'passed': return { ...voice, words: checks.passed > 0 ? `${checks.passed} passed` : 'Passed', mark: 'check', tone: 'good' };
        case 'failed': return { ...voice, words: checks.total > 0 ? `${checks.total - checks.passed} failed` : 'Failed', mark: 'dot', tone: 'you' };
        case 'running': return { ...voice, words: 'Running', mark: 'spin', tone: 'work' };
        default: return null;
    }
}

/** Who has said what on the pull request: Yak, each teammate, and the checks. */
function Voices({ view }: { view: ReviewView }) {
    const voices = [yakVoice(view), ...view.review.teammates.map((teammate) => teammateVoice(teammate, ['fixing', 'checking'].includes(view.status.key))), checksVoice(view)].filter((voice): voice is Voice => voice !== null);

    return (
        <ul className="m-0 flex shrink-0 list-none flex-wrap border-b border-hair bg-panel p-0 @max-[640px]:gap-x-4 @max-[640px]:gap-y-1 @max-[640px]:px-4 @max-[640px]:py-2" aria-label="Reviewers" data-testid="review-voices">
            {voices.map((voice) => (
                <li key={voice.key} className="grid min-w-0 grid-cols-[16px_minmax(0,1fr)] gap-x-2.5 text-[13.5px] leading-5 @max-[640px]:flex @max-[640px]:items-center @max-[640px]:gap-x-1.5 @max-[640px]:text-[12.5px] @min-[640px]:flex-1 @min-[640px]:basis-40 @min-[640px]:px-5 @min-[640px]:py-2.5 @min-[640px]:not-first:border-l @min-[640px]:not-first:border-hair" data-testid={`review-voice-${voice.key}`}>
                    <span className={cn('grid h-5 place-items-center', STATUS_TEXT[voice.tone])}><StatusMark mark={voice.mark} /></span>
                    <span className="truncate font-semibold text-body">{voice.name}</span>
                    <span className="col-start-2 truncate text-[12.5px] leading-[18px] text-muted">{voice.words}</span>
                </li>
            ))}
        </ul>
    );
}

function ItemRow({ item, view, isSelected, onSelect }: { item: ReviewTabItem; view: ReviewView; isSelected: boolean; onSelect: () => void }) {
    const { mark, tone, word, group } = itemView(item, view.status);
    // How often Yak tried says more than the group's own name, once Yak stopped.
    const tried = view.status.stop === null || !['open', 'held'].includes(item.state) || word === 'Queued' ? null : item.tries.length === 0 ? 'New' : `${item.tries.length} ${item.tries.length === 1 ? 'try' : 'tries'}`;
    const aside = tried ?? (word === 'Not fixed' ? '' : word);
    const place = item.file === null ? null : `${item.file.split('/').pop()}${item.line === null ? '' : `:${item.line}`}`;

    return (
        <button
            type="button"
            onClick={onSelect}
            aria-current={isSelected || undefined}
            className={cn('grid w-full cursor-pointer grid-cols-[16px_minmax(0,1fr)_auto] items-start gap-x-2 rounded-card border px-2 py-[7px] text-left text-body focus-visible:outline-2 focus-visible:outline-accent max-sm:min-h-11', isSelected ? 'border-hair-strong bg-panel' : 'border-transparent hover:bg-panel-2')}
            data-testid={`review-item-${item.key}`}
            data-state={item.state}
        >
            <span className={cn('grid h-5 place-items-center', STATUS_TEXT[tone])}><StatusMark mark={mark} /></span>
            <span className="min-w-0">
                <span className={cn('block text-[13.5px] leading-5', group === 'needs_you' || group === 'questions' ? 'line-clamp-2' : 'truncate')}><Sentence text={item.question?.text ?? item.sentence} /></span>
                <span className="block truncate text-[11.5px] leading-4 text-muted">
                    {group === 'choices' && item.choice !== null ? item.choice.label : item.source === 'teammate' && item.authorLogin !== null ? nameOf(view.review, item.authorLogin) : <span className="font-mono text-[11px]">{place}</span>}
                </span>
            </span>
            {/* The group already says that an item is not fixed. */}
            {aside !== '' && <span className="text-[12px] leading-5 whitespace-nowrap text-muted" data-testid={`review-item-word-${item.key}`}>{aside}</span>}
        </button>
    );
}

/** What the tab opens on: what needs the person, else what Yak fixes now, else the first item of the list. */
function defaultSelection(items: ReviewTabItem[], view: ReviewView): string | null {
    const groups = groupsOf(items, view.status);

    return (groups[0]?.items.find((item) => item.state === 'decide') ?? groups[0]?.items[0])?.key ?? null;
}

/** Step ids are only unique in one thread. */
const isAskedHere = (item: ReviewTabItem) => item.question === null || item.question.threadId === null;

/** A question without a waiting item, such as one that was sent, is selected by its step. */
const stepKey = (stepId: string) => `step:${stepId}`;

/**
 * The Review tab: where the review of one pull request stands, who said what, then what needs the person beside the list
 * of items. On a narrow tab the question comes before the list.
 */
export function ReviewPanel(props: PanelProps) {
    const { thread, reviews, reviewTarget = null, activeDockId, diff = null, onOpenFile, canDrive } = props;
    const { press, refusals, withPresses } = useItemActions(thread.id);
    const views = useMemo(() => viewsOf(reviews), [reviews]);
    const [url, setUrl] = useState<string | null>(null);
    const [selection, setSelection] = useState<{ url: string | null; select: string | null }>({ url: null, select: null });
    const [ref, width] = useElementWidth<HTMLElement>();
    const isStacked = width !== null && width < STACK_BELOW;
    const view = views.find((candidate) => candidate.review.pullRequest.url === url) ?? focusOf(views) ?? null;
    const pullRequest = view === null ? null : { number: view.review.pullRequest.number, repo: view.review.pullRequest.repo };
    const { findings, error: findingsError, reload } = useReviewFindings(thread.id, pullRequest);
    const detailRef = useRef<HTMLDivElement>(null);
    const [arrival, setArrival] = useState(0);
    const entrance = useContentEntrance(reviews === undefined);

    // A link elsewhere on the page asks for a pull request and one thing in it.
    useEffect(() => {
        if (reviewTarget === null) {
            return;
        }
        const target = views.find((candidate) => reviewTarget.pullRequest !== null && candidate.review.pullRequest.number === reviewTarget.pullRequest.number && candidate.review.pullRequest.repo === reviewTarget.pullRequest.repo);
        const targetUrl = target?.review.pullRequest.url ?? url;
        setUrl(targetUrl);
        if (reviewTarget.select !== null) {
            setSelection({ url: targetUrl, select: reviewTarget.select });
            setArrival((count) => count + 1);
        }
    // oxlint-disable-next-line react-hooks/exhaustive-deps -- follows each request once, keyed on its id
    }, [reviewTarget?.id]);

    // A press that leads somewhere brings it into view, and the keyboard along.
    useEffect(() => {
        if (arrival > 0) {
            detailRef.current?.scrollTo?.({ top: 0 });
            detailRef.current?.scrollIntoView({ block: 'nearest' });
            (detailRef.current?.querySelector<HTMLElement>('[data-testid="review-question-label"]') ?? detailRef.current)?.focus({ preventScroll: true });
        }
    }, [arrival]);

    const items = view === null ? [] : withPresses(view.tab.items);
    const groups = view === null ? [] : groupsOf(items, view.status);
    const asks = view === null ? null : selection.url === view.review.pullRequest.url && selection.select !== null ? selection.select : defaultSelection(items, view);
    // A link can name the finding of an earlier review.
    const selected = itemOf(items, asks)?.key ?? asks;
    const keys = groups.flatMap((group) => group.items.map((item) => item.key));
    const select = (key: string, shouldArrive = true) => {
        setSelection({ url: view?.review.pullRequest.url ?? null, select: key });
        if (shouldArrive) {
            setArrival((count) => count + 1);
        }
    };

    // j and k move through the list.
    useEffect(() => {
        if (activeDockId !== 'review') {
            return;
        }
        const onKey = (event: KeyboardEvent) => {
            if ((event.key !== 'j' && event.key !== 'k') || event.metaKey || event.ctrlKey || event.altKey || (event.target as HTMLElement | null)?.closest('input, textarea, select, [contenteditable="true"]') !== null || isConversationOpen()) {
                return;
            }
            const at = selected === null ? -1 : keys.indexOf(selected);
            const next = keys[event.key === 'j' ? Math.min(keys.length - 1, at + 1) : Math.max(0, at - 1)];
            if (next !== undefined) {
                select(next, false);
                document.querySelector(`[data-testid="review-item-${next}"]`)?.scrollIntoView({ block: 'nearest' });
            }
        };
        window.addEventListener('keydown', onKey);

        return () => window.removeEventListener('keydown', onKey);
    });

    if (reviews === undefined) {
        return <LoadingTab />;
    }

    if (view === null || pullRequest === null) {
        return <section className={cn('flex min-h-0 flex-1 items-center justify-center bg-app p-8 text-center text-[13px] text-muted', entrance)} data-testid="review-tab-empty">No pull request yet.</section>;
    }

    const canAct = canDrive && view.review.pullRequest.state === 'open';
    const questions = reviews.address?.questions ?? null;
    const item = items.find((candidate) => candidate.key === selected) ?? null;
    const stepId = selected?.startsWith('step:') ? selected.slice(5) : item?.state === 'decide' && isAskedHere(item) ? item.stepId : null;
    const step = questions === null || stepId === null ? undefined : shownSteps(questions).find((candidate) => candidate.id === stepId);
    const asked = step === undefined ? null : (item ?? items.find((candidate) => (candidate.stepId === step.id && isAskedHere(candidate)) || candidate.findingId === step.finding?.id) ?? null);

    let detail: ReactNode = null;
    if (selected?.startsWith('round:')) {
        detail = <RoundView view={view} roundKey={selected.slice(6)} onSelect={select} />;
    } else if (selected?.startsWith('compare:')) {
        const [, from, to] = selected.split(':');
        detail = <CompareView view={view} from={from} to={to} findings={findings} onSelect={select} />;
    } else if (questions !== null && step !== undefined) {
        detail = <ReviewQuestion key={questions.id} threadId={thread.id} questions={{ ...questions, canAnswer: questions.canAnswer && canAct }} stepId={step.id} onSelectStep={(id) => select(items.find((candidate) => candidate.stepId === id && candidate.state === 'decide' && isAskedHere(candidate))?.key ?? stepKey(id))} diff={diff} onOpenFile={onOpenFile} isWaking={thread.sandboxState === 'starting'} isNarrow={isStacked} meta={asked === null ? null : <ItemMeta item={asked} review={view.review} />} />;
    } else if (item !== null) {
        // The item itself comes with the page; only its change, evidence and discussion wait for the tab's own read.
        const loadError = findings === null && findingsError !== null && item.findingId !== null ? (
            <ErrorLine actions={<button type="button" onClick={reload} className="cursor-pointer text-accent-text hover:underline" data-testid="review-load-retry">Retry</button>} testId="review-load-error">Couldn't load the details.</ErrorLine>
        ) : null;
        detail = <ReviewItemDetail {...props} key={item.key} canDrive={canAct && view.review.isPrimary} view={view} item={item} finding={findings?.find((finding) => finding.id === item.findingId) ?? null} refusal={refusals[item.key] ?? null} onPress={(action, option) => press(pullRequest, item, action, option ?? null)} loadError={loadError} />;
    }

    return (
        <section ref={ref} className={cn('@container flex min-h-0 min-w-0 flex-1 flex-col bg-app', isStacked && 'overflow-y-auto', entrance)} aria-label="Review" data-testid="review-tab" data-status={view.status.key}>
            {views.length > 1 && <PullRequestSwitcher views={views} current={view} onSelect={setUrl} />}
            <Hero key={view.review.pullRequest.url} threadId={thread.id} view={view} canAct={canAct} canDrive={canDrive} isQuestionShown={isStacked && step !== undefined && !step.isSent} onSelect={select} />
            <Voices view={view} />
            {items.length === 0 && detail === null ? (
                view.status.key === 'reviewing' && <p className="m-auto p-8 text-center text-[13px] text-muted" data-testid="review-empty">Findings appear here.</p>
            ) : (
                <div className={cn(isStacked ? 'flex flex-col' : 'grid min-h-0 flex-1 grid-cols-[minmax(230px,42%)_minmax(0,1fr)]', !isStacked && items.length === 0 && 'grid-cols-1')}>
                    {items.length > 0 && (
                        <nav className={cn('px-2 pt-1.5 pb-4', isStacked ? 'order-2 border-t border-hair' : 'min-h-0 overflow-y-auto border-r border-hair')} aria-label="Review items" data-testid="review-queue">
                            {groups.map((group) => (
                                <section key={group.key} aria-label={group.title} data-testid={`review-group-${group.key}`}>
                                    <h3 className="m-0 mx-2 mt-2.5 mb-1 text-[12.5px] leading-5 font-semibold text-body">
                                        {group.title} <span className="font-medium text-muted tabular-nums">{group.items.length}</span>
                                    </h3>
                                    {group.items.map((entry) => <ItemRow key={entry.key} item={entry} view={view} isSelected={entry.key === selected} onSelect={() => select(entry.key)} />)}
                                </section>
                            ))}
                        </nav>
                    )}
                    <div ref={detailRef} tabIndex={-1} className={cn('flex min-w-0 flex-col bg-panel outline-none', !isStacked && 'min-h-0 overflow-y-auto')} data-testid="review-detail">
                        {detail}
                    </div>
                </div>
            )}
        </section>
    );
}
