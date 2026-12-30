import { cn } from '@geocodio/console-ui';
import { Loader2 } from 'lucide-react';
import { useCallback, useEffect, useState } from 'react';
import { SharedFileThumb } from '@/components/threads/files/SharedFileThumb';
import { useElementWidth } from '@/lib/useElementWidth';
import { raw } from '@/routes/shared-files';
import { currentVersion } from '@/threads/output/outputTargets';
import { DESIGN_WIDTH } from '@/threads/output/pageScale';
import { useOutputFrame } from '@/threads/output/useOutputFrame';
import { usePageLoad } from '@/threads/output/usePageLoad';
import type { SharedFile } from '@/types/threads';

/**
 * A small live picture of a design: the page itself, laid out as on a desktop and scaled down. It takes no pointer and
 * no focus, and it is only there while it can be seen, so a long conversation does not keep every page running.
 */
export function DesignPicture({ file }: { file: SharedFile }) {
    const [measure, width] = useElementWidth<HTMLSpanElement>();
    const [box, setBox] = useState<HTMLSpanElement | null>(null);
    const [isSeen, setIsSeen] = useState(false);

    useEffect(() => {
        if (box === null) {
            return;
        }

        const observer = new IntersectionObserver(([entry]) => setIsSeen(entry.isIntersecting));
        observer.observe(box);

        return () => observer.disconnect();
    }, [box]);
    const attach = useCallback((element: HTMLSpanElement | null) => {
        setBox(element);

        return measure(element);
    }, [measure]);

    return (
        <span ref={attach} aria-hidden inert className="pointer-events-none absolute inset-0 flex items-center justify-center overflow-hidden text-[12px] text-muted">
            {file.kind !== 'report' ? <SharedFileThumb file={file} /> : isSeen && width !== null && <LivePage key={currentVersion(file)} file={file} scale={width / DESIGN_WIDTH} />}
        </span>
    );
}

function LivePage({ file, scale }: { file: SharedFile; scale: number }) {
    const [frame, setFrame] = useState<HTMLIFrameElement | null>(null);
    const src = raw.url({ publicId: file.id }, { query: { notes: 1, version: currentVersion(file) } });
    const { isReady } = useOutputFrame(frame, src);
    const { state, markReady, checkLoad } = usePageLoad();
    useEffect(() => markReady(isReady), [isReady, markReady]);

    return (
        <>
            <iframe
                ref={setFrame}
                src={src}
                sandbox="allow-scripts"
                referrerPolicy="same-origin"
                tabIndex={-1}
                title=""
                onLoad={checkLoad}
                className={cn('absolute top-0 left-0 aspect-[8/5] origin-top-left border-0 bg-white transition-opacity duration-200 motion-reduce:transition-none', state !== 'ready' && 'opacity-0')}
                style={{ width: DESIGN_WIDTH, transform: `scale(${scale})` }}
                data-testid="design-picture-frame"
            />
            {state === 'loading' && <Loader2 size={14} className="animate-spin" />}
            {state === 'failed' && <span className="px-3 text-center" data-testid="design-picture-failed">No picture. Open it to see the page.</span>}
        </>
    );
}
