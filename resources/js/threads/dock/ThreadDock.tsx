import { Tooltip, cn } from '@geocodio/console-ui';
import { AppWindow, Bot, ChevronLeft, ChevronRight, Files, ScanSearch, Terminal, type LucideIcon } from 'lucide-react';
import { useCallback, useEffect, useRef, useState, type ReactNode } from 'react';
import { flushSync } from 'react-dom';
import { createPortal } from 'react-dom';
import type { Panel, PanelProps } from '@/threads/panels';
import { NotesTray } from '@/threads/notes/NotesTray';
import { useMultiplayer } from '@/threads/presence/threadPresence';
import { FollowChip } from '@/threads/panels/preview/FollowChip';
import { PaneWindowMenu } from '@/threads/window/PaneWindowMenu';
import { REST_MILLISECONDS, warmsOnRest, warmThread } from '@/threads/dock/warmOnRest';
import { isWithoutRepository } from '@/threads/workspaceRepository';
import type { ThreadData } from '@/types/threads';

const ICONS: Record<string, LucideIcon> = { preview: AppWindow, files: Files, terminal: Terminal, agents: Bot, review: ScanSearch };

type TogglesProps = {
    thread: ThreadData;
    panels: Panel[];
    active: Panel | null;
    diff: PanelProps['diff'];
    /** The pull request button beside the views says much, so their names wait for a wider header. */
    isTight?: boolean;
    onSelect: (id: string | null) => void;
};

/** The header's view switcher: segmented buttons that open and close dock views; the open view renders through `ThreadDockPanel`. */
export function ThreadDockToggles({ thread, panels, active, diff, isTight = false, onSelect }: TogglesProps) {
    const restTimer = useRef<ReturnType<typeof setTimeout> | null>(null);
    const cancelRest = () => {
        if (restTimer.current !== null) {
            clearTimeout(restTimer.current);
            restTimer.current = null;
        }
    };
    const startRest = () => {
        cancelRest();
        restTimer.current = setTimeout(() => warmThread(thread.id), REST_MILLISECONDS);
    };
    useEffect(() => cancelRest, []);

    if (panels.length === 0) {
        return null;
    }

    return (
        <div role="group" aria-label="Views" className="hidden shrink-0 gap-0.5 rounded-[9px] bg-panel-2 p-0.5 lg:inline-flex" data-testid="thread-dock-toggles">
            {panels.map((panel) => {
                const isActive = panel.id === active?.id;
                const Icon = ICONS[panel.id];

                return (
                    <PaneWindowMenu key={panel.id} threadId={thread.id} pane={panel.id} label={panel.label} onOpened={() => { if (isActive) { onSelect(null); } }}>
                        <button
                            type="button"
                            aria-pressed={isActive}
                            aria-label={panel.label}
                            title={panel.label}
                            data-testid={`thread-dock-toggle-${panel.id}`}
                            onClick={() => onSelect(isActive ? null : panel.id)}
                            {...(warmsOnRest(panel.id, isWithoutRepository(thread)) && !isActive ? { onPointerEnter: startRest, onFocus: startRest, onPointerLeave: cancelRest, onBlur: cancelRest } : {})}
                            className={cn(
                                'inline-flex h-7 cursor-pointer items-center gap-1 whitespace-nowrap rounded-[7px] px-1 text-[13px] @min-[72rem]:gap-1.5 @min-[72rem]:px-2.5',
                                !isTight && '@min-[62rem]:gap-1.5 @min-[62rem]:px-2',
                                isActive ? 'bg-panel font-medium text-body shadow-[0_0_0_1px_var(--hair),0_1px_2px_rgb(0_0_0/0.1)]' : 'text-muted hover:text-body',
                            )}
                        >
                            {Icon !== undefined && <Icon size={13} aria-hidden />}
                            {/* Where the header is narrow the icons stay and the words go, so the title keeps its room. */}
                            <span className={cn('hidden @min-[72rem]:inline', !isTight && '@min-[62rem]:inline')}>{panel.label}</span>
                            {panel.badge !== undefined && (
                                <span
                                    className={cn('inline-grid h-[17px] min-w-[17px] place-items-center rounded-pill px-1.5 text-[11px] font-medium tabular-nums empty:hidden', isActive ? 'bg-(--accent-tint) text-accent-text' : 'bg-panel-2 text-muted')}
                                    data-testid={`thread-dock-count-${panel.id}`}
                                >
                                    <panel.badge thread={thread} diff={diff} />
                                </span>
                            )}
                        </button>
                    </PaneWindowMenu>
                );
            })}
        </div>
    );
}

/** How long the dock and the conversation take to trade width; the conversation and the rail in `Threads/Show` move with the same duration. */
const DOCK_MOTION_MILLISECONDS = 280;

/**
 * The view the dock shows and whether it stands open. A closing view stays mounted while it slides shut; an opening view mounts shut and opens
 * two frames later, so its width has a start to move from.
 */
function useDockMotion(active: Panel | null): { shown: Panel | null; isOpen: boolean } {
    const [lastShown, setLastShown] = useState(active);
    const [isOpen, setIsOpen] = useState(active !== null);

    useEffect(() => {
        if (active !== null) {
            setLastShown(active);
            let frame = requestAnimationFrame(() => {
                frame = requestAnimationFrame(() => setIsOpen(true));
            });

            return () => cancelAnimationFrame(frame);
        }

        setIsOpen(false);
        const timer = setTimeout(() => setLastShown(null), DOCK_MOTION_MILLISECONDS);

        return () => clearTimeout(timer);
    }, [active]);

    return { shown: active ?? lastShown, isOpen: active !== null && isOpen };
}

/**
 * Keeps the Terminal view mounted from the first time it opens until the person leaves the thread, so switching to another view or closing
 * the dock does not end the shells or lose their scrollback. The view renders into a holder element of its own; `slot` moves that holder
 * into the dock while Terminal is the shown view, and it waits outside the document otherwise.
 */
function useKeptTerminal(shown: Panel | null, panelProps: PanelProps): { slot: (element: HTMLDivElement | null) => void; portal: ReactNode } {
    const threadId = panelProps.thread.id;
    const [holder] = useState(() => {
        const element = document.createElement('div');
        element.className = 'flex min-h-0 flex-1 flex-col';
        element.dataset.testid = 'terminal-holder';

        return element;
    });
    const [kept, setKept] = useState<{ threadId: string; panel: Panel } | null>(null);
    if (shown?.id === 'terminal' && kept?.threadId !== threadId) {
        setKept({ threadId, panel: shown });
    }

    const slot = useCallback(
        (element: HTMLDivElement | null) => {
            if (element !== null) {
                element.appendChild(holder);
            } else {
                holder.remove();
            }
        },
        [holder],
    );

    const isKept = kept !== null && kept.threadId === threadId;
    const portal = isKept ? createPortal(<kept.panel.component key={threadId} {...panelProps} />, holder) : null;

    return { slot, portal };
}

const ARROW = 'grid h-11 w-full cursor-pointer place-items-center text-muted transition-colors hover:bg-panel-2 hover:text-body focus-visible:-outline-offset-2';

/** The open view, to the right of the conversation, with the handle on its divider that gives the whole page to the conversation or to the view. While it is open the page sets `data-thread-docked` on the body so the shell steps back to its icon rail. */
export function ThreadDockPanel({ active, isPhoneVisible, panelProps, onClose, closeLabel = 'Show full thread', isThreadHidden, isAlone = false, needsYou, onHideThread, resizeHandle }: { active: Panel | null; isPhoneVisible: boolean; panelProps: PanelProps; /** Null for a view that always stays, as the picture of an idea. */ onClose: (() => void) | null; closeLabel?: string; isThreadHidden: boolean; /** The window shows this view and nothing else, so there is no divider. */ isAlone?: boolean; needsYou: boolean; onHideThread: (isHidden: boolean) => void; /** Lies on the divider, under the arrows. */ resizeHandle: ReactNode }) {
    const leftArrow = useRef<HTMLButtonElement>(null);
    const rightArrow = useRef<HTMLButtonElement>(null);
    useEffect(() => {
        if (active === null) {
            return;
        }

        document.body.dataset.threadDocked = 'true';

        return () => {
            delete document.body.dataset.threadDocked;
        };
    }, [active]);

    const { isLayerOn } = useMultiplayer(panelProps.thread);
    const { shown, isOpen } = useDockMotion(active);
    const terminal = useKeptTerminal(shown, panelProps);
    const notes = panelProps.notes;
    const follow = panelProps.follow ?? null;

    if (shown === null) {
        return <>{terminal.portal}</>;
    }

    const showLabel = needsYou ? 'Show thread, Yak needs you' : 'Show thread';
    const hasTray = notes !== undefined && (shown.id === 'files' || shown.id === 'preview');
    // A turn works through a set that is not waiting in the queue; a set that waits is not being worked on yet.
    const runningSendKey = notes !== undefined && panelProps.thread.runnerState === 'busy' ? (notes.notes.find((note) => note.state === 'sent' && note.sendKey !== null && !notes.waitingSendKeys.includes(note.sendKey))?.sendKey ?? null) : null;

    return (
        <>
            {terminal.portal}
            {!isAlone && <div className={cn('relative z-10 hidden w-0 shrink-0 transition-opacity duration-200 motion-reduce:transition-none lg:block', isOpen ? 'opacity-100' : 'pointer-events-none opacity-0')} inert={!isOpen}>
                {resizeHandle}
                <div
                    className={cn(
                        'absolute top-1/2 flex w-[30px] -translate-y-1/2 flex-col divide-y divide-hair overflow-hidden border border-hair bg-panel shadow-[0_1px_3px_rgb(0_0_0/0.08)]',
                        isThreadHidden ? 'left-0 rounded-r-pill border-l-0' : '-left-[15px] rounded-pill',
                    )}
                >
                    {!isThreadHidden && (
                        <Tooltip label="Hide thread">
                            <button
                                ref={leftArrow}
                                type="button"
                                aria-label="Hide thread"
                                onClick={() => {
                                    // This arrow goes away; the one that brings the thread back is there after the update.
                                    flushSync(() => onHideThread(true));
                                    rightArrow.current?.focus();
                                }}
                                data-testid="thread-dock-hide-thread"
                                className={ARROW}
                            >
                                <ChevronLeft size={14} aria-hidden />
                            </button>
                        </Tooltip>
                    )}
                    {(isThreadHidden || onClose !== null) && (
                        <Tooltip label={isThreadHidden ? showLabel : closeLabel}>
                            <button
                                ref={rightArrow}
                                type="button"
                                aria-label={isThreadHidden ? showLabel : closeLabel}
                                onClick={
                                    isThreadHidden
                                        ? () => {
                                            flushSync(() => onHideThread(false));
                                            // Without a view to close, this arrow goes away.
                                            if (onClose === null) {
                                                leftArrow.current?.focus();
                                            }
                                        }
                                        : (onClose ?? undefined)
                                }
                                data-testid={isThreadHidden ? 'thread-dock-show-thread' : 'thread-dock-close'}
                                className={ARROW}
                            >
                                <ChevronRight size={14} aria-hidden />
                            </button>
                        </Tooltip>
                    )}
                    {isThreadHidden && needsYou && <span className="pointer-events-none absolute top-1.5 right-1.5 size-2 rounded-full border-0 bg-accent" aria-hidden data-testid="thread-dock-needs-you" />}
                </div>
            </div>}
            <section
                key={shown.id}
                inert={!isOpen}
                className={cn(
                    'dock-follow relative min-h-0 min-w-0 flex-1 flex-col border-hair bg-panel lg:flex lg:overflow-hidden',
                    !isAlone && 'lg:border-l',
                    'lg:transition-[flex-grow,flex-basis,opacity,border-color] lg:duration-280 lg:ease-(--ease-out-quart) lg:motion-reduce:transition-none',
                    isOpen ? 'dock-view-enter lg:flex-[1_1_0px] lg:opacity-100' : // A closing view fades out before its width runs short, so its content never reflows into a sliver.
                        'lg:flex-[0_0_0px] lg:border-l-transparent lg:opacity-0 lg:[transition-duration:280ms,280ms,100ms,280ms]',
                    isPhoneVisible ? 'flex' : 'hidden',
                )}
                aria-label={shown.label}
                data-testid="thread-dock"
                data-open={isOpen}
                data-following-person-id={follow?.person.id ?? undefined}
                data-person-colour={follow?.person.colour ?? undefined}
            >
                {follow !== null && shown.id === 'files' && (
                    <div className="flex shrink-0 items-center border-b border-hair px-3 py-1.5" data-follow-bar data-testid="live-follow-row">
                        <FollowChip person={follow.person} onStop={follow.onStop} />
                    </div>
                )}
                {shown.id === 'terminal' ? <div ref={terminal.slot} className="flex min-h-0 flex-1 flex-col" /> : <shown.component {...panelProps} />}
                {hasTray && <NotesTray threadId={panelProps.thread.id} notes={notes} runningSendKey={runningSendKey} isLayerOn={isLayerOn} onShowNote={panelProps.onShowNotePin} />}
            </section>
        </>
    );
}
