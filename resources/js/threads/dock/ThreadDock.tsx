import { cn } from '@geocodio/console-ui';
import { AppWindow, Bot, Files, Terminal, type LucideIcon } from 'lucide-react';
import { useEffect, useRef } from 'react';
import type { Panel, PanelProps } from '@/threads/panels';
import { NotesTray } from '@/threads/notes/NotesTray';
import { useMultiplayer } from '@/threads/presence/threadPresence';
import { FollowChip } from '@/threads/panels/preview/FollowChip';
import { REST_MILLISECONDS, warmsOnRest, warmThread } from '@/threads/dock/warmOnRest';
import { isWithoutRepository } from '@/threads/workspaceRepository';
import type { ThreadData } from '@/types/threads';

const ICONS: Record<string, LucideIcon> = { preview: AppWindow, files: Files, terminal: Terminal, agents: Bot };

type TogglesProps = {
    thread: ThreadData;
    panels: Panel[];
    active: Panel | null;
    diff: PanelProps['diff'];
    onSelect: (id: string | null) => void;
};

/** The header's view switcher: segmented buttons that open and close dock views; the open view renders through `ThreadDockPanel`. */
export function ThreadDockToggles({ thread, panels, active, diff, onSelect }: TogglesProps) {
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
                    <button
                        key={panel.id}
                        type="button"
                        aria-pressed={isActive}
                        aria-label={panel.label}
                        title={panel.label}
                        data-testid={`thread-dock-toggle-${panel.id}`}
                        onClick={() => onSelect(isActive ? null : panel.id)}
                        {...(warmsOnRest(panel.id, isWithoutRepository(thread)) && !isActive ? { onPointerEnter: startRest, onFocus: startRest, onPointerLeave: cancelRest, onBlur: cancelRest } : {})}
                        className={cn(
                            'inline-flex h-7 cursor-pointer items-center gap-1.5 whitespace-nowrap rounded-[7px] px-2 text-[13px] @min-[62rem]:px-2.5',
                            isActive ? 'bg-panel font-medium text-body shadow-[0_0_0_1px_var(--hair),0_1px_2px_rgb(0_0_0/0.1)]' : 'text-muted hover:text-body',
                        )}
                    >
                        {Icon !== undefined && <Icon size={13} aria-hidden />}
                        {/* Where the header is narrow the icons stay and the words go, so the title keeps its room. */}
                        <span className="hidden @min-[62rem]:inline">{panel.label}</span>
                        {panel.badge !== undefined && (
                            <span
                                className={cn('inline-grid h-[17px] min-w-[17px] place-items-center rounded-pill px-1.5 text-[11px] font-medium tabular-nums empty:hidden', isActive ? 'bg-(--accent-tint) text-accent-text' : 'bg-panel-2 text-muted')}
                                data-testid={`thread-dock-count-${panel.id}`}
                            >
                                <panel.badge thread={thread} diff={diff} />
                            </span>
                        )}
                    </button>
                );
            })}
        </div>
    );
}

/** The open view, to the right of the conversation. While it is open the page sets `data-thread-docked` on the body so the shell steps back to its icon rail. */
export function ThreadDockPanel({ active, isPhoneVisible, panelProps }: { active: Panel | null; isPhoneVisible: boolean; panelProps: PanelProps }) {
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
    const notes = panelProps.notes;
    const follow = panelProps.follow ?? null;

    if (active === null) {
        return null;
    }

    const hasTray = notes !== undefined && (active.id === 'files' || active.id === 'preview');
    // A turn works through a set that is not waiting in the queue; a set that waits is not being worked on yet.
    const runningSendKey = notes !== undefined && panelProps.thread.runnerState === 'busy' ? (notes.notes.find((note) => note.state === 'sent' && note.sendKey !== null && !notes.waitingSendKeys.includes(note.sendKey))?.sendKey ?? null) : null;

    return (
        <section
            className={cn('dock-follow relative min-h-0 min-w-0 flex-1 flex-col border-hair bg-panel lg:flex lg:border-l', isPhoneVisible ? 'flex' : 'hidden')}
            aria-label={active.label}
            data-testid="thread-dock"
            data-following-person-id={follow?.person.id ?? undefined}
            data-person-colour={follow?.person.colour ?? undefined}
        >
            {follow !== null && active.id === 'files' && (
                <div className="flex shrink-0 items-center border-b border-hair px-3 py-1.5" data-follow-bar data-testid="live-follow-row">
                    <FollowChip person={follow.person} onStop={follow.onStop} />
                </div>
            )}
            <active.component {...panelProps} />
            {hasTray && <NotesTray threadId={panelProps.thread.id} notes={notes.notes} waitingSendKeys={notes.waitingSendKeys} runningSendKey={runningSendKey} isLayerOn={isLayerOn} onSend={notes.send} />}
        </section>
    );
}
