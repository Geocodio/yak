import { usePage } from '@inertiajs/react';
import { cn } from '@geocodio/console-ui';
import { ChevronRight, SquareKanban } from 'lucide-react';
import { useCallback, useEffect, useLayoutEffect, useRef, useState } from 'react';
import { isCalm } from '@/ask/motion';
import { openNewThread } from '@/components/Sidebar';
import { linearTickets as linearTicketsRoute } from '@/routes/threads';
import type { LinearTicket, LinearTicketsData } from '@/types/linear';
import type { SharedProps } from '@/types/shared';
import { LinearTicketsPanel } from './LinearTicketsPanel';

const SLIDE_IN_MS = 340;
const SLIDE_OUT_MS = 220;
/** How far the open panel stands from the edge of the window; the padding of the layer has the same size. */
const EDGE_PX = 12;

/** What the panel shows until the first answer: its loading state, or its "Linear did not answer" with a retry. */
const withoutList = (state: 'loading' | 'unreachable'): LinearTicketsData => ({ connection: 'connected', canConnect: false, movesTickets: false, isPersonPicked: false, email: '', arrangement: {}, fetched: { state, data: null, updatedAt: null, error: null } });

/**
 * The viewer's Linear tickets over any page, pulled out with a tab on the right edge. The start screens have the list
 * in the page already, and a phone reaches it from its navigation drawer.
 */
export function LinearTicketsDrawer() {
    const { props, url } = usePage<SharedProps & { linearTickets?: LinearTicketsData | null }>();
    const [isOpen, setIsOpen] = useState(false);
    /** The panel stays until it has slid out of the window. */
    const [isMounted, setIsMounted] = useState(false);
    const layerRef = useRef<HTMLDivElement>(null);
    const slide = useRef<Animation | null>(null);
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
            .catch(() => !controller.signal.aborted && setHasFailed(true))
            .finally(() => {
                if (reading.current === controller) {
                    reading.current = null;
                }
            });
    }, []);

    useEffect(() => {
        // The pointer on the tab may have started the read already.
        if (isOpen && reading.current === null) {
            load();
        }
    }, [isOpen, load]);

    useEffect(() => () => reading.current?.abort(), []);
    useEffect(() => setIsOpen(false), [path]);

    if (isOpen && !isMounted) {
        setIsMounted(true);
    }

    // The tab and the panel move as one piece. A click on the way turns the piece around from where it is.
    useLayoutEffect(() => {
        const layer = layerRef.current;
        if (layer === null || !isMounted) {
            setIsMounted(false);
            slide.current?.cancel();
            slide.current = null;

            return;
        }
        if (isCalm()) {
            setIsMounted(isOpen);

            return;
        }
        const away = (layer.querySelector('aside')?.offsetWidth ?? 0) + EDGE_PX;
        const from = slide.current === null ? (isOpen ? away : 0) : new DOMMatrix(getComputedStyle(layer).transform).m41;
        slide.current?.cancel();
        const animation = layer.animate([{ transform: `translateX(${from}px)` }, { transform: `translateX(${isOpen ? 0 : away}px)` }], { duration: isOpen ? SLIDE_IN_MS : SLIDE_OUT_MS, easing: isOpen ? 'cubic-bezier(0.22, 1, 0.36, 1)' : 'cubic-bezier(0.5, 0, 0.75, 0.4)', fill: 'forwards' });
        animation.onfinish = () => {
            if (isOpen) {
                animation.cancel();
                slide.current = null;
            } else {
                setIsMounted(false);
            }
        };
        slide.current = animation;
    }, [isOpen, isMounted]);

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
        <div className="pointer-events-none absolute inset-0 z-40 hidden overflow-hidden lg:block">
            <div
                ref={layerRef}
                className={cn('flex h-full items-center justify-end [&>*]:pointer-events-auto', isMounted && 'p-3')}
                data-testid="linear-drawer"
                data-state={isOpen ? 'open' : isMounted ? 'closing' : 'closed'}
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
                    title={isOpen ? undefined : 'Your Linear tickets'}
                    onPointerEnter={() => !isOpen && reading.current === null && load()}
                    onClick={() => (isOpen ? close() : setIsOpen(true))}
                    className="linear-drawer-tab"
                    data-testid="linear-drawer-tab"
                >
                    <SquareKanban size={15} aria-hidden="true" />
                    <ChevronRight size={15} aria-hidden="true" />
                </button>
                {isMounted && (
                    <div className="linear-drawer contents" inert={!isOpen}>
                        <LinearTicketsPanel data={shown} isDocked isCovering={false} pickedIdentifier={null} onPick={start} drawer={{ onClose: close, onReload: load }} />
                    </div>
                )}
            </div>
        </div>
    );
}
