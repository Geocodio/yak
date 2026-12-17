import { cn } from '@geocodio/console-ui';
import { ExternalLink } from 'lucide-react';
import { useEffect, useState, type CSSProperties } from 'react';
import type { ThreadDiffFile } from '@/types/thread-changes';
import { CHECKERBOARD, ImageStage } from './ImageStage';
import { formatImageBytes, imageMeta, imageTypeOf, imageUrl, isTinyImage, type ImageFacts } from './imageFiles';
import { useImageSource, type ImageSource } from './useImageSource';

type Mode = 'side' | 'swipe' | 'onion';
type Side = 'before' | 'after';
type Size = [number, number];

const MODES: { id: Mode; label: string }[] = [
    { id: 'side', label: 'Side by side' },
    { id: 'swipe', label: 'Swipe' },
    { id: 'onion', label: 'Onion skin' },
];

type Props = {
    file: ThreadDiffFile;
    threadId: string;
    /** Reports the header's meta line once every side that exists has loaded. */
    onMeta: (meta: string | null) => void;
};

/** The body of a changed image's card: one picture for an added or deleted file, three ways to compare for a changed one. */
export function ImageDiff({ file, threadId, onMeta }: Props) {
    const [mode, setMode] = useState<Mode>('side');
    const [swipe, setSwipe] = useState(50);
    const [onion, setOnion] = useState(50);
    const [sizes, setSizes] = useState<Partial<Record<Side, Size>>>({});
    const address = (side: Side) => imageUrl(threadId, { scope: 'repo', path: side === 'before' ? (file.oldPath ?? file.path) : file.path, repo: file.repo, side });
    const beforeUrl = file.status === 'added' ? null : address('before');
    const afterUrl = file.status === 'deleted' ? null : address('after');
    const before = useImageSource(beforeUrl);
    const after = useImageSource(afterUrl);
    const type = imageTypeOf(file.path) ?? '';

    const factsOf = (source: ImageSource | null, side: Side): ImageFacts | null => (source?.kind === 'ready' && sizes[side] !== undefined ? { width: sizes[side][0], height: sizes[side][1], bytes: source.bytes } : null);
    const beforeFacts = factsOf(before, 'before');
    const afterFacts = factsOf(after, 'after');
    const isComplete = (before === null || beforeFacts !== null) && (after === null || afterFacts !== null);
    const meta = isComplete ? imageMeta(type, beforeFacts, afterFacts) : null;

    useEffect(() => onMeta(meta), [meta, onMeta]);

    const blocked = [
        { source: before, url: beforeUrl },
        { source: after, url: afterUrl },
    ].find((entry) => entry.source !== null && entry.source.kind !== 'ready' && entry.source.kind !== 'loading');

    if (blocked !== undefined) {
        return <ImageNotice source={blocked.source!} url={blocked.url!} />;
    }

    const loaded = (side: Side) => (width: number, height: number) => setSizes((current) => (current[side]?.[0] === width && current[side]?.[1] === height ? current : { ...current, [side]: [width, height] }));
    if (before?.kind === 'loading' || after?.kind === 'loading') {
        return <p className="p-3 font-sans text-[12.5px] text-muted" data-testid="image-diff-loading">Loading image</p>;
    }

    const beforeSource = before?.kind === 'ready' ? before : null;
    const afterSource = after?.kind === 'ready' ? after : null;
    const reference = sizes.after ?? sizes.before;
    const pixelated = reference !== undefined && isTinyImage(reference[0], reference[1]) ? 'pixelated' : undefined;

    return (
        <div className="flex flex-col gap-3 p-3 font-sans" data-testid="image-diff" data-mode={beforeSource !== null && afterSource !== null ? mode : 'single'}>
            {beforeSource !== null && afterSource !== null && (
                <div role="group" aria-label="Compare" className="inline-flex w-fit gap-0.5 rounded-[7px] bg-panel-2 p-0.5">
                    {MODES.map((entry) => (
                        <button key={entry.id} type="button" aria-pressed={mode === entry.id} onClick={() => setMode(entry.id)} data-testid={`image-mode-${entry.id}`} className={cn('cursor-pointer rounded-[5px] px-2.5 py-[3px] text-[12px]', mode === entry.id ? 'bg-panel text-body shadow-sm' : 'text-muted')}>
                            {entry.label}
                        </button>
                    ))}
                </div>
            )}
            {(beforeSource === null || afterSource === null || mode === 'side') && (
                <div className="flex gap-3">
                    {beforeSource !== null && <Figure side="before" source={beforeSource} size={sizes.before} onLoad={loaded('before')} />}
                    {afterSource !== null && <Figure side="after" source={afterSource} size={sizes.after} onLoad={loaded('after')} />}
                </div>
            )}
            {beforeSource !== null && afterSource !== null && mode === 'swipe' && (
                <>
                    <div className={cn(CHECKERBOARD, 'relative h-[248px] overflow-hidden rounded-[6px] border border-hair')} data-testid="image-swipe">
                        <Layer src={beforeSource.src} pixelated={pixelated} onLoad={loaded('before')} />
                        <Layer src={afterSource.src} pixelated={pixelated} onLoad={loaded('after')} style={{ clipPath: `inset(0 0 0 ${swipe}%)` }} />
                        <span className="absolute inset-y-0 w-0.5 -translate-x-1/2 bg-accent" style={{ left: `${swipe}%` }} aria-hidden />
                        <span className="absolute top-1/2 size-[22px] -translate-x-1/2 -translate-y-1/2 rounded-full border-2 border-accent bg-panel" style={{ left: `${swipe}%` }} aria-hidden />
                        <Tag side="before" className="absolute left-2 top-2" />
                        <Tag side="after" className="absolute right-2 top-2" />
                    </div>
                    <input type="range" min={0} max={100} value={swipe} onChange={(event) => setSwipe(Number(event.target.value))} aria-label="Swipe position" className="w-full accent-accent" data-testid="image-swipe-range" />
                </>
            )}
            {beforeSource !== null && afterSource !== null && mode === 'onion' && (
                <>
                    <div className={cn(CHECKERBOARD, 'relative h-[248px] overflow-hidden rounded-[6px] border border-hair')} data-testid="image-onion">
                        <Layer src={beforeSource.src} pixelated={pixelated} onLoad={loaded('before')} />
                        <Layer src={afterSource.src} pixelated={pixelated} onLoad={loaded('after')} style={{ opacity: onion / 100 }} />
                    </div>
                    <div className="flex items-center gap-2.5 text-[12px]">
                        <span className="font-medium text-fail">Before</span>
                        <input type="range" min={0} max={100} value={onion} onChange={(event) => setOnion(Number(event.target.value))} aria-label="After opacity" className="flex-1 accent-accent" data-testid="image-onion-range" />
                        <span className="font-medium text-ok">After</span>
                        <span className="w-9 text-right font-mono text-muted">{onion}%</span>
                    </div>
                </>
            )}
        </div>
    );
}

function Layer({ src, pixelated, onLoad, style }: { src: string; pixelated?: 'pixelated'; onLoad: (width: number, height: number) => void; style?: CSSProperties }) {
    return <img src={src} alt="" draggable={false} onLoad={(event) => onLoad(event.currentTarget.naturalWidth, event.currentTarget.naturalHeight)} className="absolute inset-0 size-full object-contain p-4" style={{ imageRendering: pixelated, ...style }} />;
}

function Tag({ side, className }: { side: Side; className?: string }) {
    return <span className={cn('rounded-[5px] px-1.5 py-px text-[11px] font-medium', side === 'before' ? 'bg-fail-soft text-fail' : 'bg-ok-soft text-ok', className)}>{side === 'before' ? 'Before' : 'After'}</span>;
}

function Figure({ side, source, size, onLoad }: { side: Side; source: Extract<ImageSource, { kind: 'ready' }>; size: Size | undefined; onLoad: (width: number, height: number) => void }) {
    return (
        <figure className="m-0 flex min-w-0 flex-1 flex-col gap-1.5" data-testid={`image-${side}`}>
            <ImageStage src={source.src} zoom="fit" width={size?.[0] ?? null} height={size?.[1] ?? null} onLoad={onLoad} className={cn('h-[220px] rounded-[6px] border', side === 'before' ? 'border-fail' : 'border-ok')} />
            <figcaption className="flex gap-2 font-mono text-[11.5px] text-muted">
                <span className={cn('font-medium', side === 'before' ? 'text-fail' : 'text-ok')}>{side === 'before' ? 'Before' : 'After'}</span>
                {size !== undefined && (
                    <span>
                        {size[0]}×{size[1]} · {formatImageBytes(source.bytes)}
                    </span>
                )}
            </figcaption>
        </figure>
    );
}

/** What stands in for an image that cannot be shown. */
export function ImageNotice({ source, url }: { source: ImageSource; url: string }) {
    const text = { too_large: 'Image too large to preview', waking: 'Waking the sandbox', missing: 'The image is not in the sandbox', error: 'The image could not be loaded', loading: '', ready: '' }[source.kind];

    return (
        <p className="flex items-center gap-3 p-3 font-sans text-[12.5px] text-muted" data-testid={`image-${source.kind}`}>
            <span className="flex-1">
                {text}
                {source.kind === 'too_large' && ` (${formatImageBytes(source.size)})`}
            </span>
            {source.kind === 'too_large' && (
                <a href={url} target="_blank" rel="noreferrer" className="inline-flex items-center gap-1 text-accent-text no-underline hover:text-accent" data-testid="image-open-raw">
                    Open raw <ExternalLink size={12} aria-hidden />
                </a>
            )}
        </p>
    );
}
