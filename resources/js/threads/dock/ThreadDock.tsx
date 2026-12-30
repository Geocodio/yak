import { Tooltip, cn } from '@geocodio/console-ui';
import { ChevronLeft, ChevronRight } from 'lucide-react';
import { useCallback, useEffect, useRef, useState, type ReactNode } from 'react';
import { flushSync } from 'react-dom';
import { createPortal } from 'react-dom';
import { HEADER_BUTTON } from '@/components/threads/header/headerButton';
import type { ChangeCount, Panel, PanelProps } from '@/threads/panels';
import { NotesTray } from '@/threads/notes/NotesTray';
import { useMultiplayer } from '@/threads/presence/threadPresence';
import { FollowChip } from '@/threads/panels/preview/FollowChip';
import { PaneWindowMenu } from '@/threads/window/PaneWindowMenu';
import { REST_MILLISECONDS, warmsOnRest, warmThread } from '@/threads/dock/warmOnRest';
import { isWithoutRepository } from '@/threads/workspaceRepository';
import type { ThreadData } from '@/types/threads';

type TogglesProps = {
    thread: ThreadData;
    /** The views with a tab, as `headerViews` picks them. */
    panels: Panel[];
    active: Panel | null;
    changes: ChangeCount | null;
    onSelect: (id: string | null) => void;
};

/** The tabs of the views in the header; the open view renders through `ThreadDockPanel`. */
export function ThreadDockToggles({ thread, panels, active, changes, onSelect }: TogglesProps) {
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
        <div role="group" aria-label="Views" className="hidden shrink-0 gap-1 lg:inline-flex" data-testid="thread-dock-toggles">
            {panels.map((panel) => {
                const isActive = panel.id === active?.id;

                return (
                    <PaneWindowMenu key={panel.id} threadId={thread.id} pane={panel.id} label={panel.label} onOpened={() => { if (isActive) { onSelect(null); } }}>
                        <button
                            type="button"
                            aria-pressed={isActive}
                            data-testid={`thread-dock-toggle-${panel.id}`}
                            onClick={() => onSelect(isActive ? null : panel.id)}
                            {...(warmsOnRest(panel.id, isWithoutRepository(thread)) && !isActive ? { onPointerEnter: startRest, onFocus: startRest, onPointerLeave: cancelRest, onBlur: cancelRest } : {})}
                            className={cn(HEADER_BUTTON, 'gap-1 px-2.5 text-[13px] font-medium whitespace-nowrap')}
                        >
                            {panel.label}
                            {panel.badge !== undefined && (
                                <span className="font-normal tabular-nums empty:hidden" data-testid={`thread-dock-count-${panel.id}`}>
                                    <panel.badge thread={thread} diff={changes} />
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

const ARROWS = 'absolute top-1/2 w-[30px] -translate-y-1/2 flex-col divide-y divide-hair overflow-hidden border border-hair bg-panel shadow-[0_1px_3px_rgb(0_0_0/0.08)]';
const ARROW_DOT = 'pointer-events-none absolute top-1.5 right-1.5 size-2 rounded-full border-0 bg-accent';
const ARROW = 'grid h-11 w-full cursor-pointer place-items-center text-muted transition-colors hover:bg-panel-2 hover:text-body focus-visible:-outline-offset-2';

/** The open view, to the right of the conversation, with the handle on its divider that gives the whole page to the conversation or to the view. While it is open the page sets `data-thread-docked` on the body so the shell steps back to its icon rail. */
export function ThreadDockPanel({ active, isPhoneVisible, panelProps, onClose, closeLabel = 'Show full thread', closedPicture = null, isThreadHidden, isAlone = false, needsYou, onHideThread, resizeHandle }: { active: Panel | null; isPhoneVisible: boolean; panelProps: PanelProps; onClose: () => void; closeLabel?: string; /** An idea has no tabs in its header, so an arrow at the right edge brings its closed picture back. */ closedPicture?: { hasNew: boolean; onShow: () => void } | null; isThreadHidden: boolean; /** The window shows this view and nothing else, so there is no divider. */ isAlone?: boolean; needsYou: boolean; onHideThread: (isHidden: boolean) => void; /** Lies on the divider, under the arrows. */ resizeHandle: ReactNode }) {
    const rightArrow = useRef<HTMLButtonElement>(null);
    const edgeArrow = useRef<HTMLButtonElement>(null);
    const isFocusOwed = useRef(false);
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
    // The divider takes no focus until it stands open.
    useEffect(() => {
        if (isOpen && isFocusOwed.current) {
            isFocusOwed.current = false;
            rightArrow.current?.focus();
        }
    }, [isOpen]);
    const terminal = useKeptTerminal(shown, panelProps);
    const notes = panelProps.notes;
    const follow = panelProps.follow ?? null;

    const pictureLabel = closedPicture?.hasNew === true ? 'Show picture, there is a new one' : 'Show picture';
    const edge = closedPicture !== null && active === null && (
        <div className={cn(ARROWS, 'right-0 z-10 hidden rounded-l-pill border-r-0 lg:flex')}>
            <Tooltip label={pictureLabel}>
                <button
                    ref={edgeArrow}
                    type="button"
                    aria-label={pictureLabel}
                    onClick={() => {
                        isFocusOwed.current = true;
                        closedPicture.onShow();
                    }}
                    data-testid="thread-dock-show-picture"
                    className={ARROW}
                >
                    <ChevronLeft size={14} aria-hidden />
                </button>
            </Tooltip>
            {closedPicture.hasNew && <span className={ARROW_DOT} aria-hidden data-testid="thread-dock-new-picture" />}
        </div>
    );

    // Both returns keep the edge arrow at the same place, so it keeps the focus when the closed view goes away.
    if (shown === null) {
        return <>{terminal.portal}{edge}</>;
    }

    const showLabel = needsYou ? 'Show thread, Yak needs you' : 'Show thread';
    const hasTray = notes !== undefined && (shown.id === 'files' || shown.id === 'preview');
    // A turn works through a set that is not waiting in the queue; a set that waits is not being worked on yet.
    const runningSendKey = notes !== undefined && panelProps.thread.runnerState === 'busy' ? (notes.notes.find((note) => note.state === 'sent' && note.sendKey !== null && !notes.waitingSendKeys.includes(note.sendKey))?.sendKey ?? null) : null;

    return (
        <>
            {terminal.portal}
            {edge}
            {!isAlone && <div className={cn('relative z-10 hidden w-0 shrink-0 transition-opacity duration-200 motion-reduce:transition-none lg:block', isOpen ? 'opacity-100' : 'pointer-events-none opacity-0')} inert={!isOpen}>
                {resizeHandle}
                <div
                    className={cn(
                        ARROWS,
                        'flex',
                        isThreadHidden ? 'left-0 rounded-r-pill border-l-0' : '-left-[15px] rounded-pill',
                    )}
                >
                    {!isThreadHidden && (
                        <Tooltip label="Hide thread">
                            <button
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
                    <Tooltip label={isThreadHidden ? showLabel : closeLabel}>
                        <button
                            ref={rightArrow}
                            type="button"
                            aria-label={isThreadHidden ? showLabel : closeLabel}
                            onClick={() => {
                                if (isThreadHidden) {
                                    onHideThread(false);

                                    return;
                                }

                                flushSync(onClose);
                                edgeArrow.current?.focus();
                            }}
                            data-testid={isThreadHidden ? 'thread-dock-show-thread' : 'thread-dock-close'}
                            className={ARROW}
                        >
                            <ChevronRight size={14} aria-hidden />
                        </button>
                    </Tooltip>
                    {isThreadHidden && needsYou && <span className={ARROW_DOT} aria-hidden data-testid="thread-dock-needs-you" />}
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
