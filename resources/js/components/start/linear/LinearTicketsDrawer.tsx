import { usePage } from '@inertiajs/react';
import { cn } from '@geocodio/console-ui';
import { SquareKanban } from 'lucide-react';
import { useCallback, useEffect, useRef, useState } from 'react';
import { openNewThread } from '@/components/Sidebar';
import { linearTickets as linearTicketsRoute } from '@/routes/threads';
import type { LinearTicket, LinearTicketsData } from '@/types/linear';
import type { SharedProps } from '@/types/shared';
import { LinearTicketsPanel } from './LinearTicketsPanel';

/** What the panel shows until the first answer: its loading state, or its "Linear did not answer" with a retry. */
const withoutList = (state: 'loading' | 'unreachable'): LinearTicketsData => ({ connection: 'connected', canConnect: false, movesTickets: false, isPersonPicked: false, email: '', arrangement: {}, fetched: { state, data: null, updatedAt: null, error: null } });

/**
 * The viewer's Linear tickets over any page, pulled out with a tab on the right edge. The start screens have the list
 * in the page already, and a phone reaches it from its navigation drawer.
 */
export function LinearTicketsDrawer() {
    const { props, url } = usePage<SharedProps & { linearTickets?: LinearTicketsData | null }>();
    const [isOpen, setIsOpen] = useState(false);
    const [data, setData] = useState<LinearTicketsData | null>(null);
    const [hasFailed, setHasFailed] = useState(false);
    const reading = useRef<AbortController | null>(null);
    const tabRef = useRef<HTMLButtonElement>(null);
    const path = url.split(/[?#]/)[0];

    const load = useCallback(() => {
        reading.current?.abort();
        const controller = new AbortController();
        reading.current = controller;
        setHasFailed(false);
        fetch(linearTicketsRoute.url(), { headers: { Accept: 'application/json' }, credentials: 'same-origin', signal: controller.signal })
            .then((response) => (response.ok ? (response.json() as Promise<LinearTicketsData>) : Promise.reject(new Error(`HTTP ${response.status}`))))
            .then((answer) => !controller.signal.aborted && setData(answer))
            .catch(() => !controller.signal.aborted && setHasFailed(true));
    }, []);

    useEffect(() => {
        if (isOpen) {
            load();
        }

        return () => reading.current?.abort();
    }, [isOpen, load]);

    useEffect(() => setIsOpen(false), [path]);

    if (props.nav?.hasLinearTickets !== true || props.linearTickets !== undefined) {
        return null;
    }

    const close = () => {
        setIsOpen(false);
        tabRef.current?.focus();
    };
    const start = (ticket: LinearTicket) => {
        setIsOpen(false);
        openNewThread({ ticket: { ticket, repository: data?.fetched.data?.repositoryByTeam[ticket.teamKey] ?? null, movesTickets: data?.movesTickets === true } });
    };
    // A list that could not be read again stays, and says that it is old.
    const shown = data === null ? withoutList(hasFailed ? 'unreachable' : 'loading') : hasFailed ? { ...data, fetched: { ...data.fetched, state: 'unreachable' as const } } : data;

    return (
        <div
            className={cn('pointer-events-none absolute inset-0 z-40 hidden items-center justify-end overflow-hidden lg:flex [&>*]:pointer-events-auto', isOpen && 'p-3')}
            onKeyDown={(event) => {
                // A menu of the panel lies outside it on the page, and closes itself with the same key.
                if (isOpen && event.key === 'Escape' && !event.defaultPrevented && event.currentTarget.contains(event.target as Node)) {
                    event.stopPropagation();
                    close();
                }
            }}
        >
            <button
                ref={tabRef}
                type="button"
                aria-expanded={isOpen}
                aria-label="Your Linear tickets"
                title="Your Linear tickets"
                onClick={() => (isOpen ? close() : setIsOpen(true))}
                className="flex h-[76px] w-7 shrink-0 cursor-pointer items-center justify-center rounded-l-[10px] border border-r-0 border-hair bg-sidebar text-muted shadow-overlay hover:text-body"
                data-testid="linear-drawer-tab"
            >
                <SquareKanban size={16} aria-hidden="true" />
            </button>
            {isOpen && (
                <div className="linear-drawer contents">
                    <LinearTicketsPanel data={shown} isDocked isCovering={false} pickedIdentifier={null} onPick={start} drawer={{ onClose: close, onReload: load }} />
                </div>
            )}
        </div>
    );
}
