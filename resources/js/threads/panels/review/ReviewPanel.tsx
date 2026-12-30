import { router } from '@inertiajs/react';
import { Button, Skeleton, cn } from '@geocodio/console-ui';
import { Check, ChevronRight, CircleAlert, Clock, Eye, Lock, type LucideIcon } from 'lucide-react';
import { Fragment, useEffect, useMemo, useRef, useState, type ReactNode, type RefObject } from 'react';
import { YakAvatar } from '@/components/brand/YakAvatar';
import { isConversationOpen } from '@/commandPalette/ShortcutListener';
import { useNow } from '@/components/threads/board/useNow';
import { PersonAvatar } from '@/components/threads/environment/PersonAvatar';
import { usePullRequestFlow } from '@/components/threads/header/merge/PullRequestFlow';
import { formatAgoLong } from '@/lib/format';
import { useContentEntrance } from '@/lib/useContentEntrance';
import { useElementWidth } from '@/lib/useElementWidth';
import { resumeDeep as resumeDeepRoute } from '@/routes/threads/reviews';
import type { PanelProps } from '@/threads/panels';
import type { FeedbackHeadline } from '@/types/feedback';
import type { ReviewTabItem } from '@/types/reviews';
import { ItemMeta, ReviewItemDetail } from './ReviewItemDetail';
import { ErrorLine, Sentence, StatusMark } from './ReviewParts';
import { ReviewQuestion } from './ReviewQuestion';
import { AssignReviewer } from './AssignReviewer';
import { ReviewWaitTip } from './ReviewWaitTip';
import { FailedChecks, FixAnywayButton, KeepFixingButton, STATUS_DOT, STATUS_SURFACE, STATUS_TEXT, StatusButton, StatusIcon, statusWords } from './ReviewStatusParts';
import { CompareView, RoundView } from './ReviewViews';
import { useReviewCodeActions } from './reviewFocus';
import type { FeedbackItemContext } from './feedback/FeedbackItemRow';
import { AskAgainButton, FeedbackFilters, LoadNote, PeopleLoading, PersonSection } from './feedback/FeedbackSections';
import { headlineWords, waitsForPerson, yakDoneLine, yakItems, yakOpen } from './feedback/feedbackWords';
import { useFeedbackActions, type FeedbackActions } from './feedback/useFeedbackActions';
import { actionOf, focusOf, groupsOf, itemOf, itemView, nameOf, shownSteps, viewsOf, type Mark, type ReviewView } from './reviewTab';
import { useItemActions, useLoopAction } from './useReviewActions';
import { useReviewFindings } from './useReviewCode';

/** Below this width a question shows its options in one column. */
const STACK_BELOW = 640;

const QUIET = 'inline-flex h-8 cursor-pointer items-center rounded-control px-3 text-[13px] font-medium whitespace-nowrap text-muted hover:bg-panel hover:text-body focus-visible:outline-2 focus-visible:outline-accent disabled:cursor-default disabled:opacity-60 max-sm:h-11';

/** The tab before the page has the reviews: the real layout in placeholders. */
function LoadingTab() {
    return (
        <section className="flex min-h-0 flex-1 flex-col bg-app" aria-label="Feedback" aria-busy="true" data-testid="review-tab-loading">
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
            {(status.key === 'off' || status.key === 'skipped') && review.settingsUrl !== null && <a href={review.settingsUrl} className={QUIET} data-testid="review-settings">Check settings</a>}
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
            {status.key === 'ready' && status.people.canAssign && view.tab.feedback?.headline.kind !== 'nobody' && <AssignReviewer view={view} place="review-status-assign" label="Assign reviewer" variant="tertiary" className="max-sm:h-11" />}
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
                    {loop.isPending ? 'Starting…' : 'Check again'}
                </button>
            )}
        </>
    );
}

const HEADLINE_ICONS: Partial<Record<FeedbackHeadline['kind'], LucideIcon>> = { not_posted: CircleAlert, outside: CircleAlert, ask_again: Check, approved: Check, asked: Clock, asked_again: Clock, nobody: Eye };

/** The button of a sentence about people. Its status has one of its own when the pull request can go on. */
function HeadlineButton({ threadId, view, headline, label, canAsk, actions, onSelect, onRefusal }: { threadId: string; view: ReviewView; headline: FeedbackHeadline; label: string | null; canAsk: boolean; actions: FeedbackActions; onSelect: (key: string) => void; onRefusal: (reason: string | null) => void }) {
    const { status } = view;
    const [login] = headline.people.map((person) => person.login);
    const testId = 'review-status-action';

    switch (headline.kind) {
        case 'ask_again':
            return <AskAgainButton login={login} label={label ?? ''} isAsking={!canAsk} actions={actions} variant="primary" testId={testId} />;
        case 'nobody':
            return <AssignReviewer view={view} place={testId} label="Ask a reviewer" variant="primary" className="max-sm:h-11" />;
        case 'asked':
        case 'asked_again':
            return <AssignReviewer view={view} place={testId} label="Change" variant="secondary" className="max-sm:h-11" />;
        case 'approved':
            return <StatusButton threadId={threadId} view={view} isPrimary={status.key === 'ready'} onSelect={onSelect} onRefusal={onRefusal} testId={testId} className="max-sm:h-11" />;
        default:
            return label === null || headline.itemKey === null ? null : <Button variant="primary" className="max-sm:h-11" onClick={() => onSelect(headline.itemKey ?? '')} data-testid={testId}>{label}</Button>;
    }
}

/** One sentence that says where the pull request stands, with at most one button. What a person waits for comes before what Yak does. */
function Hero({ threadId, view, canAct, canGiveFeedback, canDrive, actions, onSelect }: { threadId: string; view: ReviewView; canAct: boolean; /** Whether the thread owns the pull request, so it can answer people. */ canGiveFeedback: boolean; canDrive: boolean; actions: FeedbackActions; onSelect: (key: string) => void }) {
    const [refusal, setRefusal] = useState<string | null>(null);
    const { feedback, checks } = view.tab;
    const headline = feedback?.headline ?? null;
    const now = useNow(headline?.at != null);
    const about = headline === null ? null : headlineWords(headline, headline.at === null ? null : formatAgoLong(headline.at, now));
    const own = statusWords(view.status);
    const { title } = about ?? own;
    const tone = about?.tone ?? view.status.tone;
    const detail = about === null ? own.detail : headline?.kind === 'approved' ? (view.status.key === 'ready' ? (checks.state === 'passed' ? 'CI passed, nothing left to fix' : 'Nothing left to fix') : own.title) : about.sub;
    const asked = headline?.kind === 'ask_again' ? feedback?.people.find(({ author }) => author.login === headline.people[0]?.login) : undefined;
    const failedRun = [view.review.reviewOnce, view.review.resumeDeep, asked?.askAgain].find((run) => run?.status === 'failed');
    const problem = refusal ?? (asked === undefined ? null : actions.refusals[`ask:${asked.author.login}`]) ?? failedRun?.message ?? null;
    const Icon = headline === null ? undefined : HEADLINE_ICONS[headline.kind];
    const [person] = headline?.people ?? [];

    return (
        <header className={cn('flex shrink-0 flex-wrap items-center gap-x-3.5 gap-y-2.5 border-b border-hair px-5 py-[18px] transition-colors duration-300 motion-reduce:transition-none @max-[640px]:px-4 @max-[640px]:py-3', STATUS_SURFACE[tone])} data-testid="review-status" data-status={view.status.key} data-headline={headline?.kind}>
            <span className={cn('grid size-10 flex-none place-items-center rounded-[12px] bg-panel', STATUS_TEXT[tone])}>
                {about === null ? <StatusIcon status={view.status} size={20} /> : Icon !== undefined ? <Icon size={20} aria-hidden /> : person !== undefined ? <PersonAvatar name={person.name} avatarUrl={person.avatarUrl} size={24} /> : <Eye size={20} aria-hidden />}
            </span>
            <div className="min-w-0 flex-1 basis-40">
                <h2 className="m-0 text-[20px] leading-[26px] font-semibold tracking-[-0.01em] [overflow-wrap:anywhere] text-body" role="status" data-testid="review-status-title">{title}</h2>
                {detail === null ? <FailedChecks view={view} testId="review-status-detail" /> : <p className="m-0 text-[12.5px] leading-[18px] text-muted" data-testid="review-status-detail">{detail}{about === null && <ReviewWaitTip status={view.status} />}</p>}
                {problem !== null && <ErrorLine testId="review-status-refusal">{problem}</ErrorLine>}
            </div>
            {!canDrive && (
                <span className="inline-flex items-center gap-1.5 text-[12.5px] text-muted" data-testid="review-view-only">
                    <Lock size={12} aria-hidden />
                    View only
                </span>
            )}
            {canAct && (
                <div className="ml-auto flex flex-wrap items-center justify-end gap-1 empty:hidden @max-[640px]:w-full @max-[640px]:[&>*]:flex-1 @max-[640px]:[&>*]:justify-center">
                    {about === null || headline === null ? (
                        <StatusButton threadId={threadId} view={view} isPrimary={view.status.key !== 'reply'} onSelect={onSelect} onRefusal={setRefusal} testId="review-status-action" className="max-sm:h-11" />
                    ) : (canGiveFeedback || headline.kind === 'approved') && (
                        <HeadlineButton threadId={threadId} view={view} headline={headline} label={about.button} canAsk={asked?.askAgain?.status !== 'pending'} actions={actions} onSelect={onSelect} onRefusal={setRefusal} />
                    )}
                </div>
            )}
        </header>
    );
}

type Voice = { words: string; mark: Mark; tone: ReviewView['status']['tone'] };

function yakVoice({ status, tab }: ReviewView): Voice {
    const { counts, tone } = status;
    // A reply to a person stands with that person.
    const key = status.key === 'reply' && tab.feedback !== undefined ? 'reviewed' : status.key;
    const isDone = key === 'ready' || key === 'reviewed';
    const words = (() => {
        switch (key) {
            case 'reviewing': return 'Checking';
            case 'fixing': return 'Fixing';
            case 'resolving': return 'Fixing the conflict';
            case 'checking': return 'Checking the fixes';
            case 'deep_waiting': return 'Deep check waits';
            case 'paused': return 'Paused';
            case 'failed': return 'Failed';
            case 'needs_you':
            case 'reply': return [counts.questions > 0 ? `${counts.questions} ${counts.questions === 1 ? 'question' : 'questions'}` : null, counts.stuck > 0 ? `${counts.stuck} not fixed` : null].filter(Boolean).join(', ') || `${counts.replies} ${counts.replies === 1 ? 'reply' : 'replies'} ready`;
            case 'blocked': return `${counts.toFix} to fix`;
            case 'ready':
            case 'reviewed': return status.blockers.some(({ kind }) => kind === 'findings') ? 'Checked' : 'Looks good';
            case 'unreviewed_commits': return 'New commits';
            default: return 'Not checked yet';
        }
    })();

    return { words, mark: isDone ? 'check' : tone === 'work' ? (key === 'deep_waiting' ? 'ring' : 'spin') : tone === 'you' ? 'dot' : 'ring', tone: isDone ? 'good' : tone };
}

function checksVoice({ tab: { checks } }: ReviewView): Voice | null {
    switch (checks.state) {
        case 'passed': return { words: checks.passed > 0 ? `${checks.passed} passed` : 'Passed', mark: 'check', tone: 'good' };
        case 'failed': return { words: checks.total > 0 ? `${checks.total - checks.passed} failed` : 'Failed', mark: 'dot', tone: 'you' };
        case 'running': return { words: 'Running', mark: 'spin', tone: 'work' };
        default: return null;
    }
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
            aria-expanded={isSelected}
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

/** What of Yak is open when the tab opens: only what waits for the person. */
function defaultSelection(items: ReviewTabItem[], view: ReviewView): string | null {
    const [group] = groupsOf(items, view.status);

    if (group === undefined || !['questions', 'needs_you'].includes(group.key)) {
        return group !== undefined && view.status.tone === 'you' ? (group.items[0]?.key ?? null) : null;
    }

    return (group.items.find((item) => item.state === 'decide') ?? group.items[0])?.key ?? null;
}

/** Step ids are only unique in one thread. */
const isAskedHere = (item: ReviewTabItem) => item.question === null || item.question.threadId === null;

/** A question without a waiting item, such as one that was sent, is selected by its step. */
const stepKey = (stepId: string) => `step:${stepId}`;

/** j and k move through everything that opens in the list, without leaving out what a person said. */
function ListKeys({ isOn, listRef }: { isOn: boolean; listRef: RefObject<HTMLDivElement | null> }) {
    useEffect(() => {
        if (!isOn) {
            return;
        }
        const onKey = (event: KeyboardEvent) => {
            if ((event.key !== 'j' && event.key !== 'k') || event.metaKey || event.ctrlKey || event.altKey || (event.target as HTMLElement | null)?.closest('input, textarea, select, [contenteditable="true"]') !== null || isConversationOpen()) {
                return;
            }
            const rows = [...(listRef.current?.querySelectorAll<HTMLElement>('[data-testid^="review-item-"][aria-expanded], [data-testid^="feedback-open-"][aria-expanded]') ?? [])];
            const at = rows.findIndex((row) => row.getAttribute('aria-expanded') === 'true');
            const next = rows[event.key === 'j' ? Math.min(rows.length - 1, at + 1) : Math.max(0, at - 1)];
            if (next !== undefined && next.getAttribute('aria-expanded') !== 'true') {
                next.click();
                next.scrollIntoView({ block: 'nearest' });
            }
        };
        window.addEventListener('keydown', onKey);

        return () => window.removeEventListener('keydown', onKey);
    }, [isOn, listRef]);

    return null;
}

/** Everything Yak found, and what a person can do about its review. */
function YakSection({ threadId, view, canAct, items, isShort, selected, topDetail, detail, onSelect, onShowAll }: { threadId: string; view: ReviewView; canAct: boolean; items: ReviewTabItem[]; /** Nothing of Yak is open: one line says what it did. */ isShort: boolean; selected: string | null; topDetail: ReactNode; detail: ReactNode; onSelect: (key: string) => void; onShowAll: () => void }) {
    const [refusal, setRefusal] = useState<string | null>(null);
    const now = useNow(false);
    const voice = yakVoice(view);
    const { status, tab } = view;
    const headline = tab.feedback?.headline.kind ?? 'status';
    const action = actionOf(view, now);
    // The sentence on top is about a person, so the button of Yak's own review stands here.
    const hasOwnButton = !['status', 'closed', 'approved'].includes(headline) && status.key !== 'reply' && action !== null && !['assign', 'merge', 'github'].includes(action.kind);

    return (
        <section aria-label="Yak" className="border-t border-hair first:border-t-0" data-testid="feedback-yak">
            <div className="flex flex-wrap items-center gap-x-2 gap-y-1 px-5 pt-3 pb-1 @max-[640px]:px-4">
                <YakAvatar className="size-6 rounded-[7px] [&>*]:size-5" />
                <h3 className="m-0 text-[14px] leading-6 font-semibold text-body">Yak</h3>
                <span className="inline-flex items-center gap-1 text-[12.5px] text-muted" data-testid="review-voice-yak"><span className={STATUS_TEXT[voice.tone]}><StatusMark mark={voice.mark} /></span>{voice.words}</span>
                {canAct && (
                    <div className="ml-auto flex flex-wrap items-center gap-1 empty:hidden">
                        <QuietActions threadId={threadId} view={view} onRefusal={setRefusal} />
                        <KeepFixingButton threadId={threadId} view={view} variant="secondary" onRefusal={setRefusal} testId="review-status-keep-fixing" className="max-sm:h-11" />
                        <FixAnywayButton view={view} testId="review-status-fix-anyway" className="max-sm:h-11" />
                        {hasOwnButton && <StatusButton threadId={threadId} view={view} isPrimary={false} onSelect={onSelect} onRefusal={setRefusal} testId="review-yak-action" className="max-sm:h-11" />}
                    </div>
                )}
            </div>
            {refusal !== null && <div className="px-5 @max-[640px]:px-4"><ErrorLine testId="review-yak-refusal">{refusal}</ErrorLine></div>}
            {topDetail !== null && <div className="mx-3 my-2 overflow-hidden rounded-card border border-hair bg-panel @max-[640px]:mx-2">{topDetail}</div>}
            {items.length === 0 ? (
                status.key === 'reviewing' && <p className="m-0 px-5 pt-1 pb-3 text-[13px] text-muted @max-[640px]:px-4" data-testid="review-empty">Findings appear here.</p>
            ) : isShort ? (
                <button type="button" onClick={onShowAll} className="mx-3 mb-3 inline-flex min-h-8 cursor-pointer items-center gap-1 rounded-control px-2 text-[13px] text-muted hover:bg-panel-2 hover:text-body focus-visible:outline-2 focus-visible:outline-accent max-sm:min-h-11" data-testid="feedback-yak-done">
                    {yakDoneLine(items)} <ChevronRight size={13} aria-hidden />
                </button>
            ) : (
                <div className="px-3 pb-3 @max-[640px]:px-2" data-testid="review-queue">
                    {groupsOf(items, status).map((group) => (
                        <section key={group.key} aria-label={group.title} data-testid={`review-group-${group.key}`}>
                            <h4 className="m-0 mx-2 mt-2 mb-1 text-[12.5px] leading-5 font-semibold text-body">
                                {group.title} <span className="font-medium text-muted tabular-nums">{group.items.length}</span>
                            </h4>
                            {group.items.map((entry) => (
                                <Fragment key={entry.key}>
                                    <ItemRow item={entry} view={view} isSelected={entry.key === selected} onSelect={() => onSelect(entry.key)} />
                                    {entry.key === selected && detail !== null && <div className="my-1 overflow-clip rounded-card border border-hair-strong bg-panel" data-testid="review-detail">{detail}</div>}
                                </Fragment>
                            ))}
                        </section>
                    ))}
                </div>
            )}
        </section>
    );
}

/** What CI says; each failed check opens its page on GitHub. */
function ChecksSection({ view, voice }: { view: ReviewView; voice: Voice }) {
    return (
        <section aria-label="CI" className="border-t border-hair px-5 py-3 first:border-t-0 @max-[640px]:px-4" data-testid="feedback-ci">
            <div className="flex items-center gap-2">
                <span className={STATUS_TEXT[voice.tone]}><StatusMark mark={voice.mark} /></span>
                <h3 className="m-0 text-[14px] leading-6 font-semibold text-body">CI</h3>
                <span className="text-[12.5px] text-muted">{voice.words}</span>
            </div>
            <FailedChecks view={view} testId="feedback-ci-failed" />
        </section>
    );
}

/**
 * The Feedback tab: what must still happen before the merge. One sentence, a row that shows one voice at a time, then
 * what each person said, then what Yak found. A comment opens in its place.
 */
export function ReviewPanel(props: PanelProps) {
    const { thread, reviews, reviewTarget = null, activeDockId, diff = null, onOpenFile, canDrive } = props;
    const { press, refusals, withPresses } = useItemActions(thread.id);
    const views = useMemo(() => viewsOf(reviews), [reviews]);
    const [url, setUrl] = useState<string | null>(null);
    const [selection, setSelection] = useState<{ url: string | null; select: string | null }>({ url: null, select: null });
    const [picked, setPicked] = useState<{ url: string | null; filter: string }>({ url: null, filter: 'all' });
    const [ref, width] = useElementWidth<HTMLElement>();
    const view = views.find((candidate) => candidate.review.pullRequest.url === url) ?? focusOf(views) ?? null;
    const shownUrl = view?.review.pullRequest.url ?? null;
    const pullRequest = view === null ? null : { number: view.review.pullRequest.number, repo: view.review.pullRequest.repo };
    const { findings, error: findingsError, reload } = useReviewFindings(thread.id, pullRequest);
    const actions = useFeedbackActions(thread.id, pullRequest);
    const listRef = useRef<HTMLDivElement>(null);
    const [arrival, setArrival] = useState(0);
    const filter = picked.url === shownUrl ? picked.filter : 'all';
    const feedback = view?.tab.feedback;
    const entrance = useContentEntrance(reviews === undefined);

    // A link elsewhere on the page asks for a pull request and one thing in it.
    useEffect(() => {
        if (reviewTarget === null) {
            return;
        }
        const target = views.find((candidate) => reviewTarget.pullRequest !== null && candidate.review.pullRequest.number === reviewTarget.pullRequest.number && candidate.review.pullRequest.repo === reviewTarget.pullRequest.repo);
        const targetUrl = target?.review.pullRequest.url ?? shownUrl;
        setUrl(targetUrl);
        if (reviewTarget.select !== null) {
            setSelection({ url: targetUrl, select: reviewTarget.select });
            setPicked({ url: targetUrl, filter: 'all' });
            setArrival((count) => count + 1);
        }
    // oxlint-disable-next-line react-hooks/exhaustive-deps -- follows each request once, keyed on its id
    }, [reviewTarget?.id]);

    const isMeasured = width !== null;
    // A press that leads somewhere brings it into view, and the keyboard along.
    useEffect(() => {
        // The first width settles the layout; what is scrolled to before that ends up elsewhere.
        if (arrival === 0 || !isMeasured) {
            return;
        }
        const target = listRef.current?.querySelector<HTMLElement>('[data-is-open="true"], [data-testid="review-detail"], [data-testid="review-top-detail"]');
        target?.scrollIntoView({ block: 'start' });
        // Where the person acts first, else the comment itself.
        ['[data-testid="review-question-label"]', 'textarea, input', 'button'].reduce<HTMLElement | null | undefined>((found, selector) => found ?? target?.querySelector<HTMLElement>(selector), null)?.focus({ preventScroll: true });
    }, [arrival, isMeasured]);

    // Nothing was read from GitHub yet: ask for it once, for each pull request.
    const waitsForRead = feedback?.load === 'loading' && canDrive && view?.review.isPrimary === true ? shownUrl : null;
    useEffect(() => {
        if (waitsForRead !== null) {
            void actions.sync();
        }
    // oxlint-disable-next-line react-hooks/exhaustive-deps -- once for each pull request that was not read
    }, [waitsForRead]);

    const all = view === null ? [] : withPresses(view.tab.items);
    const items = view === null ? [] : yakItems(view, all);
    const said = feedback === undefined ? [] : actions.withPresses(feedback.items);
    const shown = view === null || selection.url !== shownUrl || selection.select === null ? (said.find((item) => item.key === feedback?.headline.itemKey && waitsForPerson(item))?.key ?? (view === null ? null : defaultSelection(items, view))) : selection.select;
    const ownerOf = (stepId: string) => all.find((item) => item.stepId === stepId && item.source === 'teammate' && said.some(({ key }) => key === item.key));
    // A link can name the finding of an earlier review, or the question about what a person said.
    const selected = (shown?.startsWith('step:') ? ownerOf(shown.slice(5))?.key : itemOf(all, shown)?.key) ?? shown;
    const select = (key: string, shouldArrive = true) => {
        setSelection({ url: shownUrl, select: key });
        if (shouldArrive) {
            setPicked({ url: shownUrl, filter: 'all' });
            setArrival((count) => count + 1);
        }
    };
    const toggle = (key: string) => select(key === selected ? '' : key, false);

    if (reviews === undefined) {
        return <LoadingTab />;
    }

    if (view === null || pullRequest === null) {
        return <section className={cn('flex min-h-0 flex-1 items-center justify-center bg-app p-8 text-center text-[13px] text-muted', entrance)} data-testid="review-tab-empty">No pull request yet.</section>;
    }

    const canAct = canDrive && view.review.pullRequest.state === 'open';
    // Another thread owns this pull request: people are answered there.
    const canGiveFeedback = canAct && view.review.isPrimary;
    const isOver = feedback?.isClosed === true;
    const questions = reviews.address?.questions ?? null;
    const stepIdOf = (key: string | null): string | null => {
        const item = all.find((candidate) => candidate.key === key);

        return key?.startsWith('step:') ? key.slice(5) : item?.state === 'decide' && isAskedHere(item) ? item.stepId : null;
    };
    const question = (key: string | null): ReactNode => {
        const stepId = stepIdOf(key);
        const step = questions === null || stepId === null ? undefined : shownSteps(questions).find((candidate) => candidate.id === stepId);

        if (questions === null || step === undefined) {
            return null;
        }
        const asked = all.find((candidate) => candidate.key === key) ?? all.find((candidate) => (candidate.stepId === step.id && isAskedHere(candidate)) || candidate.findingId === step.finding?.id) ?? null;

        return <ReviewQuestion key={questions.id} threadId={thread.id} questions={{ ...questions, canAnswer: questions.canAnswer && canAct }} stepId={step.id} onSelectStep={(id) => select(all.find((candidate) => candidate.stepId === id && candidate.state === 'decide' && isAskedHere(candidate))?.key ?? stepKey(id))} diff={diff} onOpenFile={onOpenFile} isWaking={thread.sandboxState === 'starting'} isNarrow={width !== null && width < STACK_BELOW} meta={asked === null ? null : <ItemMeta item={asked} review={view.review} />} />;
    };
    const itemDetail = (item: ReviewTabItem): ReactNode => {
        // The item itself comes with the page; only its change, evidence and discussion wait for the tab's own read.
        const loadError = findings === null && findingsError !== null && item.findingId !== null ? (
            <ErrorLine actions={<button type="button" onClick={reload} className="cursor-pointer text-accent-text hover:underline" data-testid="review-load-retry">Retry</button>} testId="review-load-error">Couldn't load the details.</ErrorLine>
        ) : null;

        return <ReviewItemDetail {...props} key={item.key} canDrive={canAct && view.review.isPrimary} view={view} item={item} finding={findings?.find((finding) => finding.id === item.findingId) ?? null} refusal={refusals[item.key] ?? null} onPress={(action, option) => press(pullRequest, item, action, option ?? null)} loadError={loadError} />;
    };

    const own = items.find((candidate) => candidate.key === selected);
    let topDetail: ReactNode = null;
    if (selected?.startsWith('round:')) {
        topDetail = <RoundView view={view} roundKey={selected.slice(6)} onSelect={select} />;
    } else if (selected?.startsWith('compare:')) {
        const [, from, to] = selected.split(':');
        topDetail = <CompareView view={view} from={from} to={to} findings={findings} onSelect={select} />;
    } else if (own === undefined && selected?.startsWith('step:')) {
        topDetail = question(selected);
    }

    const checks = checksVoice(view);
    const yakIsOpen = yakOpen(items, view.status);
    const isShort = filter === 'all' && yakIsOpen === 0 && own === undefined && topDetail === null;
    const people = feedback?.people ?? [];
    const isShown = (name: string) => filter === 'all' || filter === name;
    const showsChecks = checks !== null && (filter === 'ci' || (filter === 'all' && view.tab.checks.state === 'failed' && !['status', 'closed'].includes(feedback?.headline.kind ?? 'status')));
    const context: FeedbackItemContext | null = feedback === undefined ? null : { threadId: thread.id, actions, canAct: canGiveFeedback, canSendAsPerson: feedback.canSendAsPerson, connectGitHubUrl: feedback.connectGitHubUrl, items: said, planOf: (key) => all.find((item) => item.key === key), renderQuestion: (key) => question(key) ?? (() => { const plan = all.find((item) => item.key === key); return plan === undefined ? null : itemDetail(plan); })(), reviewUrl: feedback.reviewPageUrl };

    return (
        <section ref={ref} className={cn('@container flex min-h-0 min-w-0 flex-1 flex-col overflow-y-auto bg-app', entrance)} aria-label="Feedback" data-testid="review-tab" data-status={view.status.key}>
            <ListKeys isOn={activeDockId === 'review'} listRef={listRef} />
            {views.length > 1 && <PullRequestSwitcher views={views} current={view} onSelect={setUrl} />}
            <Hero key={shownUrl} threadId={thread.id} view={view} canAct={canAct} canGiveFeedback={canGiveFeedback} canDrive={canDrive} actions={actions} onSelect={select} />
            {feedback !== undefined && <LoadNote feedback={feedback} actions={actions} canAct={canDrive && view.review.isPrimary} />}
            <FeedbackFilters
                active={filter}
                onPick={(name) => setPicked({ url: shownUrl, filter: name })}
                filters={[
                    { name: 'all', label: 'All', open: isOver ? 0 : said.filter(({ isOpen }) => isOpen).length + yakIsOpen },
                    ...people.map((person) => ({ name: person.author.login, label: person.author.isViewer ? 'You' : person.author.name, person: person.author, open: isOver ? 0 : said.filter(({ author, isOpen }) => isOpen && author.login === person.author.login).length, isDone: person.verdict === 'approved' || !person.isAsked })),
                    { name: 'yak', label: 'Yak', isYak: true, open: isOver ? 0 : yakIsOpen, isDone: ['ready', 'reviewed'].includes(view.status.key) || items.length > 0, isWorking: view.status.key === 'reviewing' },
                    ...(checks === null ? [] : [{ name: 'ci', label: 'CI', open: view.tab.checks.state === 'failed' ? Math.max(1, view.tab.checks.total - view.tab.checks.passed) : 0, isDone: view.tab.checks.state === 'passed', isWorking: view.tab.checks.state === 'running' }]),
                ]}
            />
            <div ref={listRef} className="pb-4">
                {feedback?.load === 'loading' && isShown('all') && people.length === 0 && <PeopleLoading />}
                {context !== null && people.filter(({ author }) => isShown(author.login)).map((person) => <PersonSection key={person.author.login} person={person} items={said} context={context} selected={selected} isAlone={filter !== 'all'} isAskedOnTop={feedback?.headline.kind === 'ask_again' && feedback.headline.people[0]?.login === person.author.login} onToggle={toggle} />)}
                {feedback !== undefined && feedback.load !== 'loading' && people.length === 0 && isShown('all') && (
                    <p className="m-0 border-t border-hair px-5 py-3 text-[13px] text-muted first:border-t-0 @max-[640px]:px-4" data-testid="feedback-nobody">
                        <strong className="block font-semibold text-body">No person looked at it yet</strong>
                        What people say shows here.
                    </p>
                )}
                {isShown('yak') && <YakSection threadId={thread.id} view={view} canAct={canAct} items={items} isShort={isShort} selected={selected} topDetail={topDetail === null ? null : <div tabIndex={-1} className="outline-none" data-testid="review-top-detail">{topDetail}</div>} detail={own === undefined ? null : (question(own.key) ?? itemDetail(own))} onSelect={(key) => (key === selected || items.some((item) => item.key === key) ? toggle(key) : select(key))} onShowAll={() => setPicked({ url: shownUrl, filter: 'yak' })} />}
                {showsChecks && checks !== null && <ChecksSection view={view} voice={checks} />}
            </div>
        </section>
    );
}
