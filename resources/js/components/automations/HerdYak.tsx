import { cn } from '@geocodio/console-ui';
import { useEffect, useRef, useState } from 'react';
import type { YakKind } from './herd';

/** The stills and the moves of the herd, by file name. The sources are in docs/brand/source. */
const FILES = import.meta.glob<string>('../../../media/herd/*.webp', { eager: true, query: '?url', import: 'default' });
const fileOf = (name: string): string => FILES[`../../../media/herd/${name}.webp`];

const moves = new Map<YakKind, Promise<Blob>>();

/** The move of a yak, fetched the first time somebody points at it. A move that failed loads again the next time. */
function loadMove(kind: YakKind): Promise<Blob> {
    const known = moves.get(kind);

    if (known !== undefined) {
        return known;
    }
    const loading = fetch(fileOf(`${kind}-move`)).then((response) => (response.ok ? response.blob() : Promise.reject(new Error(`HTTP ${response.status}`))));
    moves.set(kind, loading);
    loading.catch(() => moves.delete(kind));

    return loading;
}

/**
 * A yak of the herd, as decoration. It plays its move once when somebody points at it, or at the link or button around it.
 * Each play gets an address of its own, because a browser does not start an animated picture again at the same address.
 */
export function HerdYak({ kind, className }: { kind: YakKind; className?: string }) {
    const imageRef = useRef<HTMLImageElement>(null);
    const [play, setPlay] = useState<{ kind: YakKind; url: string } | null>(null);

    useEffect(() => {
        const image = imageRef.current;
        const target = image?.closest('a, button') ?? image;
        let isGone = false;
        const move = () => {
            if (window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
                return;
            }
            loadMove(kind).then((blob) => {
                if (!isGone) {
                    setPlay({ kind, url: URL.createObjectURL(blob) });
                }
            }, () => undefined);
        };
        target?.addEventListener('pointerenter', move);

        return () => {
            isGone = true;
            target?.removeEventListener('pointerenter', move);
        };
    }, [kind]);

    useEffect(() => (play === null ? undefined : () => URL.revokeObjectURL(play.url)), [play]);

    return <img ref={imageRef} src={play?.kind === kind ? play.url : fileOf(kind)} alt="" width={300} height={340} draggable={false} className={cn('select-none', className)} data-testid="herd-yak" data-kind={kind} data-moving={play?.kind === kind || undefined} />;
}
