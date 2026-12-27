import { Button } from '@geocodio/console-ui';
import { ArrowLeft, MessageSquare, WifiOff } from 'lucide-react';
import type { ReactNode } from 'react';
import { phoneApp } from '@/lib/phoneApp';
import { show } from '@/routes/threads';

const closeWindow = () => phoneApp()?.post({ type: 'closeWindow' });
export const openThreadInMain = (threadId: string) => phoneApp()?.post({ type: 'openInMain', path: show.url(threadId) });

type HeaderProps = {
    threadId: string;
    title: string;
    /** The name of the view that shows now. */
    label: string;
    /** Goes back to the pane of this window; null while it shows. */
    back: { label: string; onBack: () => void } | null;
    isOffline: boolean;
};

/** The top of a pane's window: which pane of which thread this is, and the way to the whole thread. */
export function PaneWindowHeader({ threadId, title, label, back, isOffline }: HeaderProps) {
    return (
        <header className="shrink-0 border-b border-hair bg-panel" data-testid="pane-window-header">
            <div className="flex min-h-14 min-w-0 items-center gap-3 px-4">
                {back !== null && (
                    <button type="button" onClick={back.onBack} className="-ml-2 inline-flex h-11 shrink-0 cursor-pointer items-center gap-1.5 rounded-[8px] px-2 text-[13px] text-muted hover:bg-panel-2 hover:text-body" data-testid="pane-window-back">
                        <ArrowLeft size={14} aria-hidden />
                        {back.label}
                    </button>
                )}
                <h1 className="m-0 flex min-w-0 flex-1 items-baseline gap-2 text-[15px] leading-6 font-semibold text-body">
                    <span className="shrink-0">{label}</span>
                    <span className="truncate text-[13px] font-normal text-muted" title={title} data-testid="thread-title">{title}</span>
                </h1>
                <button type="button" onClick={() => openThreadInMain(threadId)} className="-mr-2 inline-flex h-11 shrink-0 cursor-pointer items-center gap-1.5 rounded-[8px] px-3 text-[13px] font-medium text-body hover:bg-panel-2" data-testid="pane-window-open-thread">
                    <MessageSquare size={14} aria-hidden />
                    Open thread
                </button>
            </div>
            {isOffline && (
                <p role="status" className="m-0 flex items-center gap-2 border-t border-hair bg-panel-2 px-4 py-2 text-[13px] text-body" data-testid="pane-window-offline">
                    <WifiOff size={14} className="shrink-0 text-muted" aria-hidden />
                    No connection. Showing what was loaded.
                </p>
            )}
        </header>
    );
}

function Message({ title, text, testId, children }: { title: string; text: string; testId: string; children: ReactNode }) {
    return (
        <div className="grid min-h-0 flex-1 place-items-center overflow-y-auto p-6" data-testid={testId}>
            <div className="flex max-w-[360px] flex-col items-center gap-2 text-center">
                <h2 className="m-0 text-[17px] font-semibold text-body">{title}</h2>
                <p className="m-0 text-[14px] leading-5 text-muted">{text}</p>
                <div className="mt-3 flex flex-wrap justify-center gap-2">{children}</div>
            </div>
        </div>
    );
}

/** The thread does not have this pane now, such as the terminal of a closed thread. */
export function PaneWindowEmpty({ threadId, label }: { threadId: string; label: string }) {
    return (
        <Message title={`This thread has no ${label.toLowerCase()}`} text="It can come back when the thread goes on." testId="pane-window-empty">
            <Button variant="primary" onClick={() => openThreadInMain(threadId)}>Open thread</Button>
            <Button onClick={closeWindow}>Close window</Button>
        </Message>
    );
}

/** The thread was deleted while its pane was open. */
export function PaneWindowGone() {
    return (
        <Message title="This thread is gone" text="Somebody deleted it, so there is nothing to show in this window." testId="pane-window-gone">
            <Button variant="primary" onClick={closeWindow}>Close window</Button>
        </Message>
    );
}
