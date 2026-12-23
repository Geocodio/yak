import { cn } from '@geocodio/console-ui';
import { useState } from 'react';
import { MediaLightbox } from '@/components/tasks/MediaLightbox';
import type { StepImage } from './types';

const MAX_HEIGHT = 320;

function StepPicture({ image, label, onOpen }: { image: StepImage; label: string; onOpen: () => void }) {
    const [state, setState] = useState<'loading' | 'shown' | 'failed'>('loading');

    if (state === 'failed') {
        return <p className="m-0 text-[12px] text-muted">This image is no longer available.</p>;
    }

    return (
        <button
            type="button"
            onClick={onOpen}
            aria-label={`Open ${label} full size`}
            aria-busy={state === 'loading'}
            // The size is known before the image loads, so the thread does not jump when it arrives.
            style={{ width: Math.min(image.width, (MAX_HEIGHT * image.width) / image.height), aspectRatio: `${image.width} / ${image.height}` }}
            className={cn('max-w-full cursor-zoom-in overflow-hidden rounded-[6px]', state === 'loading' && 'animate-pulse bg-panel motion-reduce:animate-none')}
            data-testid="step-image"
        >
            <img src={image.url} alt={label} className="block size-full object-contain" onLoad={() => setState('shown')} onError={() => setState('failed')} />
        </button>
    );
}

/** The images a tool returned to Claude, at reading size. A click opens them full size. */
export function StepImages({ images, label }: { images: StepImage[]; label: string }) {
    const [openIndex, setOpenIndex] = useState<number | null>(null);

    return (
        <div className="flex flex-col items-center gap-2.5 border-t border-hair bg-panel-2 p-3" data-testid="step-images">
            {images.map((image, index) => (
                <StepPicture key={`${index}:${image.url}`} image={image} label={label} onOpen={() => setOpenIndex(index)} />
            ))}
            <MediaLightbox
                media={openIndex === null ? null : images.map((image, index) => ({ id: index, kind: 'image', url: image.url, thumbUrl: null, caption: label }))}
                index={openIndex ?? 0}
                onOpenChange={(isOpen) => !isOpen && setOpenIndex(null)}
                onIndexChange={setOpenIndex}
            />
        </div>
    );
}
