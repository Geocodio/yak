import { Button, EmptyState, cn } from '@geocodio/console-ui';
import { MessageSquarePlus } from 'lucide-react';
import { useMemo, useRef, useState, type ReactNode } from 'react';
import { MediaLightbox } from '@/components/tasks/MediaLightbox';
import type { ReviewVideo } from '@/types/review-page';
import type { MediaItem } from '@/types/tasks';
import { DraftCard } from './CommentCards';
import { SpotEditor } from './CommentEditor';
import { parsePlace, placeLabel, videoTime } from './place';
import { useQuestions } from './questions/context';
import { PlaceQuestions } from './questions/QuestionsList';
import { useReview } from './ReviewContext';

/** The walkthrough with its chapters, and the screenshots. `recorder` takes the place of a walkthrough that does not exist. A comment on the video keeps the second it is about. */
export function VideoPane({ video, recorder }: { video: ReviewVideo; recorder?: ReactNode }) {
    const { draft, spot, openSpot, headSha } = useReview();
    const player = useRef<HTMLVideoElement>(null);
    const [second, setSecond] = useState(0);
    const [hasFailed, setHasFailed] = useState(false);
    const [openImage, setOpenImage] = useState<number | null>(null);
    const images = useMemo(() => video.screenshots.map(({ url, caption }, index): MediaItem => ({ id: index, kind: 'image', url, thumbUrl: null, caption })), [video.screenshots]);
    const current = video.chapters.filter(({ startSeconds }) => startSeconds <= second).length - 1;
    const comments = draft.comments.flatMap((comment) => {
        const place = parsePlace(comment.place);

        return place.kind === 'video' ? [{ comment, second: place.second }] : [];
    }).sort((first, next) => first.second - next.second);
    const asked = useQuestions().shownPlaces.filter((place) => parsePlace(place).kind === 'video');
    const seek = (to: number) => {
        if (player.current !== null) {
            player.current.currentTime = to;
            setSecond(to);
        }
    };
    const comment = () => {
        player.current?.pause();
        const place = `video:${Math.floor(player.current?.currentTime ?? 0)}`;
        openSpot({ place, startLine: null, quote: null, headSha, isKept: true, textKey: place });
    };
    const isWriting = spot !== null && parsePlace(spot.place).kind === 'video';

    return (
        <section className="relative min-h-0 min-w-0 flex-1 overflow-y-auto overscroll-contain" aria-label="Video" data-testid="review-video">
            <div className="mx-auto flex max-w-[62rem] flex-col gap-6 p-5 max-lg:p-4">
                {video.url === null && recorder}
                {video.url !== null && (hasFailed ? (
                    <EmptyState title="The video did not load" body="It can be gone, or the connection was lost." action={<Button onClick={() => setHasFailed(false)}>Try again</Button>} />
                ) : (
                    <div className="flex flex-col gap-3">
                        {/* oxlint-disable-next-line jsx-a11y/media-has-caption -- the chapters under the player say in words what it shows */}
                        <video ref={player} src={video.url} poster={video.posterUrl ?? undefined} controls playsInline preload="metadata" className="max-h-[70vh] w-full rounded-card border border-hair bg-black" aria-label="Walkthrough of the change" onTimeUpdate={(event) => setSecond(event.currentTarget.currentTime)} onError={() => setHasFailed(true)} />
                        <div>
                            <Button icon={<MessageSquarePlus size={14} aria-hidden />} onClick={comment}>Comment at {videoTime(second)}</Button>
                        </div>
                        {isWriting && <SpotEditor spot={spot} />}
                    </div>
                ))}
                {comments.length > 0 && (
                    <div className="flex flex-col gap-2">
                        {comments.map(({ comment: one, second: at }, index) => <DraftCard key={index} comment={one} label={`Video at ${videoTime(at)}`} />)}
                    </div>
                )}
                {asked.map((place) => (
                    <section key={place} aria-label={placeLabel(place)}>
                        <h2 className="m-0 mb-2 text-[13.5px] font-semibold">{placeLabel(place)}</h2>
                        <PlaceQuestions place={place} />
                    </section>
                ))}
                {video.chapters.length > 0 && (
                    <section>
                        <h2 className="m-0 mb-2 text-[13.5px] font-semibold">In this video</h2>
                        <ol className="m-0 flex list-none flex-col gap-0.5 p-0">
                            {video.chapters.map((chapter, index) => (
                                <li key={chapter.startSeconds}>
                                    <button type="button" onClick={() => seek(chapter.startSeconds)} aria-current={index === current || undefined} className={cn('flex min-h-9 w-full cursor-pointer items-baseline gap-3 rounded-control px-2.5 py-2 text-left text-[13.5px] hover:bg-panel-2', index === current && 'bg-panel-2 font-medium')}>
                                        <span className="tnum shrink-0 font-mono text-[12px] text-muted">{videoTime(chapter.startSeconds)}</span>
                                        {chapter.title}
                                    </button>
                                </li>
                            ))}
                        </ol>
                    </section>
                )}
                {video.screenshots.length > 0 && (
                    <section>
                        <h2 className="m-0 mb-2 text-[13.5px] font-semibold">Screenshots</h2>
                        <ul className="m-0 grid list-none grid-cols-[repeat(auto-fill,minmax(12rem,1fr))] gap-3 p-0">
                            {video.screenshots.map(({ url, caption }, index) => (
                                <li key={url}>
                                    <button type="button" onClick={() => setOpenImage(index)} aria-label={`Open ${caption ?? `screenshot ${index + 1}`}`} className="block w-full cursor-zoom-in overflow-hidden rounded-card border border-hair bg-panel text-left">
                                        <img src={url} alt={caption ?? ''} loading="lazy" className="aspect-video w-full object-cover object-top" />
                                        {caption !== null && <span className="block truncate px-2.5 py-1.5 text-[12px] text-muted">{caption}</span>}
                                    </button>
                                </li>
                            ))}
                        </ul>
                    </section>
                )}
            </div>
            <MediaLightbox media={openImage === null ? null : images} index={openImage ?? 0} onOpenChange={(isOpen) => !isOpen && setOpenImage(null)} onIndexChange={setOpenImage} />
        </section>
    );
}
