import { Button, Menu, cn, toast } from '@geocodio/console-ui';
import { Check, ChevronDown, Circle, Clock, Link2, Play, Sparkles, TriangleAlert, Wrench } from 'lucide-react';
import { useEffect, useRef, useState, type CSSProperties } from 'react';
import { Fold } from '@/components/Fold';
import { useNow } from '@/components/activity/Elapsed';
import { splitFixedStep } from '@/components/threads/board/boardWords';
import { STATE_WORD } from '@/components/threads/board/StepList';
import { MediaLightbox } from '@/components/tasks/MediaLightbox';
import { openingFragment } from '@/lib/initialFragment';
import { useRouterAction } from '@/lib/useRouterAction';
import { retryRender, show, stop } from '@/routes/threads';
import { skipFilming } from '@/routes/threads/walkthrough';
import { requestWalkthrough } from '@/threads/panels/changes/OpenPullRequestButton';
import type { EarlierWalkthrough, ThreadWalkthrough } from '@/types/threads';

function clock(seconds: number): string {
    const whole = Math.round(seconds);

    return `${Math.floor(whole / 60)}:${String(whole % 60).padStart(2, '0')}`;
}

function timeOf(iso: string | null): string | null {
    return iso === null ? null : new Date(iso).toLocaleTimeString([], { hour: 'numeric', minute: '2-digit' });
}

/** Copies the thread's address with `suffix` (a `#hash`, or `?query#hash`) for sharing a walkthrough. */
function copyWalkthroughLink(threadId: string, suffix: string): void {
    navigator.clipboard.writeText(new URL(show.url(threadId) + suffix, window.location.origin).toString()).then(
        () => toast.success('Copied the link'),
        () => toast.error('Could not copy the link.'),
    );
}

/** Whether the page was opened with, or the hash later moved to, this walkthrough, so a shared link unfolds it. */
function useIsLinkedTo(threadId: string, number: number): boolean {
    const [isLinked, setIsLinked] = useState(() => openingFragment(threadId) === `walkthrough-${number}`);

    useEffect(() => {
        const onHashChange = () => setIsLinked(window.location.hash === `#walkthrough-${number}`);
        window.addEventListener('hashchange', onHashChange);

        return () => window.removeEventListener('hashchange', onHashChange);
    }, [number]);

    return isLinked;
}

const VIDEO_MAX_HEIGHT = 'min(60vh, 420px)';

/** The recording's own shape, so a portrait or square video has no bars; 16:9 until its size is known. */
function videoShape(video: NonNullable<ThreadWalkthrough['video']>): CSSProperties {
    const ratio = video.width !== null && video.height !== null && video.width > 0 && video.height > 0 ? video.width / video.height : 16 / 9;

    return { aspectRatio: String(ratio), width: `min(100%, calc(${VIDEO_MAX_HEIGHT} * ${ratio}))` };
}

function YakAvatar() {
    return <img src="/mascot-avatar.png" alt="" className="mt-0.5 h-6 w-6 shrink-0 rounded-pill" />;
}

function WalkthroughMedia({ number, video, screenshots, startAt = null, onPause }: { number: number; video: ThreadWalkthrough['video']; screenshots: ThreadWalkthrough['screenshots']; startAt?: number | null; onPause?: (seconds: number) => void }) {
    const ref = useRef<HTMLVideoElement>(null);
    const hasVideo = video !== null;
    const [openIndex, setOpenIndex] = useState<number | null>(null);

    // A `?walkthrough=<seconds>` link opens the video at that time, once the video is there.
    useEffect(() => {
        const element = ref.current;

        if (startAt === null || !hasVideo || element === null) {
            return;
        }
        const seek = () => {
            element.currentTime = startAt;
            element.scrollIntoView({ block: 'center' });
        };
        if (element.readyState >= 1) {
            seek();
        } else {
            element.addEventListener('loadedmetadata', seek, { once: true });
        }

        return () => element.removeEventListener('loadedmetadata', seek);
    }, [startAt, hasVideo]);

    return (
        <>
            {video !== null && (
                <div className="mt-2 overflow-hidden rounded-[10px] border border-hair bg-panel" data-testid="walkthrough-video">
                    <video
                        ref={ref}
                        onPause={(event) => onPause?.(event.currentTarget.currentTime)}
                        src={video.url}
                        poster={video.thumbnailUrl ?? undefined}
                        controls
                        preload="metadata"
                        aria-label={`Walkthrough ${number}`}
                        style={videoShape(video)}
                        className="mx-auto block bg-panel-2 object-contain"
                    />
                    {(video.durationSeconds > 0 || video.chapters.length > 0) && (
                    <div className="flex flex-wrap items-center justify-between gap-x-4 gap-y-1 px-3.5 py-2.5 text-[12.5px]">
                        <span>{video.durationSeconds > 0 && <span className="tabular-nums text-muted">{clock(video.durationSeconds)}</span>}</span>
                        <span className="flex flex-wrap gap-1.5">
                            {video.chapters.map((chapter) => (
                                <span key={chapter.startSeconds} className="rounded-pill bg-panel-2 px-2 py-0.5 text-[11.5px] text-muted">{chapter.title}</span>
                            ))}
                        </span>
                    </div>
                    )}
                </div>
            )}
            {screenshots.length > 0 && (
                <div className="mt-2 grid grid-cols-[repeat(auto-fill,minmax(150px,1fr))] gap-2" data-testid="walkthrough-screenshots">
                    {screenshots.map((shot, index) => (
                        <button key={shot.url} type="button" onClick={() => setOpenIndex(index)} aria-label={`Open ${shot.caption ?? `screenshot ${index + 1}`} full size`} className="flex cursor-zoom-in flex-col overflow-hidden rounded-[8px] border border-hair text-left text-[11.5px] text-muted hover:bg-panel-2" data-testid="walkthrough-screenshot">
                            <img src={shot.url} alt={shot.caption ?? 'Screenshot'} className="aspect-[4/3] w-full object-cover object-top" loading="lazy" />
                            {shot.caption !== null && <span className="block px-2 py-1.5">{shot.caption}</span>}
                        </button>
                    ))}
                    <MediaLightbox
                        media={openIndex === null ? null : screenshots.map((shot, index) => ({ id: index, kind: 'image', url: shot.url, thumbUrl: null, caption: shot.caption ?? 'Screenshot', downloadUrl: shot.url }))}
                        index={openIndex ?? 0}
                        onOpenChange={(isOpen) => !isOpen && setOpenIndex(null)}
                        onIndexChange={setOpenIndex}
                    />
                </div>
            )}
        </>
    );
}

/** The row at the end of the thread while Claude checks the feature and records the next version. */
export function WalkthroughRecordingRow({ walkthrough, threadId, canDrive }: { walkthrough: ThreadWalkthrough; threadId: string; canDrive: boolean }) {
    const { nextNumber: number, recordingStartedAt: startedAt, recordingSteps: steps, isFilmingSkipped, canSkipFilming } = walkthrough;
    const action = useRouterAction();
    const now = useNow();
    const elapsed = startedAt === null ? 0 : Math.max(0, Math.floor((now - Date.parse(startedAt)) / 1000));

    return (
        <div className="flex gap-3" data-testid="thread-walkthrough-recording">
            <YakAvatar />
            <div className="min-w-0 flex-1">
                <div className="text-[12px] font-medium text-body">Walkthrough {number}</div>
                <div className="mt-1 rounded-[8px] bg-panel-2 px-3 py-2 text-[12.5px] text-body" data-testid="walkthrough-recording">
                    <div className="flex flex-wrap items-center gap-2">
                        <span className="h-2 w-2 shrink-0 animate-pulse rounded-pill bg-info motion-reduce:animate-none" aria-hidden="true" />
                        <span className="font-medium">{isFilmingSkipped ? 'Checking the change, no video' : 'Recording walkthrough'}</span>
                        <span className="ml-auto text-muted tabular-nums" aria-label={`Elapsed ${clock(elapsed)}`} data-testid="walkthrough-recording-timer">
                            {clock(elapsed)}
                        </span>
                        {canDrive && (
                            <span className="flex gap-1.5 max-lg:w-full">
                                {canSkipFilming && (
                                    <Button
                                        variant="tertiary"
                                        className="h-7 max-lg:h-11 max-lg:flex-1 max-lg:border max-lg:border-hair max-lg:bg-panel"
                                        pending={action.isPending('skip-filming')}
                                        pendingLabel="Skipping…"
                                        disabled={action.busy}
                                        onClick={() => action.run('skip-filming', 'post', skipFilming.url(threadId))}
                                        data-testid="walkthrough-skip-filming"
                                    >
                                        Skip filming
                                    </Button>
                                )}
                                <Button
                                    variant="secondary"
                                    className="h-7 max-lg:h-11 max-lg:flex-1"
                                    pending={action.isPending('stop')}
                                    pendingLabel="Stopping…"
                                    disabled={action.busy}
                                    onClick={() => action.run('stop', 'post', stop.url(threadId))}
                                    data-testid="walkthrough-stop"
                                >
                                    Stop
                                </Button>
                            </span>
                        )}
                    </div>
                    {steps.length > 0 && (
                        <ol className="m-0 mt-2 grid list-none gap-1.5 p-0" data-testid="walkthrough-recording-steps">
                            {steps.map((step, index) => {
                                const { title, isFixed } = splitFixedStep(step.title);

                                return (
                                    <li key={`${index}:${step.title}`} className={cn('grid grid-cols-[16px_minmax(0,1fr)] items-start gap-2', step.state === 'pending' ? 'text-muted' : 'text-body')} data-state={step.state} aria-current={step.state === 'active' ? 'step' : undefined}>
                                        <span className="grid h-[18px] place-items-center" aria-hidden="true">
                                            {step.state === 'done' ? <Check size={14} className="text-ok" /> : step.state === 'active' ? <span className="h-2 w-2 animate-pulse rounded-pill bg-info motion-reduce:animate-none" /> : <Circle size={12} />}
                                        </span>
                                        <span className="leading-[18px] wrap-break-word">
                                            <span className="sr-only">{STATE_WORD[step.state]}: </span>
                                            {title}
                                            {isFixed && (
                                                <span className="ml-1.5 inline-flex items-center gap-1 rounded-pill bg-panel px-1.5 text-[11px] text-muted" data-testid="walkthrough-recording-fixed">
                                                    <Wrench size={10} aria-hidden="true" />
                                                    Fixed
                                                </span>
                                            )}
                                        </span>
                                    </li>
                                );
                            })}
                        </ol>
                    )}
                </div>
            </div>
        </div>
    );
}

/** An older version, folded to one row where it was recorded; the video loads only once it is opened. */
export function EarlierWalkthroughCard({ walkthrough, threadId, startAt = null }: { walkthrough: EarlierWalkthrough; threadId: string; startAt?: number | null }) {
    const isLinked = useIsLinkedTo(threadId, walkthrough.number);
    const [isOpen, setIsOpen] = useState(isLinked);
    useEffect(() => {
        if (isLinked) {
            setIsOpen(true);
        }
    }, [isLinked]);
    const { number, video, screenshots, recordedAt } = walkthrough;
    const details = [video !== null && video.durationSeconds > 0 ? clock(video.durationSeconds) : null, screenshots.length > 0 ? `${screenshots.length} ${screenshots.length === 1 ? 'screenshot' : 'screenshots'}` : null, timeOf(recordedAt) === null ? null : `recorded ${timeOf(recordedAt)}`].filter((detail) => detail !== null);

    return (
        <div id={`walkthrough-${number}`} className="ml-9 overflow-hidden rounded-[10px] border border-hair bg-panel" data-testid="earlier-walkthrough" data-number={number}>
            <div className="flex items-center hover:bg-panel-2">
                <button type="button" aria-expanded={isOpen} onClick={() => setIsOpen(!isOpen)} className="flex min-h-11 min-w-0 flex-1 cursor-pointer items-center gap-3 p-2.5 text-left" data-testid="earlier-walkthrough-toggle">
                    <span className="flex h-[45px] w-20 shrink-0 items-center justify-center overflow-hidden rounded-[6px] bg-panel-2 text-muted">
                        {video?.thumbnailUrl ? <img src={video.thumbnailUrl} alt="" className="h-full w-full object-cover" loading="lazy" /> : <Play className="size-4" aria-hidden />}
                    </span>
                    <span className="min-w-0 flex-1">
                        <span className="flex flex-wrap items-center gap-2 text-[12.5px] font-medium text-body">
                            Walkthrough {number}
                            <span className="rounded-pill bg-panel-2 px-2 py-px text-[11.5px] font-normal text-muted">Earlier version</span>
                        </span>
                        <span className="block text-[12px] text-muted">{details.join(', ')}</span>
                    </span>
                    <ChevronDown className={`size-4 shrink-0 text-muted transition-transform motion-reduce:transition-none ${isOpen ? 'rotate-180' : ''}`} aria-hidden />
                </button>
                <button type="button" aria-label={`Copy link to walkthrough ${number}`} title="Copy link" onClick={() => copyWalkthroughLink(threadId, `#walkthrough-${number}`)} className="mr-1.5 flex size-11 shrink-0 cursor-pointer items-center justify-center rounded-[8px] text-muted hover:text-body" data-testid="earlier-walkthrough-copy-link">
                    <Link2 className="size-4" aria-hidden />
                </button>
            </div>
            <Fold isOpen={isOpen}>
                {isOpen && (
                    <div className="px-2.5 pb-2.5" data-testid="earlier-walkthrough-media">
                        <WalkthroughMedia number={number} video={video} screenshots={screenshots} startAt={startAt} />
                    </div>
                )}
            </Fold>
        </div>
    );
}

/** The newest version, where it was recorded: progress while the video renders, then the video and screenshots. */
export function WalkthroughCard({ walkthrough, threadId, canRetryRender, canRecordAgain, startAt = null }: { walkthrough: ThreadWalkthrough; threadId: string; canRetryRender: boolean; canRecordAgain: boolean; startAt?: number | null }) {
    const { number, isRecording, isRendering, isRenderFailed, renderError, video, screenshots, isInPullRequest, isOutdated, recordedAt } = walkthrough;
    const action = useRouterAction();
    const hasVideo = video !== null;
    const hasMedia = hasVideo || screenshots.length > 0;
    const [pausedAt, setPausedAt] = useState(0);
    const pausedSeconds = Math.floor(pausedAt);
    const linkItems = [
        { key: 'this', label: `Copy link to walkthrough ${number}`, icon: <Link2 size={14} />, onSelect: () => copyWalkthroughLink(threadId, `#walkthrough-${number}`), testId: 'walkthrough-copy-link' },
        ...(hasVideo && pausedSeconds > 0 ? [{ key: 'time', label: `Copy link at ${clock(pausedSeconds)}`, icon: <Clock size={14} />, onSelect: () => copyWalkthroughLink(threadId, `?walkthrough=${pausedSeconds}#walkthrough-${number}`), testId: 'walkthrough-copy-link-time' }] : []),
        { key: 'latest', label: 'Copy link to the latest walkthrough', icon: <Sparkles size={14} />, onSelect: () => copyWalkthroughLink(threadId, '#walkthrough-latest'), testId: 'walkthrough-copy-link-latest' },
    ];

    return (
        <div id={`walkthrough-${number}`} className="flex gap-3 rounded-[10px]" data-testid="thread-walkthrough" data-number={number}>
            <YakAvatar />
            <div className="min-w-0 flex-1">
                <div className="flex flex-wrap items-center gap-2 text-[12px] font-medium text-body">
                    Walkthrough {number}
                    {isRenderFailed ? <span className="inline-flex h-[18px] items-center rounded-pill bg-fail-soft px-2 text-[11.5px] text-fail" data-testid="walkthrough-failed-pill">Failed</span> : hasMedia && <span className="inline-flex h-[18px] items-center rounded-pill bg-ok-soft px-2 text-[11.5px] text-ok" data-testid="walkthrough-latest">Latest</span>}
                    {timeOf(recordedAt) !== null && <span className="font-normal text-muted">{timeOf(recordedAt)}</span>}
                    {hasMedia && (
                        <Menu
                            trigger={<Link2 size={14} aria-hidden />}
                            aria-label="Copy a link to this walkthrough"
                            align="end"
                            items={linkItems}
                            className="ml-auto size-7 justify-center rounded-[6px] p-0 text-muted hover:bg-panel-2 hover:text-body"
                            data-testid="walkthrough-link-menu"
                        />
                    )}
                </div>
                {isRenderFailed && (
                    <div role="alert" className="mt-1 rounded-[8px] bg-fail-soft px-3 py-2 text-[12.5px] text-fail" data-testid="walkthrough-failed">
                        <p className="flex items-start gap-2">
                            <TriangleAlert className="mt-0.5 size-3.5 shrink-0" aria-hidden />
                            <span>{renderError}</span>
                        </p>
                        {walkthrough.canRetryRender && canRetryRender && (
                            <Button
                                variant="tertiary"
                                className="mt-2"
                                pending={action.isPending('retry-render')}
                                pendingLabel="Queueing…"
                                onClick={() => action.run('retry-render', 'post', retryRender.url(threadId))}
                                data-testid="retry-render"
                            >
                                Retry render
                            </Button>
                        )}
                    </div>
                )}
                {isRendering && (
                    <div className="mt-1 flex items-center gap-2 rounded-[8px] bg-panel-2 px-3 py-2 text-[12.5px] text-muted" data-testid="walkthrough-rendering">
                        <Clock className="size-3.5" aria-hidden />
                        Rendering the video. It shows up here when it is ready.
                    </div>
                )}
                <WalkthroughMedia number={number} video={video} screenshots={screenshots} startAt={startAt} onPause={setPausedAt} />
                {isOutdated && hasMedia && !isRecording && (
                    <div className="mt-2 flex flex-wrap items-center justify-between gap-x-4 gap-y-2 rounded-[8px] bg-warn-soft px-3 py-2 text-[12.5px] text-warn" data-testid="walkthrough-outdated">
                        <span>The code changed after this recording. The video does not show those changes.</span>
                        {canRecordAgain && (
                            <Button variant="tertiary" onClick={() => requestWalkthrough(threadId, 'record_walkthrough', false)} data-testid="walkthrough-record-again">
                                Record again
                            </Button>
                        )}
                    </div>
                )}
                {hasMedia && (isInPullRequest || walkthrough.canOpenPullRequest) && (
                    <p className="mt-2 inline-flex items-center gap-1.5 text-[12.5px] text-muted" data-testid="walkthrough-pr-note">
                        {isInPullRequest ? <Check className="size-3.5 text-ok" aria-hidden /> : null}
                        {isInPullRequest ? `In the pull request description.${number > 1 ? ` Replaced walkthrough ${number - 1}.` : ''}` : 'Will be added when you open the pull request.'}
                    </p>
                )}
            </div>
        </div>
    );
}
