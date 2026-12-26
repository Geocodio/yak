import { ContextMenu } from '@base-ui/react/context-menu';
import { AppWindowMac } from 'lucide-react';
import { useRef, type ReactElement } from 'react';
import { canOpenPanes, phoneApp } from '@/lib/phoneApp';

export function openPaneWindow(threadId: string, pane: string): void {
    phoneApp()?.post({ type: 'openPane', threadId, pane });
}

/** Holding the button of a pane, or a secondary click on it, offers the pane in a window of its own. The button alone where the app has one window. */
export function PaneWindowMenu({ threadId, pane, label, onOpened, children }: { threadId: string; pane: string; label: string; /** Runs after the pane went to its window. */ onOpened: () => void; children: ReactElement }) {
    const isOpen = useRef(false);

    if (!canOpenPanes()) {
        return children;
    }

    return (
        <ContextMenu.Root onOpenChange={(open) => { isOpen.current = open; }}>
            <ContextMenu.Trigger
                render={children}
                className="[-webkit-touch-callout:none] select-none"
                // The finger that held the button lifts over it, which is not a press of the button.
                onClickCapture={(event) => {
                    if (isOpen.current) {
                        event.preventDefault();
                        event.stopPropagation();
                    }
                }}
            />
            <ContextMenu.Portal>
                <ContextMenu.Positioner className="z-50 outline-none">
                    <ContextMenu.Popup className="ui-floating min-w-[180px] rounded-card border border-hair bg-panel p-1 shadow-overlay outline-none">
                        <ContextMenu.Item
                            onClick={() => {
                                openPaneWindow(threadId, pane);
                                onOpened();
                            }}
                            className="flex min-h-11 cursor-default items-center gap-2 rounded-control px-2.5 text-[13px] text-body outline-none select-none data-[highlighted]:bg-panel-2"
                            data-testid={`pane-window-open-${pane}`}
                        >
                            <AppWindowMac size={14} aria-hidden />
                            Open {label} in its own window
                        </ContextMenu.Item>
                    </ContextMenu.Popup>
                </ContextMenu.Positioner>
            </ContextMenu.Portal>
        </ContextMenu.Root>
    );
}
