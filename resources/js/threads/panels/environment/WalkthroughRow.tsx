import { Badge } from '@geocodio/console-ui';
import { Play } from 'lucide-react';
import type { ThreadWalkthrough } from '@/types/threads';
import { OverviewRow, RowNote } from './OverviewRow';

function clock(seconds: number): string {
    const whole = Math.round(seconds);

    return `${Math.floor(whole / 60)}:${String(whole % 60).padStart(2, '0')}`;
}

/** Scrolls the conversation to a walkthrough card, and plays the latest video when asked. */
function showCard(selector: string, onShowConversation: (() => void) | undefined, shouldPlay = false): void {
    onShowConversation?.();

    // The conversation may only mount once the phone switches tabs to it.
    requestAnimationFrame(() => {
        const card = document.querySelector<HTMLElement>(selector);

        if (card === null) {
            return;
        }

        card.scrollIntoView({ behavior: 'smooth', block: 'center' });

        if (shouldPlay) {
            void card.querySelector('video')?.play().catch(() => undefined);
        }
    });
}

/** The latest walkthrough, playable from the sidebar, so a recording far up a long thread is still one click away. */
export function WalkthroughRow({ walkthrough, earlierCount, onShowConversation }: { walkthrough: ThreadWalkthrough; earlierCount: number; onShowConversation?: () => void }) {
    const { number, video, isOutdated, isRendering, isRecording, isRenderFailed, isInPullRequest, nextNumber } = walkthrough;
    const isMaking = isRendering || isRecording;

    return (
        <OverviewRow label="Walkthrough" testId="environment-walkthrough">
            <div className="flex w-full min-w-0 flex-col gap-1.5">
                {video !== null && (
                    <button
                        type="button"
                        onClick={() => showCard('[data-testid="thread-walkthrough"]', onShowConversation, true)}
                        aria-label={`Play walkthrough ${number}`}
                        className="relative aspect-video w-full cursor-pointer overflow-hidden rounded-[6px] border border-hair bg-panel-2 hover:opacity-90"
                        data-testid="environment-walkthrough-play"
                    >
                        {video.thumbnailUrl !== null && <img src={video.thumbnailUrl} alt="" className="h-full w-full object-cover object-top" loading="lazy" />}
                        <span className="absolute inset-0 m-auto flex size-10 items-center justify-center rounded-pill bg-black/70 text-white">
                            <Play className="size-4 fill-current" aria-hidden />
                        </span>
                        {video.durationSeconds > 0 && <span className="absolute right-1.5 bottom-1.5 rounded-[4px] bg-black/75 px-1.5 text-[11px] text-white tabular-nums">{clock(video.durationSeconds)}</span>}
                    </button>
                )}
                <div className="flex flex-wrap items-center gap-1.5">
                    <span className="font-medium">Version {number}</span>
                    {isRenderFailed ? (
                        <Badge tone="fail">Render failed</Badge>
                    ) : isMaking ? (
                        <Badge tone="info">{isRecording ? `Recording version ${nextNumber}` : 'Rendering'}</Badge>
                    ) : isOutdated ? (
                        <Badge tone="warn">Changes since</Badge>
                    ) : (
                        <Badge tone="ok">Current</Badge>
                    )}
                </div>
                <div className="flex flex-wrap items-center gap-x-3 gap-y-1 text-[12.5px]">
                    <button type="button" onClick={() => showCard('[data-testid="thread-walkthrough"]', onShowConversation)} className="cursor-pointer text-accent-text hover:underline" data-testid="environment-walkthrough-show">
                        Show in thread
                    </button>
                    {earlierCount > 0 && (
                        <button type="button" onClick={() => showCard('[data-testid="earlier-walkthrough"]', onShowConversation)} className="cursor-pointer text-accent-text hover:underline" data-testid="environment-walkthrough-earlier">
                            {earlierCount} earlier
                        </button>
                    )}
                </div>
                {isInPullRequest && video !== null && <RowNote>In the pull request description</RowNote>}
            </div>
        </OverviewRow>
    );
}
