import { Head, router, usePage } from '@inertiajs/react';
import { Button, EmptyState, Skeleton, cn } from '@geocodio/console-ui';
import { CloudOff, GitCommitHorizontal, GitMerge, History } from 'lucide-react';
import { useCallback, useEffect, useMemo, useRef, useState, type ReactNode } from 'react';
import { REVIEWS_URL } from '@/commandPalette/globalActions';
import { isPageBlocked } from '@/commandPalette/ShortcutListener';
import { isTypingTarget } from '@/commandPalette/shortcuts';
import type { PaletteAction } from '@/commandPalette/types';
import { useCommandPaletteActions } from '@/commandPalette/useCommandPaletteActions';
import { useLiveProps } from '@/components/async/useLiveProps';
import { ActionLink } from '@/components/threads/header/merge/ui';
import { AppLayout } from '@/layouts/AppLayout';
import { formatAgoLong } from '@/lib/format';
import { useMediaQuery } from '@/lib/useMediaQuery';
import { fixes, selfReview, submit } from '@/routes/reviews';
import { connect } from '@/routes/settings/github';
import { pollWhileVisible } from '@/threads/realtime/pollWhileVisible';
import type { ReviewDraft, ReviewPageProps, ReviewedPull } from '@/types/review-page';
import type { SharedProps } from '@/types/shared';
import { isWithoutApp } from '@/reviews/app/appRules';
import { ReviewAppPanel } from '@/reviews/app/ReviewAppPanel';
import { ReviewTerminalPanel } from '@/reviews/app/ReviewTerminalPanel';
import { ReviewVideoPanel } from '@/reviews/app/ReviewVideoPanel';
import { useReviewApp } from '@/reviews/app/useReviewApp';
import { AboutPane, TextSkeleton, useAboutTabs } from '@/reviews/AboutPane';
import { NextStep, SentView, type SentReview } from '@/reviews/AfterReview';
import { FilesPane } from '@/reviews/FilesPane';
import { FinishPanel, FinishReview, FinishSelfReview, useReviewMessage, type Outcome } from '@/reviews/FinishPanel';
import { parsePlace } from '@/reviews/place';
import { sinceReview, type Range } from '@/reviews/ranges';
import { AskWhole } from '@/reviews/questions/AskWhole';
import { isAtItsLine, QuestionsProvider, type Questions } from '@/reviews/questions/context';
import { codeStanding, commitOfLine, textStanding, type Standing } from '@/reviews/questions/places';
import type { ReviewSpot } from '@/reviews/questions/types';
import { useReviewQuestions } from '@/reviews/questions/useReviewQuestions';
import { ReviewProvider, firstName, type Review, type ShownText, type Spot } from '@/reviews/ReviewContext';
import { RIGHT_TABS, ReviewHeader, type RightTab } from '@/reviews/ReviewHeader';
import { useReviewFiles } from '@/reviews/reviewFiles';
import { sendReviewRequest } from '@/reviews/reviewRequest';
import { useFollowedRun } from '@/reviews/useFollowedRun';
import { useIsOnline } from '@/reviews/useIsOnline';
import { keep, reviewKey, useReviewDraft } from '@/reviews/useReviewDraft';
import { VideoPane } from '@/reviews/VideoPane';

const POLL_MS = 30_000;

function Banner({ icon, tone, children, action, testId }: { icon: ReactNode; tone: 'info' | 'warn'; children: ReactNode; action?: ReactNode; testId: string }) {
    return (
        <div role="status" className={cn('flex shrink-0 items-center gap-3 border-b border-hair px-4 py-2 text-[13px]', tone === 'warn' ? 'bg-warn-soft' : 'bg-info-soft')} data-testid={testId}>
            <span aria-hidden className="shrink-0 text-muted">{icon}</span>
            <span className="min-w-0 flex-1 text-pretty">{children}</span>
            {action}
        </div>
    );
}

const REVIEWED = { approved: 'You approved this', changes_requested: 'You asked for changes', commented: 'You commented', dismissed: 'You reviewed this' } as const;

function readTexts(key: string): Map<string, string> {
    try {
        return new Map(Object.entries(JSON.parse(localStorage.getItem(key) ?? '{}') as Record<string, string>));
    } catch {
        return new Map();
    }
}

/** What the person wrote at a line and did not add yet. It outlives a closed editor and a reload. */
function useTexts(key: string): Review['texts'] {
    const [texts] = useState(() => readTexts(key));

    return useMemo(() => ({
        get: (place) => texts.get(place),
        set: (place, text) => {
            // Another tab of this review keeps its texts here too.
            const all = readTexts(key);

            for (const known of [texts, all]) {
                if (text.trim() === '') {
                    known.delete(place);
                } else {
                    known.set(place, text);
                }
            }
            keep(key, all.size === 0 ? null : JSON.stringify(Object.fromEntries(all)));
        },
    }), [key, texts]);
}

type Tab = 'about' | RightTab;

function ReviewScreen({ live, page, userId }: { live: ReviewedPull; page: ReviewPageProps; userId: number }) {
    const { repository, number, issues, yakReview, video, hasRunningCopy, reviewers, next, threadUrl, actionRuns } = page;
    const isPhone = !useMediaQuery('(min-width: 56.25rem)');
    const isOnline = useIsOnline();
    const address = useMemo(() => ({ repoSlug: repository.slug, number }), [repository.slug, number]);
    const storageKey = reviewKey(userId, address);
    // Before the draft, which sends what waits in the browser as soon as the page opens.
    const draft = useReviewDraft({ address, userId, server: page.draft, isOnline });
    const texts = useTexts(`${storageKey}:texts`);
    const [message, setMessage] = useReviewMessage(`${storageKey}:message`);

    // The change on screen stays as it is while somebody reads. New commits show when the person asks for them.
    const [frozen, setFrozen] = useState(live);
    const pull = useMemo<ReviewedPull>(() => (live.headSha === frozen.headSha ? live : { ...frozen, state: live.state, reviewers: live.reviewers, checks: live.checks, needsApproval: live.needsApproval }), [live, frozen]);
    const { headSha } = pull;
    const newCommits = live.headSha === frozen.headSha ? null : live.commits.length - 1 - live.commits.findIndex(({ sha }) => sha === frozen.headSha);
    const [firstState] = useState(live.state);

    const reviewedSha = pull.isAuthor ? (draft.selfReview?.sha ?? null) : (pull.lastReview?.sha ?? null);
    const since = useMemo(() => sinceReview(pull, reviewedSha), [pull, reviewedSha]);
    // A link from a thread names the line that somebody commented on, which can be older than the last review.
    const [linked] = useState(() => linkedLine(window.location.search));
    const [chosenRange, setRange] = useState<Range | null>(linked === null ? null : ALL);
    const range = useMemo<Range>(() => chosenRange ?? since ?? { kind: 'all' }, [chosenRange, since]);
    const shown = useReviewFiles(address, { headSha, baseBranch: pull.baseBranch }, range);

    const app = useReviewApp({ repoSlug: repository.slug, number, userId, isOn: hasRunningCopy });
    // Null until the person picks a tab: the page opens on the app, and on the files once Yak knows that there is no app.
    const [pickedTab, setTab] = useState<Tab | null>(linked !== null ? 'files' : isPhone ? 'about' : hasRunningCopy ? null : 'files');
    const openingTab: RightTab = hasRunningCopy && !isWithoutApp(app.state) ? 'app' : 'files';
    const tab = pickedTab ?? openingTab;
    const [aboutTab, setAboutTab] = useState<string | null>(null);
    const [full, setFull] = useState<'about' | 'files' | null>(null);
    const [spot, setSpot] = useState<Spot | null>(null);
    const [areCommentsShown, setAreCommentsShown] = useState(true);
    const [target, setTarget] = useState<{ path: string; line: number | null; key: number } | null>(linked);
    const [shownText, setShownText] = useState<ShownText | null>(null);
    const [isFinishOpen, setIsFinishOpen] = useState(false);
    const [isAskOpen, setIsAskOpen] = useState(false);
    const [outcome, setOutcome] = useState<Outcome>('COMMENT');
    const [view, setView] = useState<'review' | 'next'>('review');
    const [sent, setSent] = useState<SentReview | null>(null);
    const [isSendWanted, setIsSendWanted] = useState(false);
    const [problem, setProblem] = useState<string | null>(null);
    const [selfPending, setSelfPending] = useState<'fixes' | 'good' | null>(null);
    const finishButton = useRef<HTMLSpanElement>(null);
    const asked = useReviewQuestions({ repoSlug: repository.slug, number, userId });
    const goToNextFile = useRef<(() => void) | null>(null);
    const submitting = useFollowedRun(actionRuns.submit);
    const asking = useFollowedRun(actionRuns.ask);

    const isPendingRun = Object.values(actionRuns).some((run) => run?.status === 'pending');
    useLiveProps({
        channel: `user.${userId}`,
        props: ['pull', 'draft', 'issues', 'yakReview', 'reviewers', 'next', 'actionRuns'],
        isWaiting: isPendingRun || issues.state === 'loading' || issues.items.some(({ state }) => state === 'loading') || page.draft.comments.some(({ state }) => state === 'saving'),
    });
    // The other side of a pending review is GitHub, which tells Yak nothing about it.
    useEffect(() => pollWhileVisible(() => router.reload({ only: ['pull', 'draft', 'next'] }), { intervalMs: POLL_MS }), []);

    const openSpot = useCallback((next: Spot) => {
        setShownText(null);
        setSpot(next);
    }, []);
    const closeSpot = useCallback(() => setSpot(null), []);
    // Counted, because picking the range that shows already still leads back to the changes.
    const [rangePicks, setRangePicks] = useState(0);
    /** Every pick of what the files show goes through here. Null is what the page opens with. */
    const changeRange = useCallback((picked: Range | null) => {
        setSpot(null);
        setRange(picked);
        setRangePicks((now) => now + 1);
    }, []);

    const shownFiles = shown.files;
    const pullFiles = shown.all;
    // After a force push every change shows, whatever range the person picked.
    const shownRange = shown.isRewritten ? ALL : range;
    const showCode = useCallback((path: string, line: number | null) => {
        // A file outside of the pull request opens on its own, and the range stays.
        if (shownFiles?.some((file) => file.path === path) === false && pullFiles?.some((file) => file.path === path) !== false) {
            changeRange(ALL);
        }
        setFull((now) => (now === 'about' ? null : now));
        setTab('files');
        setTarget((now) => ({ path, line, key: (now?.key ?? 0) + 1 }));
    }, [shownFiles, pullFiles, changeRange]);
    const showPlace = useCallback((place: string) => {
        const parsed = parsePlace(place);

        if (parsed.kind === 'code') {
            // Files counts in lines of the new file, so a line of the old file opens the file only.
            showCode(parsed.path, parsed.side === 'new' ? parsed.line : null);
        } else if (parsed.kind === 'pr' || parsed.kind === 'issue') {
            setFull((now) => (now === 'files' ? null : now));
            setAboutTab(parsed.kind === 'pr' ? 'pr' : parsed.identifier);
            setSpot(null);
            setShownText((now) => ({ place, key: (now?.key ?? 0) + 1 }));
            if (isPhone) {
                setTab('about');
            }
        } else if (parsed.kind === 'video') {
            setFull(null);
            setTab('video');
        } else if (parsed.kind === 'app' && hasRunningCopy) {
            setFull(null);
            setSpot(null);
            setShownText((now) => ({ place, key: (now?.key ?? 0) + 1 }));
            setTab('app');
        }
    }, [showCode, isPhone, hasRunningCopy]);

    // Everything the person wrote goes to the server first, so the review holds it.
    useEffect(() => {
        if (!isSendWanted || draft.waiting > 0) {
            return;
        }

        setIsSendWanted(false);
        if (draft.refused > 0) {
            setProblem('One of your comments is not saved. Change it, delete it or try again.');
        } else {
            submitting.start(submit(address), { event: pull.state === 'open' ? outcome : 'COMMENT', message, head_sha: headSha });
        }
    }, [isSendWanted, draft.waiting, draft.refused, submitting, address, pull.state, outcome, message, headSha]);

    const { done: submitted } = submitting;
    useEffect(() => {
        if (submitted !== null) {
            const result = submitted.result ?? {};
            setSent({ event: result.event as Outcome, comments: Number(result.comments ?? 0), url: typeof result.url === 'string' ? result.url : null });
            setIsFinishOpen(false);
            setMessage('');
        }
    }, [submitted, setMessage]);

    const isSending = isSendWanted || submitting.isPending;
    const isSendable = isOnline && !isSending && (draft.comments.length > 0 || message.trim() !== '' || (outcome !== 'COMMENT' && pull.state === 'open'));
    const send = useCallback(() => {
        setProblem(null);
        setIsSendWanted(true);
    }, []);

    const openFinish = useCallback((isOpen: boolean) => {
        setIsFinishOpen(isOpen);
        if (isOpen) {
            setSpot(null);
        }
    }, []);

    const callItGood = () => {
        setProblem(null);
        setSelfPending('good');
        sendReviewRequest<ReviewDraft>(selfReview(address), userId, { head_sha: headSha })
            .then(() => {
                setIsFinishOpen(false);
                setMessage('');
                setView('next');
                router.reload({ only: ['draft', 'reviewers', 'pull'] });
            })
            .catch((error: Error) => setProblem(error.message))
            .finally(() => setSelfPending(null));
    };
    const fixesTry = useRef<{ key: string; message: string; comments: string[] } | null>(null);
    const askForFixes = () => {
        if (draft.waiting > 0 || draft.refused > 0) {
            setProblem(draft.refused > 0 ? 'One of your comments is not saved. Change it, delete it or try again.' : 'Yak still saves your comments. Try again in a moment.');

            return;
        }
        setProblem(null);
        setSelfPending('fixes');
        const comments = draft.comments.map(({ place, body }) => `${place}\n${body}`);
        const last = fixesTry.current;
        // The answer to an earlier try can be lost: the same points then keep their key, so no second thread starts. The server
        // took the comments away by then, so fewer comments are the same points too.
        const isSame = last !== null && last.message === message && comments.every((comment) => last.comments.includes(comment));
        const tried = isSame ? last : { key: crypto.randomUUID(), message, comments };
        fixesTry.current = tried;
        sendReviewRequest<{ threadUrl: string }>(fixes(address), userId, { message, send_key: tried.key })
            .then(({ threadUrl: url }) => {
                setMessage('');
                router.visit(url);
            })
            .catch((error: Error) => {
                setProblem(error.message);
                setSelfPending(null);
            });
    };

    const isReading = sent === null && view === 'review';
    const pageActions = useMemo((): PaletteAction[] => [
        ...(pull.isAuthor || !isReading ? [] : [{ id: 'review-send', label: 'Send the review', keywords: ['submit', 'finish', 'approve'], shortcut: 'sendReview', run: () => (isFinishOpen ? isSendable && send() : openFinish(true)) } satisfies PaletteAction]),
        ...(pull.state !== 'open' || !isReading ? [] : [{ id: 'review-ask', label: 'Ask a reviewer', keywords: ['request', 'person'], shortcut: 'askReviewer', run: () => setIsAskOpen(true) } satisfies PaletteAction]),
        ...(isPhone || !isReading ? [] : [{ id: 'review-full-window', label: full === null ? 'Full window' : 'Leave the full window', keywords: ['maximize', 'focus'], shortcut: 'toggleFullWindow', run: () => { setTab('files'); setFull((now) => (now === null ? 'files' : null)); } } satisfies PaletteAction]),
        { id: 'review-open-github', label: 'Open this pull request on GitHub', keywords: ['github'], href: pull.url, hint: 'new window', run: () => void window.open(pull.url, '_blank', 'noopener') },
    ], [pull.isAuthor, pull.state, pull.url, isReading, isFinishOpen, isSendable, send, openFinish, isPhone, full]);
    useCommandPaletteActions('Review', pageActions);

    const canLeave = spot !== null || full !== null;
    useEffect(() => {
        if (!canLeave) {
            return undefined;
        }

        const leave = (event: KeyboardEvent) => {
            if (event.key === 'Escape' && !event.defaultPrevented && !isPageBlocked() && !isTypingTarget(event.target as HTMLElement | null)) {
                if (spot !== null) {
                    setSpot(null);
                } else {
                    setFull(null);
                }
            }
        };
        document.addEventListener('keydown', leave);

        return () => document.removeEventListener('keydown', leave);
    }, [canLeave, spot]);

    const review = useMemo<Review>(() => ({ address, pull, headSha, draft, isPhone, areCommentsShown, hasApp: hasRunningCopy, spot, openSpot, closeSpot, texts, showCode, showPlace, shownText }), [address, pull, headSha, draft, isPhone, areCommentsShown, hasRunningCopy, spot, openSpot, closeSpot, texts, showCode, showPlace, shownText]);
    const issueItems = issues.items;
    const standing = useCallback((at: ReviewSpot): Standing => {
        const place = parsePlace(at.place);
        const quote = at.quote ?? null;

        if (place.kind === 'code') {
            const file = shownFiles?.find(({ path }) => path === place.path);

            if (shownFiles === null) {
                return 'unknown';
            }

            return file === undefined ? (shownRange.kind === 'all' ? 'outside' : 'unknown') : codeStanding(file.patch, place.side, place.line, quote, shownRange.kind === 'all');
        }

        if (place.kind !== 'pr' && place.kind !== 'issue') {
            return 'there';
        }

        const html = place.kind === 'pr' ? pull.bodyHtml : issueItems.find(({ identifier }) => identifier === place.identifier)?.data?.bodyHtml;

        if (html === undefined) {
            return 'unknown';
        }

        const text = new DOMParser().parseFromString(html, 'text/html').body;

        return textStanding(text.querySelector(`[data-line="${place.line}"]`)?.textContent ?? null, text.textContent ?? '', quote);
    }, [shownFiles, shownRange.kind, pull.bodyHtml, issueItems]);

    const sendQuestion = asked.ask;
    const askAt = useCallback((at: ReviewSpot, question: string) => {
        sendQuestion(at, question);

        // It has no line to show the answer at. An answer about the app shows below the app.
        if (parsePlace(at.place).kind === 'all') {
            setFull((now) => (now === 'files' ? null : now));
            setAboutTab('questions');
            if (isPhone) {
                setTab('about');
            }
        }
    }, [sendQuestion, isPhone]);

    // As a string, so the parts of the page draw again only when a place joins or leaves, not while an answer grows.
    const shownKey = useMemo(
        () => [...new Set([...asked.questions.filter((question) => isAtItsLine(standing(question))), ...asked.unsent].map(({ place }) => place))].join('\n'),
        [asked.questions, asked.unsent, standing],
    );
    const shownPlaces = useMemo(() => (shownKey === '' ? [] : shownKey.split('\n')), [shownKey]);
    const commitAt = useCallback((at: ReviewSpot) => commitOfLine(at.place, standing(at), shownRange, headSha), [standing, shownRange, headSha]);
    const questions = useMemo<Questions>(() => ({ ...asked, ask: askAt, standing, commitOfLine: commitAt, shownPlaces }), [asked, askAt, standing, commitAt, shownPlaces]);

    const aboutTabs = useAboutTabs({ issues, yakReview, actionRuns, questionCount: asked.questions.length, address, onTab: setAboutTab });
    const toggleComments = useCallback(() => setAreCommentsShown((now) => !now), []);

    // Where Yak cannot run apps, it cannot film one, so the Video tab is there only for a walkthrough that exists.
    const canRecord = hasRunningCopy && app.state?.canRun !== false;
    const rightTabs: RightTab[] = [...(hasRunningCopy ? ['app' as const, 'terminal' as const] : []), ...(canRecord || video !== null ? ['video' as const] : []), 'files'];
    const phoneTabs: Tab[] = ['about', ...rightTabs];
    const rightTab: RightTab = rightTabs.find((key) => key === tab) ?? openingTab;
    const shownTab = isPhone ? tab : rightTab;
    const [wasAppShown, setWasAppShown] = useState(false);

    if (shownTab === 'app' && !wasAppShown) {
        setWasAppShown(true);
    }
    const [wasTerminalShown, setWasTerminalShown] = useState(false);

    if (shownTab === 'terminal' && !wasTerminalShown) {
        setWasTerminalShown(true);
    }
    const count = draft.comments.length;
    const finishLabel = pull.isAuthor ? 'Finish self-review' : 'Finish review';
    const finish = isReading && (
        <span ref={finishButton} className="shrink-0">
            <Button variant="primary" aria-haspopup="dialog" aria-expanded={isFinishOpen} onClick={() => openFinish(!isFinishOpen)} className="max-lg:h-11" data-testid="review-finish-button">
                {isPhone ? 'Finish' : finishLabel}
                {count > 0 && <span className="tnum ml-1.5 rounded-pill bg-accent-ink/20 px-1.5 text-[11.5px] leading-[18px]" aria-label={`${count} ${count === 1 ? 'comment' : 'comments'}`}>{count}</span>}
            </Button>
        </span>
    );
    const reviewedAt = pull.isAuthor ? draft.selfReview?.at : pull.lastReview?.at;
    const reviewedWords = pull.isAuthor ? 'You looked at your change' : pull.lastReview === null ? '' : REVIEWED[pull.lastReview.state];

    return (
        <ReviewProvider value={review}>
        <QuestionsProvider value={questions}>
            <Head title={pull.title} />
            <div className="flex min-h-0 flex-1 flex-col" data-testid="review-page">
                <ReviewHeader repositoryName={repository.name} reviewers={reviewers} asking={asking} isAskOpen={isAskOpen} onAskOpen={setIsAskOpen} tabs={isReading ? rightTabs : []} tab={rightTab} onTab={setTab} finish={finish} />
                {!isOnline && <Banner tone="warn" testId="review-offline" icon={<CloudOff size={15} />}>You are offline. Keep reading and writing, nothing gets lost. You can send your review when you are back.</Banner>}
                {isOnline && page.pull.state === 'unreachable' && (
                    <Banner tone="warn" testId="review-stale" icon={<CloudOff size={15} />} action={<Button onClick={() => readAgain()}>Try again</Button>}>
                        GitHub did not answer. You see the pull request as Yak read it before.
                    </Banner>
                )}
                {isReading && pull.state !== firstState && (
                    <Banner tone="info" testId="review-closed" icon={<GitMerge size={15} />} action={<ActionLink href={REVIEWS_URL}>All reviews</ActionLink>}>
                        This pull request was {pull.state} while you read. You can still send comments, and nothing you wrote is lost.
                    </Banner>
                )}
                {isReading && newCommits !== null && (
                    <Banner tone="info" testId="review-new-commits" icon={<GitCommitHorizontal size={15} />} action={<Button onClick={() => { setFrozen(live); changeRange(null); }}>Show them</Button>}>
                        {newCommits > 0 && newCommits < live.commits.length ? `${firstName(pull.author.name)} pushed ${newCommits} ${newCommits === 1 ? 'commit' : 'commits'} while you read.` : 'The branch was rewritten while you read.'} Your comments are kept.
                    </Banner>
                )}
                {isReading && reviewedAt != null && (
                    <Banner
                        tone="warn"
                        testId="review-before"
                        icon={<History size={15} />}
                        action={since === null || shown.isRewritten ? undefined : range.kind === 'since' ? <Button onClick={() => changeRange({ kind: 'all' })}>Show everything</Button> : <Button onClick={() => changeRange(since)}>Show what changed</Button>}
                    >
                        {reviewedWords} {formatAgoLong(reviewedAt)}. {since === null ? 'Nothing changed since then.' : since.commits === null ? 'The branch was rewritten since then.' : `${since.commits} new ${since.commits === 1 ? 'commit' : 'commits'} since then.`}
                    </Banner>
                )}
                {sent !== null ? (
                    <SentView sent={sent} next={next} />
                ) : view === 'next' ? (
                    <NextStep repositoryName={repository.name} reviewers={reviewers} asking={asking} mergeRun={actionRuns.merge} isReviewed={draft.selfReview?.sha === headSha} onBack={() => setView('review')} />
                ) : (
                    <>
                        {isPhone && (
                            <div role="tablist" aria-label="Parts of the review" className="flex shrink-0 border-b border-hair bg-panel px-3">
                                {phoneTabs.map((key) => (
                                    <button key={key} id={`review-tab-${key}`} type="button" role="tab" aria-selected={tab === key} onClick={() => setTab(key)} data-testid={`review-tab-${key}`} className={cn('flex h-11 flex-1 cursor-pointer items-center justify-center gap-1.5 border-b-2 text-[13.5px]', tab === key ? 'border-accent font-semibold' : 'border-transparent text-muted')}>
                                        {key === 'about' ? 'About' : RIGHT_TABS[key].label}
                                        {key === 'files' && <span className="tnum text-[12px] text-muted">{pull.fileCount}</span>}
                                    </button>
                                ))}
                            </div>
                        )}
                        <div className="relative flex min-h-0 flex-1">
                            {(!isPhone || tab === 'about') && (
                                <div className={cn('flex min-h-0 min-w-0', isPhone ? 'flex-1' : full === 'about' ? 'fixed inset-0 z-30' : 'w-[clamp(19rem,31%,27rem)] shrink-0 border-r border-hair')}>
                                    <AboutPane tabs={aboutTabs} tab={aboutTab ?? issues.items[0]?.identifier ?? 'pr'} onTab={setAboutTab} isFull={full === 'about'} onFull={(isFull) => setFull(isFull ? 'about' : null)} footer={<AskWhole />} />
                                </div>
                            )}
                            {/* The app keeps its size behind the other tabs: a case can still be on its way through the page. */}
                            {wasAppShown && (
                                <div className={cn('flex min-h-0 min-w-0', shownTab === 'app' ? 'flex-1' : cn('invisible absolute inset-y-0 right-0', isPhone ? 'left-0' : 'left-[clamp(19rem,31%,27rem)]'))}>
                                    <ReviewAppPanel app={app} isShown={shownTab === 'app'} onOpenPlace={showPlace} onReadCode={() => setTab('files')} />
                                </div>
                            )}
                            {/* The shells keep running while the person looks at the app. */}
                            {wasTerminalShown && (
                                <div className={cn('min-h-0 min-w-0 flex-1', shownTab === 'terminal' ? 'flex' : 'hidden')}>
                                    <ReviewTerminalPanel app={app} userId={userId} onLeave={focusTerminalTab} />
                                </div>
                            )}
                            {shownTab === 'video' && (video !== null ? <VideoPane video={video} recorder={canRecord && <ReviewVideoPanel app={app} />} /> : <ReviewVideoPanel app={app} />)}
                            {/* The files stay open behind the other tabs, so the place in them is kept. */}
                            <div className={cn('min-h-0 min-w-0 flex-1', shownTab === 'files' ? 'flex' : 'hidden')}>
                                <FilesPane isShown={shownTab === 'files' && full !== 'about'} shown={shown} range={range} rangePicks={rangePicks} since={since} onRange={changeRange} findings={yakReview?.findings ?? NO_FINDINGS} isFull={full === 'files'} onFull={(isFull) => setFull(isFull ? 'files' : null)} target={target} isOnline={isOnline} onToggleComments={toggleComments} nextRef={goToNextFile} />
                            </div>
                        </div>
                        {isPhone && (
                            <div className="flex shrink-0 items-center justify-end gap-2 border-t border-hair bg-panel px-3 pt-2 pb-[calc(0.5rem+env(safe-area-inset-bottom))]" data-testid="review-phone-bar">
                                {tab === 'files' && <Button className="h-11" onClick={() => goToNextFile.current?.()}>Next file</Button>}
                                {finish}
                            </div>
                        )}
                    </>
                )}
                <FinishPanel title={pull.isAuthor ? 'Your self-review' : 'Your review'} isOpen={isFinishOpen && isReading} onOpen={openFinish} isPhone={isPhone} anchor={finishButton}>
                    {pull.isAuthor ? (
                        <FinishSelfReview message={message} onMessage={setMessage} problem={problem} isOnline={isOnline} pending={selfPending} hasThread={threadUrl !== null} onFixes={askForFixes} onGood={callItGood} onSkip={() => { setIsFinishOpen(false); setView('next'); }} />
                    ) : (
                        <FinishReview message={message} onMessage={setMessage} outcome={outcome} onOutcome={setOutcome} isPending={isSending} problem={problem ?? submitting.failure} isOnline={isOnline} onSend={send} />
                    )}
                </FinishPanel>
            </div>
        </QuestionsProvider>
        </ReviewProvider>
    );
}

const focusTerminalTab = () => document.getElementById('review-tab-terminal')?.focus();

/** The file and line in the address, such as `?file=app/Export.php&line=42`. */
function linkedLine(search: string): { path: string; line: number | null; key: number } | null {
    const query = new URLSearchParams(search);
    const path = query.get('file');
    const line = Number(query.get('line'));

    return path === null || path === '' ? null : { path, line: Number.isInteger(line) && line > 0 ? line : null, key: 0 };
}

const NO_FINDINGS: never[] = [];
const ALL: Range = { kind: 'all' };

/** Asks GitHub again after it did not answer. The address keeps no `retry`, or every later reload would ask again too. */
const readAgain = () => router.reload({ data: { retry: 1 }, preserveUrl: true });

/** The page before GitHub answered, or when it gives no pull request. */
function Waiting({ page, userId }: { page: ReviewPageProps; userId: number }) {
    const { pull: fetched, repository, number, url } = page;
    const isLoading = fetched.data === null && fetched.state !== 'unreachable';
    useLiveProps({ channel: `user.${userId}`, props: ['pull', 'draft', 'issues', 'yakReview', 'reviewers'], isWaiting: isLoading });

    // The answer takes a second or two; the page does not wait for the slow poll.
    useEffect(() => (isLoading ? pollWhileVisible(() => router.reload(), { intervalMs: 2000 }) : undefined), [isLoading]);

    const github = <a href={url} target="_blank" rel="noreferrer" className="text-[13px] text-accent-text hover:underline">Open it on GitHub</a>;

    return (
        <>
            <Head title={`${repository.name} #${number}`} />
            <h1 className="sr-only">{repository.name} #{number}</h1>
            {isLoading ? (
                <div role="status" aria-label="Loading the pull request" className="flex min-h-0 flex-1 flex-col" data-testid="review-loading">
                    <div className="flex shrink-0 flex-col gap-2 border-b border-hair bg-panel px-14 py-3.5">
                        <Skeleton className="h-4 w-80 max-w-full" />
                        <Skeleton className="h-3 w-56 max-w-full" />
                    </div>
                    <div className="flex min-h-0 flex-1">
                        <div className="w-[clamp(19rem,31%,27rem)] border-r border-hair bg-panel px-6 py-6 max-lg:w-full max-lg:border-r-0"><TextSkeleton label="Loading the text" /></div>
                        <div className="flex-1 p-6 max-lg:hidden"><TextSkeleton label="Loading the files" /></div>
                    </div>
                </div>
            ) : (
                <div className="grid min-h-0 flex-1 place-items-center p-6" data-testid="review-unavailable">
                    {fetched.data?.access === 'needs_token' ? (
                        <EmptyState title="Connect GitHub to review" body="Your review is posted as you, so Yak needs your own access to GitHub." action={<div className="flex flex-col items-center gap-3"><Button variant="primary" onClick={() => window.location.assign(connect.url({ query: { return: window.location.pathname } }))}>Connect GitHub</Button>{github}</div>} />
                    ) : fetched.data?.access === 'missing' ? (
                        <EmptyState title={`${repository.name} #${number} is not there`} body="It does not exist, or your GitHub account cannot open it." action={<ActionLink href={REVIEWS_URL}>All reviews</ActionLink>} />
                    ) : (
                        <EmptyState title="The pull request did not load" body="GitHub did not answer. What you wrote before is still in this browser." action={<div className="flex flex-col items-center gap-3"><Button onClick={() => readAgain()}>Try again</Button>{github}</div>} />
                    )}
                </div>
            )}
        </>
    );
}

export default function Show(page: ReviewPageProps) {
    const { auth } = usePage<SharedProps>().props;
    const userId = auth.user?.id ?? 0;
    const pull = page.pull.data?.pull ?? null;

    return pull === null ? <Waiting page={page} userId={userId} /> : <ReviewScreen key={`${userId}:${page.repository.slug}#${page.number}`} live={pull} page={page} userId={userId} />;
}

Show.layout = (page: ReactNode) => <AppLayout>{page}</AppLayout>;
