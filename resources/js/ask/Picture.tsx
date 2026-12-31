import { cn } from '@geocodio/console-ui';
import { ImageOff, Maximize2 } from 'lucide-react';
import { useEffect, useState } from 'react';
import { MediaLightbox } from '@/components/tasks/MediaLightbox';
import { useLookRevision } from '@/look/lookStore';
import { show } from '@/routes/ask/pictures';
import type { AskPicture } from '@/types/ask';
import { Trail } from './AskLandscape';
import { paintedDrawing } from './pictures';

/** A drawing is painted here in the colors of the look, so it changes with the look; a screenshot is a file. */
function usePictureUrl({ id, isDrawing, width, height }: AskPicture, attempt: number): string | 'failed' | null {
    const look = useLookRevision();
    const [url, setUrl] = useState<string | 'failed' | null>(null);

    useEffect(() => {
        if (!isDrawing) {
            return;
        }
        let made: string | null = null;
        let isCurrent = true;
        paintedDrawing({ id, width, height }).then((blob) => {
            if (isCurrent) {
                made = URL.createObjectURL(blob);
                setUrl(made);
            }
        }).catch(() => isCurrent && setUrl('failed'));

        return () => {
            isCurrent = false;

            if (made !== null) {
                URL.revokeObjectURL(made);
            }
        };
    }, [id, isDrawing, width, height, look, attempt]);

    return isDrawing ? url : show.url(id, attempt === 0 ? undefined : { query: { attempt } });
}

/** The picture beside a line that goes along to a thread. */
export function PictureThumb({ picture }: { picture: AskPicture }) {
    const url = usePictureUrl(picture, 0);

    return <Thumb url={url === 'failed' ? null : url} isWhole={picture.isDrawing} />;
}

export function Thumb({ url, isWhole = false }: { url: string | null; /** Shows all of it, and not only its top. */ isWhole?: boolean }) {
    return <span className="ask-thumb block h-[58px] w-[92px] shrink-0 overflow-hidden rounded-[7px] border border-hair bg-panel">{url !== null && <img src={url} alt="" className={cn('size-full', isWhole ? 'object-contain' : 'object-cover object-top')} />}</span>;
}

/** A picture in an answer. It has its place before it is there, and opens large on a click. */
export function Picture({ picture }: { picture: AskPicture }) {
    const [attempt, setAttempt] = useState(0);
    const [state, setState] = useState<'waiting' | 'shown' | 'failed'>('waiting');
    const [isLarge, setIsLarge] = useState(false);
    const url = usePictureUrl(picture, attempt);

    if (state === 'failed' || url === 'failed') {
        return (
            <p role="status" className="my-3.5 flex items-center gap-2.5 rounded-xl border border-hair bg-panel px-4 py-3 text-[13px] text-muted" data-testid="ask-picture-failed">
                <ImageOff size={14} className="shrink-0" aria-hidden="true" />
                <span className="min-w-0">The picture “{picture.title}” did not load.</span>
                <button type="button" className="ml-auto shrink-0 cursor-pointer rounded-[3px] underline decoration-hair-strong underline-offset-[3px] hover:text-body max-lg:min-h-10" onClick={() => { setState('waiting'); setAttempt(attempt + 1); }}>Try again</button>
            </p>
        );
    }

    return (
        <figure className="ask-picture my-3.5" data-testid="ask-picture" data-state={state}>
            <button type="button" aria-label={`Enlarge: ${picture.title}`} disabled={state !== 'shown'} onClick={() => setIsLarge(true)} className="group relative block w-full cursor-zoom-in overflow-hidden rounded-xl border border-hair bg-panel disabled:cursor-default" style={{ aspectRatio: `${picture.width} / ${picture.height}`, maxHeight: '26rem' }}>
                {state === 'waiting' && <span className="absolute inset-0 grid content-center justify-items-center" role="status" aria-label="The picture loads"><span className="w-3/5"><Trail /></span></span>}
                {url !== null && <img key={url} src={url} alt={picture.title} onLoad={() => setState('shown')} onError={() => setState('failed')} className={cn('size-full transition-opacity duration-300 motion-reduce:transition-none', picture.isDrawing ? 'object-contain' : 'object-cover object-top', state === 'waiting' && 'opacity-0')} />}
                {state === 'shown' && <span className="absolute right-2.5 bottom-2.5 grid size-[30px] place-items-center rounded-lg border border-hair bg-panel text-muted opacity-0 transition-opacity group-hover:opacity-100 group-focus-visible:opacity-100 motion-reduce:transition-none" aria-hidden="true"><Maximize2 size={14} /></span>}
            </button>
            <figcaption className="mt-1.5 text-[12.5px] leading-snug text-muted">{picture.title}</figcaption>
            {isLarge && url !== null && <MediaLightbox media={[{ id: picture.id, kind: 'image', url, thumbUrl: null, caption: picture.title, downloadUrl: url, downloadName: `${picture.title}.${picture.isDrawing ? 'svg' : 'webp'}` }]} index={0} onIndexChange={() => undefined} onOpenChange={setIsLarge} />}
        </figure>
    );
}
