import { cn } from '@geocodio/console-ui';
import type { ReactNode } from 'react';
import { isTinyImage } from './imageFiles';

/** The checkerboard that images sit on, so transparency shows. */
export const CHECKERBOARD = 'checkerboard';

type Props = {
    src: string;
    /** `fit` fills the box and scales tiny images up with hard pixel edges; `actual` shows one image pixel per screen pixel. */
    zoom: 'fit' | 'actual';
    width: number | null;
    height: number | null;
    onLoad: (width: number, height: number) => void;
    className?: string;
    testId?: string;
    children?: ReactNode;
};

export function ImageStage({ src, zoom, width, height, onLoad, className, testId, children }: Props) {
    const isTiny = width !== null && height !== null && isTinyImage(width, height);

    return (
        <div className={cn(CHECKERBOARD, 'relative flex items-center justify-center overflow-auto', className)} data-testid={testId}>
            <img
                src={src}
                alt=""
                draggable={false}
                onLoad={(event) => onLoad(event.currentTarget.naturalWidth, event.currentTarget.naturalHeight)}
                className={cn('shrink-0', zoom === 'fit' ? 'size-full object-contain p-4' : 'max-w-none')}
                style={{ imageRendering: zoom === 'fit' && isTiny ? 'pixelated' : undefined, width: zoom === 'actual' && width !== null ? width : undefined, height: zoom === 'actual' && height !== null ? height : undefined }}
            />
            {children}
        </div>
    );
}
