import { FileText } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import { SharedFileThumb } from '@/components/threads/files/SharedFileThumb';
import { raw } from '@/routes/shared-files';
import type { SharedFile } from '@/types/threads';

/** The page is drawn at this size and scaled down, so a small picture looks like the page and not like a phone. */
const PAGE = { width: 1200, height: 750 };
const WIDTH = 144;

/**
 * The small picture of a page: the page itself in a frame that may do nothing. The empty sandbox runs no script and no
 * form in it, and `still` ends its animations. The frame is only there while its place in the row can be seen.
 * shortcut: a page that draws itself with a script shows without that part, until pictures are made on the server.
 */
export function PageThumb({ file, version }: { file: SharedFile; version: number }) {
    const box = useRef<HTMLSpanElement>(null);
    const [isSeen, setIsSeen] = useState(false);

    useEffect(() => {
        const observer = new IntersectionObserver(([entry]) => setIsSeen(entry.isIntersecting));
        observer.observe(box.current!);

        return () => observer.disconnect();
    }, []);

    return (
        <span ref={box} aria-hidden inert className="pointer-events-none relative flex aspect-[8/5] w-full items-center justify-center overflow-hidden rounded-[6px] border border-hair bg-panel-2 text-muted">
            {file.page?.isGone === true ? <FileText size={18} /> : file.kind === 'image' ? (
                <img src={file.url} alt="" loading="lazy" className="size-full object-cover" />
            ) : file.kind !== 'report' ? <SharedFileThumb file={file} /> : isSeen && (
                <iframe src={raw.url({ publicId: file.id }, { query: { version, still: 1 } })} sandbox="" loading="lazy" referrerPolicy="same-origin" tabIndex={-1} title="" className="absolute top-0 left-0 origin-top-left border-0 bg-white" style={{ ...PAGE, transform: `scale(${WIDTH / PAGE.width})` }} data-testid="page-thumb-frame" />
            )}
        </span>
    );
}
