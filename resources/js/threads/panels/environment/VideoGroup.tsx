import { Badge } from '@geocodio/console-ui';
import { Play } from 'lucide-react';
import { useState } from 'react';
import type { PanelProps } from '@/threads/panels';
import { OverviewGroup } from './OverviewRow';
import { showCard } from './showCard';

function clock(seconds: number): string {
    const whole = Math.round(seconds);

    return `${Math.floor(whole / 60)}:${String(whole % 60).padStart(2, '0')}`;
}

/** The latest walkthrough as a card: a thumbnail in its own shape, its length and chapters, and a click that plays it in the thread. */
export function VideoGroup({ walkthrough = null, earlierWalkthroughCount = 0, onShowConversation }: PanelProps) {
    const [isThumbnailLoaded, setIsThumbnailLoaded] = useState(false);

    if (walkthrough === null) {
        return null;
    }
    const { number, video, isOutdated, isRendering, isRecording, isRenderFailed, nextNumber } = walkthrough;
    const isMaking = isRendering || isRecording;
    const chapterCount = video?.chapters.length ?? 0;
    // A length of 0 is one that could not be measured.
    const length = video !== null && video.durationSeconds > 0 ? clock(video.durationSeconds) : null;
    const details = [length, chapterCount > 0 ? `${chapterCount} ${chapterCount === 1 ? 'chapter' : 'chapters'}` : null].filter((detail) => detail !== null).join(', ');

    return (
        <OverviewGroup title="Walkthrough" testId="environment-walkthrough">
            <div className="flex flex-col gap-2">
                <button
                    type="button"
                    onClick={() => showCard('[data-testid="thread-walkthrough"]', onShowConversation, true)}
                    aria-label={video === null ? `Show walkthrough ${number} in the thread` : `Play walkthrough ${number}${length === null ? '' : `, ${length}`}`}
                    className="flex w-full cursor-pointer items-stretch gap-3 overflow-hidden rounded-[10px] border border-hair bg-panel p-0 text-left transition-colors duration-150 hover:bg-panel-2 motion-reduce:transition-none"
                    data-testid="environment-walkthrough-play"
                >
                    {video?.thumbnailUrl != null && (
                        <span className={`relative block w-28 shrink-0 self-start bg-panel-2 ${isThumbnailLoaded ? '' : 'min-h-16'}`}>
                            <img src={video.thumbnailUrl} alt="" className="block h-auto w-full" loading="lazy" onLoad={() => setIsThumbnailLoaded(true)} />
                            <span className="absolute inset-0 m-auto flex size-8 items-center justify-center rounded-pill bg-black/70 text-white">
                                <Play className="size-3.5 fill-current" aria-hidden />
                            </span>
                        </span>
                    )}
                    <span className="flex min-w-0 flex-1 flex-col justify-center gap-0.5 px-2 py-2.5 text-[12.5px] first:pl-3">
                        <span className="flex flex-wrap items-center gap-1.5">
                            <span className="font-medium text-body">Version {number}</span>
                            {isRenderFailed ? (
                                <Badge tone="fail">Render failed</Badge>
                            ) : isMaking ? (
                                <Badge tone="info">{isRecording ? `Recording version ${nextNumber}` : 'Rendering'}</Badge>
                            ) : isOutdated ? (
                                <Badge tone="warn">Changes since</Badge>
                            ) : (
                                <Badge tone="ok">Current</Badge>
                            )}
                        </span>
                        {details !== '' && <span className="text-muted tabular-nums">{details}</span>}
                    </span>
                </button>
                {earlierWalkthroughCount > 0 && (
                    <button type="button" onClick={() => showCard('[data-testid="earlier-walkthrough"]', onShowConversation)} className="cursor-pointer self-start text-[12.5px] text-accent-text hover:underline" data-testid="environment-walkthrough-earlier">
                        {earlierWalkthroughCount} earlier
                    </button>
                )}
            </div>
        </OverviewGroup>
    );
}
