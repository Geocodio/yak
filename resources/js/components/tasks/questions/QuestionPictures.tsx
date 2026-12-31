import { cn } from '@geocodio/console-ui';
import { ImageOff, Maximize2 } from 'lucide-react';
import { useCallback, useEffect, useState } from 'react';
import { MediaLightbox } from '@/components/tasks/MediaLightbox';
import { useOutputFrame } from '@/threads/output/useOutputFrame';
import type { QuestionAttachmentData } from '@/types/tasks';
import { UNMEASURED, fitPage, measureInNewBox, measurePage } from './fitPage';
import { QuestionAttachment } from './QuestionAttachment';

type PictureState = 'loading' | 'shown' | 'failed';

/** What Yak attached to a question or to one of its options: one picture at a time, scaled so that all of it shows. `onOpen` opens another viewer than the one for these pictures alone. */
export function QuestionPictures({ attachments, className, testId = 'question-context', onOpen }: { attachments: QuestionAttachmentData[]; className?: string; testId?: string; onOpen?: (attachment: QuestionAttachmentData) => void }) {
    const [index, setIndex] = useState(0);
    const [isOpen, setIsOpen] = useState(false);
    const current = attachments[Math.min(index, attachments.length - 1)];
    const isPicture = current.missing === true || current.kind === 'image' || current.kind === 'report';
    const viewable = attachments.filter((attachment) => attachment.missing !== true && (attachment.kind === 'image' || attachment.kind === 'report'));
    const open = () => (onOpen === undefined ? setIsOpen(true) : onOpen(current));

    return (
        <div className={cn('flex min-w-0 flex-col gap-2', className)} data-testid={testId}>
            {isPicture ? <Picture key={current.id} attachment={current} onOpen={open} /> : <QuestionAttachment attachment={current} size="context" />}
            {(isPicture || attachments.length > 1) && (
                <div className="flex shrink-0 items-center gap-1.5 text-[12.5px]">
                    {attachments.length > 1 ? (
                        <div role="group" aria-label="Pictures" className="flex min-w-0 flex-wrap gap-1.5">
                            {attachments.map((attachment, position) => (
                                <button
                                    key={attachment.id}
                                    type="button"
                                    aria-pressed={attachment === current}
                                    onClick={() => setIndex(position)}
                                    className={cn('min-h-7 max-w-full cursor-pointer truncate rounded-control border px-2 text-[12px] max-lg:min-h-10', attachment === current ? 'border-accent bg-accent-soft text-accent-text' : 'border-hair-strong bg-panel text-body hover:border-accent')}
                                    data-testid={`question-picture-${position + 1}`}
                                >
                                    {attachment.alt}
                                </button>
                            ))}
                        </div>
                    ) : (
                        <span className="min-w-0 truncate font-medium text-body">{current.alt}</span>
                    )}
                    {isPicture && current.missing !== true && (
                        <button type="button" onClick={open} className="ml-auto inline-flex min-h-7 shrink-0 cursor-pointer items-center gap-1.5 rounded-control px-1.5 text-muted hover:bg-panel-2 hover:text-body max-lg:min-h-10" data-testid="question-picture-open">
                            <Maximize2 size={13} aria-hidden />
                            Open full size
                        </button>
                    )}
                </div>
            )}
            <MediaLightbox
                media={isOpen ? viewable.map((attachment, id) => ({ id, kind: attachment.kind === 'report' ? 'report' : 'image', url: attachment.kind === 'report' ? attachment.rawUrl : attachment.url, thumbUrl: null, caption: attachment.alt, downloadUrl: attachment.kind === 'report' ? `${attachment.rawUrl}?download=1` : attachment.url, fileName: attachment.name })) : null}
                index={Math.max(0, viewable.indexOf(current))}
                onOpenChange={setIsOpen}
                onIndexChange={(position) => setIndex(attachments.indexOf(viewable[position]))}
            />
        </div>
    );
}

/** The picture fills the space it gets and never asks for more, so a tall picture does not make the card taller. */
function Picture({ attachment, onOpen }: { attachment: QuestionAttachmentData; onOpen: () => void }) {
    const [state, setState] = useState<PictureState>(attachment.missing === true ? 'failed' : 'loading');
    const onLoad = useCallback(() => setState('shown'), []);

    return (
        <div className="relative min-h-36 flex-1 overflow-hidden rounded-card border border-hair bg-panel-2" data-testid="question-picture" data-state={state}>
            {state === 'failed' ? (
                <div className="absolute inset-0 flex flex-col items-center justify-center gap-1 p-4 text-center text-[13px] text-muted" role="status">
                    <ImageOff size={20} className="mb-1" aria-hidden />
                    <span className="font-medium text-body">This picture is not available</span>
                    <span>You can still answer the question.</span>
                </div>
            ) : (
                <>
                    {attachment.kind === 'report' ? (
                        <FittedPage attachment={attachment} onLoad={onLoad} />
                    ) : (
                        <img src={attachment.url} alt={attachment.alt} onLoad={onLoad} onError={() => setState('failed')} className="absolute inset-0 size-full object-contain p-2" />
                    )}
                    {state === 'loading' && <div className="absolute inset-0 flex items-center justify-center bg-panel-2 text-[13px] text-muted motion-safe:animate-pulse" role="status">Loading the picture…</div>}
                    <button type="button" onClick={onOpen} aria-label={`Open ${attachment.alt} at full size`} className="absolute inset-0 cursor-zoom-in rounded-[inherit] focus-visible:-outline-offset-2" data-testid="question-picture-zoom" />
                </>
            )}
        </div>
    );
}

/** A shared HTML page, scaled to its box. Yak cannot read a sandboxed page, so the notes script inside it reports its height. */
function FittedPage({ attachment, onLoad }: { attachment: QuestionAttachmentData; onLoad: () => void }) {
    const [frame, setFrame] = useState<HTMLIFrameElement | null>(null);
    const [box, setBox] = useState<{ width: number; height: number } | null>(null);
    const [measure, setMeasure] = useState(UNMEASURED);
    const src = `${attachment.rawUrl}?notes=1`;
    const { scroll } = useOutputFrame(frame, src);

    const measureBox = useCallback((element: HTMLDivElement | null) => {
        if (element === null) {
            return undefined;
        }

        const observer = new ResizeObserver(() => {
            // A hidden card has no size; the page keeps the last one.
            if (element.clientWidth > 0 && element.clientHeight > 0) {
                setBox({ width: element.clientWidth, height: element.clientHeight });
                setMeasure(measureInNewBox);
            }
        });
        observer.observe(element);

        return () => observer.disconnect();
    }, []);

    const fit = box === null ? null : fitPage(box, measure.height);
    const layoutWidth = fit?.width;
    const frameHeight = fit?.height;

    // Another width lays the page out again, with another height.
    useEffect(() => setMeasure(UNMEASURED), [layoutWidth]);
    // A report can arrive after the frame got another size; only one about the frame as it is now counts.
    // A new box can clear the measure and keep the frame height, and then the page does not report again: the last report is read once more.
    useEffect(() => {
        const { maxY, pageHeight } = scroll;

        if (maxY !== null && pageHeight !== null && pageHeight - maxY === frameHeight) {
            setMeasure((current) => measurePage(current, { pageHeight, cutOff: maxY }));
        }
    }, [scroll, frameHeight, box]);

    return (
        <div ref={measureBox} className="absolute inset-0 flex justify-center">
            {fit !== null && (
                <div style={{ width: fit.width * fit.scale }} className="shrink-0">
                    <iframe
                        ref={setFrame}
                        src={src}
                        sandbox="allow-scripts"
                        title={attachment.alt}
                        tabIndex={-1}
                        onLoad={onLoad}
                        style={{ width: fit.width, height: fit.height, transform: `scale(${fit.scale})` }}
                        className="block origin-top-left border-0 bg-white"
                    />
                </div>
            )}
        </div>
    );
}
