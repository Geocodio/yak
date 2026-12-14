import { Link } from '@inertiajs/react';
import { ArrowLeft, ExternalLink, X } from 'lucide-react';
import { PublicRepoBadge } from '@/components/repositories/PublicRepoBadge';
import { usePublicRepoLimits } from '@/threads/usePublicRepoLimits';
import { ThreadPresence } from '@/components/threads/people/ThreadPresence';
import { ChildMark, SiblingTabs } from '@/components/threads/stack/SiblingTabs';
import { show } from '@/routes/threads';
import { tellPanelHost } from '@/threads/dock/PanelFrameBridge';
import type { PersonRef } from '@/types/people';
import type { StackData } from '@/types/stack';
import type { ThreadData } from '@/types/threads';

type Props = {
    thread: ThreadData;
    stack: StackData | null;
    parentTitle: string | null;
    /** Who works with the sub-thread directly since somebody took it over. */
    takenOver: string | null;
    /** Closes the open output and shows the conversation; null while no output is open. */
    onBack: (() => void) | null;
    following: number | null;
    onFollow: (person: PersonRef) => void;
};

/** The header of a thread page shown in the frame of the side panel: title, people, where it belongs or the way back from an output, siblings, and the way out. */
export function PanelFrameHeader({ thread, stack, parentTitle, takenOver, onBack, following, onFollow }: Props) {
    const own = stack?.children.find((child) => child.id === thread.id);

    return (
        <header className="shrink-0 border-b border-hair bg-panel" data-testid="panel-frame-header">
            <div className="flex min-w-0 items-center gap-2 px-3 pt-2.5">
                {own !== undefined && stack !== null && <ChildMark child={own} stack={stack} />}
                <h1 className="m-0 min-w-0 flex-1 truncate text-[14px] font-semibold text-body" title={thread.title} data-testid="thread-title">
                    {thread.title}
                </h1>
                {usePublicRepoLimits() !== undefined && <PublicRepoBadge />}
                <ThreadPresence thread={thread} following={following} onFollow={onFollow} />
                <Link href={show.url(thread.id)} data-testid="panel-frame-open-page" className="inline-flex h-7 shrink-0 items-center gap-1.5 rounded-[7px] px-2 text-[12.5px] text-body no-underline hover:bg-panel-2">
                    <ExternalLink size={13} aria-hidden />
                    Open as page
                </Link>
                <button
                    type="button"
                    onClick={() => tellPanelHost({ source: 'yak-panel-frame', type: 'close' })}
                    aria-label="Close the side panel"
                    className="inline-flex size-7 shrink-0 cursor-pointer items-center justify-center rounded-[7px] text-muted hover:bg-panel-2 hover:text-body"
                    data-testid="panel-frame-close"
                >
                    <X size={14} aria-hidden />
                </button>
            </div>
            {onBack !== null ? (
                <button type="button" onClick={onBack} className="mx-1.5 inline-flex h-7 cursor-pointer items-center gap-1.5 rounded-[7px] px-1.5 text-[12.5px] text-accent-text hover:bg-panel-2" data-testid="panel-frame-back">
                    <ArrowLeft size={13} aria-hidden />
                    Back to the conversation
                </button>
            ) : (
                parentTitle !== null && <p className="m-0 h-7 truncate px-3 text-[12px] leading-7 text-muted">{takenOver !== null && `${takenOver}. `}Part of {parentTitle}</p>
            )}
            <SiblingTabs stack={stack} currentId={thread.id} isInFrame />
        </header>
    );
}
