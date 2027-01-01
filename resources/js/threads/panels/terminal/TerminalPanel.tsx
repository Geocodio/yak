import { usePage } from '@inertiajs/react';
import { useMemo } from 'react';
import { store } from '@/routes/threads/terminal-sessions';
import type { PanelProps } from '@/threads/panels';
import type { ThreadPageData } from '@/types/threads';
import { Shells } from './Shells';
import { BlockedState, blockedState } from './TerminalStates';
import type { ShellPlace } from './terminalProtocol';

export function TerminalPanel({ thread, canDrive }: PanelProps) {
    const { teleport } = usePage<ThreadPageData & Record<string, unknown>>().props;
    const place = useMemo<ShellPlace>(() => ({ kind: 'thread', url: store.url(thread.id) }), [thread.id]);
    const blocked = blockedState(thread, canDrive);

    return (
        <div className="flex h-full min-h-0 flex-col" data-testid="terminal-panel">
            {blocked !== null ? (
                <BlockedState kind={blocked} teleport={teleport} />
            ) : (
                <Shells
                    place={place}
                    sandboxState={thread.sandboxState}
                    personAwakeCap={thread.preview.personAwakeCap}
                    titleOf={(id, tabs) => (thread.preview.port !== null && !tabs.some((tab) => tab.title === 'dev server') ? 'dev server' : `shell ${id}`)}
                />
            )}
        </div>
    );
}
