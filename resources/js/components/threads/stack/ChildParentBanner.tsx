import { Link } from '@inertiajs/react';
import { show } from '@/routes/threads';
import type { ThreadPageData } from '@/types/threads';

/** The main thread of a sub-thread, on the phone app's page: there the header that says it elsewhere is native. */
export function ChildParentBanner({ thread, parent }: { thread: ThreadPageData['thread']; parent: ThreadPageData['stackParent'] }) {
    if (thread.parentThreadId === null || parent === null) {
        return null;
    }

    return (
        <p data-testid="child-parent-banner" className="m-0 shrink-0 truncate border-b border-hair px-4 py-2 text-[12.5px] text-muted sm:px-8">
            Part of <Link href={show.url(parent.id)} className="font-medium text-accent-text hover:underline">{parent.title}</Link>
        </p>
    );
}
