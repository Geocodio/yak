import { IconButton } from '@geocodio/console-ui';
import { Eraser } from 'lucide-react';
import { Suspense, lazy, useCallback, useEffect, useRef, useState } from 'react';
import type { ThreadData } from '@/types/threads';
import { KeyRow, useShowKeyRow } from './KeyRow';
import { applyCtrl } from './keyCodes';
import { IdleBanner, LostBanner, SessionState } from './TerminalStates';
import { IDLE_WARNING_MS, type ShellPlace } from './terminalProtocol';
import { TerminalStatus } from './TerminalStatus';
import { MAX_TERMINAL_TABS, TerminalTabs, type TerminalTab } from './TerminalTabs';
import type { TerminalControls } from './TerminalView';
import { useTerminalSession, type TerminalSessionState } from './useTerminalSession';

const TerminalView = lazy(() => import('./TerminalView'));

type SessionProps = {
    place: ShellPlace;
    sandboxState?: ThreadData['sandboxState'];
    personAwakeCap?: number;
    isOnline: boolean;
    onLeave?: () => void;
    active: boolean;
    clearToken: number;
    onState: (state: TerminalSessionState) => void;
};

/** One shell: its own token, socket and xterm. Inactive tabs stay mounted so their shells keep running. */
function ShellBody({ place, sandboxState, personAwakeCap, isOnline, onLeave, active, clearToken, onState }: SessionProps) {
    const session = useTerminalSession(place);
    const { state, phase, limit, restoring, reason, isIdleClosed, usedAt, keepOpen, connect, send, resize, onData } = session;
    const controls = useRef<TerminalControls | null>(null);
    const [ctrlArmed, setCtrlArmed] = useState(false);
    const ctrlRef = useRef(false);
    const showKeyRow = useShowKeyRow();
    const [closesSoon, setClosesSoon] = useState(false);

    useEffect(() => {
        connect();
    }, [connect]);

    // The tries to reconnect run out while the computer is offline for longer.
    const wasOnline = useRef(isOnline);
    useEffect(() => {
        if (isOnline && !wasOnline.current && state === 'lost' && !isIdleClosed) {
            connect();
        }
        wasOnline.current = isOnline;
    }, [isOnline, state, isIdleClosed, connect]);

    // A running copy goes to sleep after its shells are closed, so the person hears of it first.
    const warnsOfIdle = place.kind === 'copy' && state === 'connected';
    useEffect(() => {
        setClosesSoon(false);

        if (!warnsOfIdle) {
            return undefined;
        }

        const interval = setInterval(() => setClosesSoon(Date.now() - usedAt.current >= IDLE_WARNING_MS), 5000);

        return () => clearInterval(interval);
    }, [warnsOfIdle, usedAt]);

    useEffect(() => onState(state), [state, onState]);

    useEffect(() => {
        if (clearToken > 0) {
            controls.current?.clear();
        }
    }, [clearToken]);

    const setCtrl = (armed: boolean) => {
        ctrlRef.current = armed;
        setCtrlArmed(armed);
    };

    const onInput = useCallback(
        (data: string) => {
            if (ctrlRef.current) {
                setCtrl(false);
                send(applyCtrl(data) ?? data);

                return;
            }
            send(data);
        },
        [send],
    );

    const sendFromKeyRow = useCallback(
        (data: string) => {
            send(data);
            controls.current?.focus();
        },
        [send],
    );

    return (
        <div className={active ? 'flex min-h-0 flex-1 flex-col' : 'hidden'}>
            {state === 'lost' && isOnline && <LostBanner isIdle={isIdleClosed} onReconnect={connect} />}
            <div className="relative min-h-0 flex-1 bg-panel-2">
                <Suspense fallback={null}>
                    <TerminalView onInput={onInput} onResize={resize} subscribe={onData} controls={controls} label="Terminal" onLeave={onLeave} />
                </Suspense>
                {closesSoon && <IdleBanner onKeep={() => { keepOpen(); setClosesSoon(false); controls.current?.focus(); }} />}
                {state !== 'connected' && state !== 'idle' && state !== 'lost' && (
                    <div className="absolute inset-0 bg-sidebar">
                        <SessionState kind={place.kind} state={state} phase={phase} limit={limit} restoring={restoring} reason={reason} sandboxState={sandboxState} personAwakeCap={personAwakeCap} onReconnect={connect} />
                    </div>
                )}
            </div>
            {showKeyRow && <KeyRow send={sendFromKeyRow} controls={controls} ctrlArmed={ctrlArmed} onToggleCtrl={() => setCtrl(!ctrlRef.current)} />}
        </div>
    );
}

type Props = {
    /** Keep the same object between renders: another one opens other shells. */
    place: ShellPlace;
    sandboxState?: ThreadData['sandboxState'];
    personAwakeCap?: number;
    isOnline?: boolean;
    titleOf?: (id: number, tabs: TerminalTab[]) => string;
    /** Moves the focus out of the terminal. The person presses Escape and then Tab for it. */
    onLeave?: () => void;
    /** How many shells are connected. */
    onOpenCount?: (count: number) => void;
};

/** The shells of one sandbox in tabs, with their state, the key row on a phone and the reconnect. */
export function Shells({ place, sandboxState, personAwakeCap, isOnline = true, titleOf = (id) => `shell ${id}`, onLeave, onOpenCount }: Props) {
    const [tabs, setTabs] = useState<TerminalTab[]>([{ id: 1, title: 'main' }]);
    const [activeId, setActiveId] = useState(1);
    const [states, setStates] = useState<Record<number, TerminalSessionState>>({});
    const [clearToken, setClearToken] = useState(0);
    const nextId = useRef(2);
    const openCount = tabs.filter(({ id }) => states[id] === 'connected').length;

    useEffect(() => onOpenCount?.(openCount), [onOpenCount, openCount]);
    useEffect(() => () => onOpenCount?.(0), [onOpenCount]);

    const addTab = () => {
        if (tabs.length >= MAX_TERMINAL_TABS) {
            return;
        }
        const id = nextId.current++;
        setTabs([...tabs, { id, title: titleOf(id, tabs) }]);
        setActiveId(id);
    };

    const closeTab = (id: number) => {
        const remaining = tabs.filter((tab) => tab.id !== id);
        setTabs(remaining);
        if (activeId === id) {
            setActiveId(remaining[0].id);
        }
    };

    return (
        <>
            <div className="flex shrink-0 items-center justify-between gap-3 border-b border-hair px-3 py-2">
                <TerminalTabs tabs={tabs} activeId={activeId} onSelect={setActiveId} onAdd={addTab} onClose={closeTab} />
                <div className="flex shrink-0 items-center gap-2">
                    <TerminalStatus state={states[activeId] ?? 'idle'} sandboxState={sandboxState} />
                    <IconButton label="Clear terminal" data-testid="terminal-clear" onClick={() => setClearToken((value) => value + 1)}>
                        <Eraser size={14} />
                    </IconButton>
                </div>
            </div>
            {tabs.map((tab) => (
                <ShellBody
                    key={tab.id}
                    place={place}
                    sandboxState={sandboxState}
                    personAwakeCap={personAwakeCap}
                    isOnline={isOnline}
                    onLeave={onLeave}
                    active={tab.id === activeId}
                    clearToken={clearToken}
                    onState={(state) => setStates((current) => (current[tab.id] === state ? current : { ...current, [tab.id]: state }))}
                />
            ))}
        </>
    );
}
