import { Button, Dialog, cn } from '@geocodio/console-ui';
import { Check, ChevronLeft, ChevronRight, Download, ImageOff, X } from 'lucide-react';
import { useCallback, useEffect, useLayoutEffect, useRef, useState, type KeyboardEvent, type ReactNode, type UIEvent } from 'react';
import { Prose } from '@/components/Prose';
import { postQuickLook, useEmbed } from '@/embed/useEmbed';
import { useOutputFrame, type TurnKey } from '@/threads/output/useOutputFrame';
import type { QuestionAttachmentData, QuestionOptionData } from '@/types/tasks';
import { optionName } from './answers';
import { QuestionAttachment } from './QuestionAttachment';

type Slide = { option: QuestionOptionData; attachment: QuestionAttachmentData | null };
type Place = { place: number; isShown: boolean; onPlace: (place: number) => void };

const ICON_BUTTON = 'flex size-9 shrink-0 cursor-pointer items-center justify-center rounded-control text-muted hover:bg-panel-2 hover:text-body disabled:pointer-events-none disabled:opacity-30 max-lg:size-11';

/** Every option of a question at full size, one at a time: a person turns to the next one and picks without going back to the card. */
export function OptionViewer({ question, options, startAt, choices, multiSelect, recommendedLabel, onPick, onClose }: {
    question: string;
    options: QuestionOptionData[];
    /** The id of the attachment it opens on. */
    startAt: string;
    choices: string[];
    multiSelect: boolean;
    recommendedLabel?: string;
    onPick: (label: string) => void;
    onClose: () => void;
}) {
    // An option without a picture keeps its place, so a person sees every choice.
    const slides: Slide[] = options.flatMap((option): Slide[] => (option.attachments.length === 0 ? [{ option, attachment: null }] : option.attachments.map((attachment) => ({ option, attachment }))));
    const [index, setIndex] = useState(() => Math.max(0, slides.findIndex(({ attachment }) => attachment?.id === startAt)));
    // How far down the shown picture is scrolled. The others follow, so turning shows the same spot of the next design.
    const [place, setPlace] = useState(0);
    const popup = useRef<HTMLDivElement>(null);
    const footer = useRef<HTMLElement>(null);
    const embed = useEmbed();
    const { option, attachment } = slides[index];
    const { name, isRecommended } = optionName(option.label);
    const isPicked = choices.includes(option.label);
    const download = attachment === null || attachment.missing === true ? null : attachment.kind === 'report' ? `${attachment.rawUrl}?download=1` : attachment.url;

    const turnTo = (next: number) => setIndex(Math.min(slides.length - 1, Math.max(0, next)));

    // However a person turns, a name or a picture that had the focus belongs to the option before, and a hidden one would swallow the next key.
    // The buttons in the footer act on the option shown, so they keep it.
    useEffect(() => {
        if (footer.current?.querySelector(':focus:enabled') == null) {
            popup.current?.focus();
        }
    }, [index]);

    const onKey = (key: string): boolean => {
        if (key === 'ArrowLeft' || key === 'ArrowRight') {
            turnTo(index + (key === 'ArrowLeft' ? -1 : 1));

            return true;
        }

        return false;
    };
    const onKeyDown = (event: KeyboardEvent<HTMLElement>) => {
        // React also passes on the keys of a file that is open on top of this viewer.
        if (event.currentTarget.contains(event.target as Node) && !event.metaKey && !event.ctrlKey && !event.altKey && onKey(event.key)) {
            event.preventDefault();
        }
    };
    const onFrameKey = (key: TurnKey) => {
        if (!onKey(key)) {
            onClose();
        }
    };

    return (
        <Dialog
            ref={popup}
            initialFocus={popup}
            open
            onOpenChange={(open) => !open && onClose()}
            title={question}
            hideTitle
            width="w-screen"
            className="flex h-dvh max-w-none flex-col rounded-none border-0 bg-panel p-0 shadow-none"
            onPopupKeyDown={onKeyDown}
            data-testid="option-viewer"
        >
            <header className="flex shrink-0 items-center gap-3 border-b border-hair px-3 py-2 pt-[max(0.5rem,env(safe-area-inset-top))] max-lg:px-1.5 max-lg:pb-0.5">
                <span className="min-w-0 flex-1 truncate text-[12.5px] text-muted max-lg:hidden">{question}</span>
                <div role="group" aria-label="Options" className="flex max-w-[70vw] min-w-0 gap-0.5 rounded-control bg-panel-2 p-0.5 max-lg:hidden">
                    {options.map((candidate) => (
                        <button
                            key={candidate.label}
                            type="button"
                            aria-pressed={candidate === option}
                            title={optionName(candidate.label).name}
                            onClick={() => turnTo(slides.findIndex((slide) => slide.option === candidate))}
                            className={cn('flex min-h-8 min-w-0 cursor-pointer items-center gap-1.5 rounded-[6px] px-3 text-[13px] font-semibold', candidate === option ? 'bg-panel text-body shadow-card' : 'text-muted hover:text-body')}
                            data-testid="option-viewer-tab"
                        >
                            <span className="truncate">{optionName(candidate.label).name}</span>
                            {choices.includes(candidate.label) && <Check className="size-3.5 shrink-0 text-accent-text" strokeWidth={2.5} aria-label="Picked" />}
                        </button>
                    ))}
                </div>
                <button type="button" onClick={onClose} aria-label="Close" className={cn(ICON_BUTTON, 'lg:hidden')}><X size={18} aria-hidden /></button>
                <span className="flex-1 text-center text-[13px] font-semibold tabular-nums lg:hidden">{index + 1} of {slides.length}</span>
                <div className="flex min-w-9 justify-end gap-1 max-lg:min-w-11 lg:flex-1">
                    {download !== null && (
                        <a
                            href={download}
                            download={attachment?.name}
                            // In the app a download opens in the system's quick look, which fetches with the session.
                            onClick={(event) => postQuickLook(embed, download, attachment?.name ?? 'file') && event.preventDefault()}
                            aria-label="Download"
                            title="Download"
                            className={ICON_BUTTON}
                            data-testid="option-viewer-download"
                        >
                            <Download size={16} aria-hidden />
                        </a>
                    )}
                    <button type="button" onClick={onClose} aria-label="Close" className={cn(ICON_BUTTON, 'max-lg:hidden')} data-testid="option-viewer-close"><X size={18} aria-hidden /></button>
                </div>
            </header>

            <Track index={index} onIndexChange={turnTo}>
                {slides.map((slide, position) => (
                    <div
                        key={`${slide.option.label} ${slide.attachment?.id ?? ''}`}
                        role="group"
                        aria-label={slide.attachment?.alt ?? optionName(slide.option.label).name}
                        inert={position !== index}
                        className="relative h-full w-full shrink-0 snap-start snap-always"
                        data-testid="option-viewer-slide"
                    >
                        <SlideContent slide={slide} place={place} isShown={position === index} onPlace={setPlace} onKey={onFrameKey} />
                    </div>
                ))}
            </Track>

            <footer ref={footer} className="flex shrink-0 items-center gap-x-4 gap-y-2 border-t border-hair px-4 py-2.5 pb-[max(0.625rem,env(safe-area-inset-bottom))] max-sm:flex-col max-sm:items-stretch max-sm:px-3">
                <div className="flex min-w-0 flex-1 items-center gap-1 max-sm:flex-none">
                    <button type="button" onClick={() => turnTo(index - 1)} disabled={index === 0} aria-label="Previous" className={cn(ICON_BUTTON, 'lg:hidden')} data-testid="option-viewer-previous"><ChevronLeft size={20} aria-hidden /></button>
                    <div className="min-w-0 flex-1 max-lg:text-center" aria-live="polite">
                        <div className="flex flex-wrap items-center gap-x-2 gap-y-0.5 text-[14px] font-semibold max-lg:justify-center" data-testid="option-viewer-name">
                            {name}
                            {(isRecommended || recommendedLabel === option.label) && <span className="rounded-chip bg-ok-soft px-1.5 py-0.5 text-[11px] leading-4 text-ok">Recommended</span>}
                            {option.attachments.length > 1 && <span className="font-normal text-muted">{attachment?.alt}</span>}
                        </div>
                        {/* On a phone on its side the picture needs the height more. */}
                        {option.description !== '' && <p className="m-0 max-h-[4.2em] overflow-y-auto text-[12.5px] leading-[1.4] whitespace-pre-line text-muted [@media(max-height:500px)]:hidden">{option.description}</p>}
                    </div>
                    <button type="button" onClick={() => turnTo(index + 1)} disabled={index === slides.length - 1} aria-label="Next" className={cn(ICON_BUTTON, 'lg:hidden')} data-testid="option-viewer-next"><ChevronRight size={20} aria-hidden /></button>
                </div>
                {slides.length > 1 && (
                    <span className="flex shrink-0 items-center gap-1 text-[12px] text-muted max-lg:hidden" aria-hidden>
                        <kbd className="rounded-chip border border-hair-strong px-1.5 font-sans">←</kbd>
                        <kbd className="rounded-chip border border-hair-strong px-1.5 font-sans">→</kbd>
                        to compare
                    </span>
                )}
                <Button
                    variant={isPicked ? 'secondary' : 'primary'}
                    icon={isPicked ? <Check className="size-3.5" strokeWidth={2.5} aria-hidden /> : undefined}
                    aria-pressed={isPicked}
                    onClick={() => {
                        onPick(option.label);
                        if (!multiSelect && !isPicked) {
                            onClose();
                        }
                    }}
                    className="shrink-0 max-lg:h-11"
                    data-testid="option-viewer-pick"
                >
                    {isPicked ? 'Picked' : 'Pick this one'}
                </Button>
            </footer>
        </Dialog>
    );
}

/** The track is at rest once it has not moved for this long. */
const REST_MS = 100;

/** The exact width of the track and so of each slide. `clientWidth` rounds it, and a few rounded widths are pixels away from the slide; a bounding box shrinks with the dialog while that opens. */
const slideWidth = (track: HTMLElement): number => parseFloat(getComputedStyle(track).width);

/** The slides in a row, which a swipe or a trackpad moves. Its own component, because the dialog mounts its content after the viewer itself. */
function Track({ index, onIndexChange, children }: { index: number; onIndexChange: (index: number) => void; children: ReactNode }) {
    const track = useRef<HTMLDivElement>(null);
    /** The slide a button or a key asked for, until the track is there. */
    const wanted = useRef<number | null>(null);
    const restTimer = useRef<number | undefined>(undefined);

    const jump = () => {
        if (track.current !== null && wanted.current !== null) {
            track.current.scrollLeft = wanted.current * slideWidth(track.current);
        }
    };

    // After a swipe the track is there already; after a button or a key it jumps, so the eye sees only what differs.
    // The browser finishes a swipe whatever is set meanwhile, and would end on another option, so the jump waits for that.
    useLayoutEffect(() => {
        const element = track.current;

        if (element === null || Math.round(element.scrollLeft / slideWidth(element)) === index) {
            wanted.current = null;

            return;
        }

        wanted.current = index;

        if (restTimer.current === undefined) {
            jump();
        }
    }, [index]);

    useEffect(() => () => window.clearTimeout(restTimer.current), []);

    const onScroll = (event: UIEvent<HTMLDivElement>) => {
        const { target, currentTarget: element } = event;

        if (target !== element) {
            return;
        }

        window.clearTimeout(restTimer.current);
        restTimer.current = undefined;

        if (wanted.current !== null && Math.abs(element.scrollLeft - wanted.current * slideWidth(element)) < 1) {
            wanted.current = null;

            return;
        }

        restTimer.current = window.setTimeout(() => {
            restTimer.current = undefined;
            jump();
        }, REST_MS);

        if (wanted.current === null) {
            onIndexChange(Math.round(element.scrollLeft / slideWidth(element)));
        }
    };

    return (
        <div ref={track} onScroll={onScroll} className="flex min-h-0 flex-1 snap-x snap-mandatory overflow-x-auto overflow-y-hidden overscroll-x-contain bg-app [scrollbar-width:none]" data-testid="option-viewer-track">
            {children}
        </div>
    );
}

function SlideContent({ slide: { option, attachment }, onKey, ...place }: Place & { slide: Slide; onKey: (key: TurnKey) => void }) {
    if (attachment === null) {
        return option.previewHtml === null ? <Message title="No picture for this option" /> : <div className="h-full overflow-y-auto p-6"><Prose html={option.previewHtml} className="mx-auto max-w-3xl" /></div>;
    }
    if (attachment.missing === true) {
        return <Unavailable />;
    }
    if (attachment.kind === 'report') {
        return <PageSlide attachment={attachment} onKey={onKey} {...place} />;
    }
    if (attachment.kind === 'image') {
        return <ImageSlide attachment={attachment} {...place} />;
    }

    return <div className="mx-auto flex h-full max-w-md flex-col justify-center p-4"><QuestionAttachment attachment={attachment} size="option" /></div>;
}

/** Follows the shown slide while this one is out of view, and tells where a person scrolls it to while it is the one shown. */
function useSharedPlace({ place, isShown, onPlace }: Place, scrollTo: (place: number) => void): (current: number) => void {
    useEffect(() => {
        if (!isShown) {
            scrollTo(place);
        }
    }, [place, isShown, scrollTo]);

    return (current) => {
        if (isShown) {
            onPlace(current);
        }
    };
}

/** How long after its load a page may take to report. An error page of the server never does. */
const REPORT_MS = 1500;

/** The notes script inside the page reports that it runs, its scroll place and the keys pressed in it, which Yak cannot read from a sandboxed frame. */
function PageSlide({ attachment, onKey, ...shared }: Place & { attachment: QuestionAttachmentData; onKey: (key: TurnKey) => void }) {
    const [frame, setFrame] = useState<HTMLIFrameElement | null>(null);
    const [isLoaded, setIsLoaded] = useState(false);
    const [isLate, setIsLate] = useState(false);
    const src = `${attachment.rawUrl}?notes=1`;
    const { isReady, scroll, scrollTo, onTurnKey } = useOutputFrame(frame, src);
    const follow = useCallback((place: number) => scrollTo(0, place), [scrollTo]);
    const report = useSharedPlace(shared, follow);

    // Only a new place counts. Becoming the shown slide is not one: a shorter page would pull the others up to its own end.
    useEffect(() => report(scroll.y), [scroll.y]); // oxlint-disable-line react-hooks/exhaustive-deps -- see above
    useEffect(() => onTurnKey(onKey), [onTurnKey, onKey]);
    useEffect(() => {
        if (!isLoaded) {
            return undefined;
        }

        const timer = window.setTimeout(() => setIsLate(true), REPORT_MS);

        return () => window.clearTimeout(timer);
    }, [isLoaded]);

    return (
        <>
            <iframe ref={setFrame} src={src} sandbox="allow-scripts" title={attachment.alt} onLoad={() => setIsLoaded(true)} className="block size-full border-0 bg-white" data-testid="option-viewer-page" />
            {!isReady && (isLate ? <div className="absolute inset-0 bg-app"><Unavailable /></div> : <Loading />)}
        </>
    );
}

/** An image as wide as it is, or as the screen when that is less; a press then shows it at its own size. */
function ImageSlide({ attachment, ...shared }: Place & { attachment: QuestionAttachmentData }) {
    const [state, setState] = useState<'loading' | 'shown' | 'failed'>('loading');
    const [isActualSize, setIsActualSize] = useState(false);
    const [canZoom, setCanZoom] = useState(false);
    const box = useRef<HTMLDivElement>(null);
    const image = useRef<HTMLImageElement>(null);
    const follow = useCallback((place: number) => void box.current?.scrollTo(box.current.scrollLeft, place), []);
    const report = useSharedPlace(shared, follow);

    useEffect(() => {
        const element = box.current;

        if (element === null) {
            return undefined;
        }

        const observer = new ResizeObserver(() => setCanZoom((image.current?.naturalWidth ?? 0) > element.clientWidth));
        observer.observe(element);

        return () => observer.disconnect();
    }, [state]);

    if (state === 'failed') {
        return <Unavailable />;
    }

    const isZoomed = canZoom && isActualSize;

    return (
        <>
            <div ref={box} tabIndex={0} role="region" aria-label={attachment.alt} onScroll={(event) => report(event.currentTarget.scrollTop)} className={cn('flex size-full overflow-auto', isZoomed && 'overscroll-x-contain')} data-testid="option-viewer-image">
                <button type="button" disabled={!canZoom} onClick={() => setIsActualSize(!isActualSize)} aria-label={isZoomed ? 'Fit to the screen' : 'Show at actual size'} className={cn('m-auto block', !isZoomed && 'max-w-full', canZoom && (isZoomed ? 'cursor-zoom-out' : 'cursor-zoom-in'))}>
                    <img ref={image} src={attachment.url} alt={attachment.alt} onLoad={() => setState('shown')} onError={() => setState('failed')} className={cn('block h-auto', isZoomed ? 'max-w-none' : 'max-w-full')} />
                </button>
            </div>
            {state === 'loading' && <Loading />}
        </>
    );
}

const Loading = () => <div className="pointer-events-none absolute inset-0 flex items-center justify-center bg-panel-2 text-[13px] text-muted motion-safe:animate-pulse" role="status">Loading the picture…</div>;

const Unavailable = () => <Message title="This picture is not available" icon={<ImageOff size={20} className="mb-1" aria-hidden />}>You can still pick this option.</Message>;

function Message({ title, icon, children }: { title: string; icon?: ReactNode; children?: ReactNode }) {
    return (
        <div className="flex h-full flex-col items-center justify-center gap-1 p-4 text-center text-[13px] text-muted">
            {icon}
            <span className="font-medium text-body">{title}</span>
            {children !== undefined && <span>{children}</span>}
        </div>
    );
}
