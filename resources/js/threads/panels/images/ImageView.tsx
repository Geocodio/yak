import { Button, cn } from '@geocodio/console-ui';
import { ExternalLink, Image as ImageIcon } from 'lucide-react';
import { useState } from 'react';
import type { FileScope } from '@/types/thread-files';
import { ImageNotice } from './ImageDiff';
import { ImageStage } from './ImageStage';
import { formatImageBytes, imageMeta, imageTypeOf, imageUrl } from './imageFiles';
import { useImageSource } from './useImageSource';

type Props = {
    threadId: string;
    scope: FileScope;
    repo: string | null;
    path: string;
    /** Given for an SVG, whose text can be shown instead of the picture. */
    onShowSource?: () => void;
};

/** An image opened in the file browser: centered on a checkerboard, with its type, size and a Fit / 1:1 switch. */
export function ImageView({ threadId, scope, repo, path, onShowSource }: Props) {
    const [zoom, setZoom] = useState<'fit' | 'actual'>('fit');
    const [size, setSize] = useState<[number, number] | null>(null);
    const url = imageUrl(threadId, { scope, path, repo });
    const source = useImageSource(url);
    const type = imageTypeOf(path) ?? '';

    return (
        <div className="flex min-h-0 flex-1 flex-col" data-testid="file-image-view">
            <div className="flex items-center gap-2 border-b border-hair bg-app px-3 py-2">
                <ImageIcon size={14} className="shrink-0 text-muted" aria-hidden />
                <code className="min-w-0 flex-1 truncate font-mono text-[12px]" data-testid="files-open-path">
                    {path}
                </code>
                {onShowSource !== undefined && (
                    <Button variant="secondary" className="h-[26px]" onClick={onShowSource} data-testid="file-image-show-source">
                        Show source
                    </Button>
                )}
                <div role="group" aria-label="Zoom" className="inline-flex gap-0.5 rounded-[7px] bg-panel-2 p-0.5">
                    {(['fit', 'actual'] as const).map((value) => (
                        <button key={value} type="button" aria-pressed={zoom === value} onClick={() => setZoom(value)} data-testid={`file-image-zoom-${value}`} className={cn('cursor-pointer rounded-[5px] px-2.5 py-[3px] text-[12px]', zoom === value ? 'bg-panel text-body shadow-sm' : 'text-muted')}>
                            {value === 'fit' ? 'Fit' : '1:1'}
                        </button>
                    ))}
                </div>
            </div>
            <div className="flex items-center gap-3 border-b border-hair px-3 py-1.5 font-mono text-[11.5px] text-muted">
                <span className="flex-1" data-testid="file-image-meta">
                    {source?.kind === 'ready' && size !== null ? imageMeta(type, null, { width: size[0], height: size[1], bytes: source.bytes }) : source?.kind === 'too_large' ? `${type} · ${formatImageBytes(source.size)}` : type}
                </span>
                <a href={url} target="_blank" rel="noreferrer" className="inline-flex items-center gap-1 font-sans text-[12px] text-accent-text no-underline hover:text-accent" data-testid="file-image-open-raw">
                    Open raw <ExternalLink size={12} aria-hidden />
                </a>
            </div>
            {source?.kind === 'ready' ? (
                <ImageStage src={source.src} zoom={zoom} width={size?.[0] ?? null} height={size?.[1] ?? null} onLoad={(width, height) => setSize([width, height])} className="min-h-0 flex-1" testId="file-image" />
            ) : source?.kind === 'loading' ? (
                <p className="p-3 text-[12.5px] text-muted">Loading image</p>
            ) : (
                source !== null && <ImageNotice source={source} url={url} />
            )}
        </div>
    );
}
