import { useCallback, useEffect, useReducer, useRef, useState } from 'react';
import type { ThreadEventEnvelope, ThreadEventPointer } from '../../types/thread-events';
import { fetchEvent } from './catchUp';
import { reduceHeldFeed, type ThreadEventFeed } from './feedReducer.ts';
import { createCatchUpRunner, linkKind, needsHttpCatchUp, type LinkState } from './catchUpRunner';
import { isBrowserOnline } from '@/embed/connectivity';
import { getEcho } from './echo';
import { pollWhileVisible } from './pollWhileVisible';
import { rememberFeed, startingFeed } from './feedCache.ts';
import { fetchOpenThreadEvents } from './loadFeedAhead.ts';
import { findGap, initialEventState, type EventAction } from './reducer';

export { initialFeed, reduceFeed, type ThreadEventFeed } from './feedReducer.ts';

/** Live thread state plus the sequence of each transcript entry. */
export function useThreadEventFeed(threadId: string): ThreadEventFeed & { link: LinkState; /** Asks for the missing events now, in place of at the next poll. */ retry: () => void } {
    const [held, dispatchHeld] = useReducer(reduceHeldFeed, threadId, (id) => ({ threadId: id, feed: startingFeed(id) }));
    // Right after a move to another thread the reducer still holds the old thread's feed; that render shows the new one's.
    const feed = held.threadId === threadId ? held.feed : startingFeed(threadId);
    const [link, setLink] = useState<LinkState>({ kind: 'ok', since: null });
    const state = feed.state;
    const lastSequence = useRef(0);
    lastSequence.current = state.lastSequence;
    const catchUp = useRef<() => void>(() => {});
    const retry = useCallback(() => catchUp.current(), []);

    useEffect(() => {
        if (held.threadId === threadId && held.feed.state.connection === 'live') {
            rememberFeed(threadId, held.feed);
        }
    }, [held, threadId]);

    useEffect(() => {
        let isActive = true;
        const dispatch = (action: EventAction): void => dispatchHeld({ threadId, action });
        let hasCaughtUp = false;
        let lastCatchUpFailed = false;
        let hasSocket = false;
        let socketDownAt: number | null = null;

        // Requests work again while the socket still waits out its backoff; reconnect it now.
        let reconnectSocket = (): void => {};

        const refreshLink = (): void => {
            const kind = linkKind({ lastCatchUpFailed, isBrowserOnline: isBrowserOnline(), hasSocket, socketDownForMs: socketDownAt === null ? 0 : Date.now() - socketDownAt });

            if (isActive) {
                setLink((current) => (current.kind === kind ? current : { kind, since: kind === 'ok' ? null : Date.now() }));
            }
        };

        setLink({ kind: 'ok', since: null });
        // A tab that was hidden may have missed events; look again as soon as it is shown.
        const catchUpWhenVisible = (): void => {
            if (document.visibilityState === 'visible') {
                void runner.request();
            }
        };

        window.addEventListener('online', refreshLink);
        window.addEventListener('offline', refreshLink);
        document.addEventListener('visibilitychange', catchUpWhenVisible);
        // A thread seen earlier in this tab opens with what was seen and catches up from there.
        const start = startingFeed(threadId);
        dispatchHeld({ threadId, start });
        lastSequence.current = start.state.lastSequence;

        const runner = createCatchUpRunner({
            fetchAfter: (after, before) => fetchOpenThreadEvents(threadId, after, before),
            getLastSequence: () => lastSequence.current,
            onResult: ({ events, latestSequence }) => {
                hasCaughtUp = true;
                if (isActive) {
                    dispatch({ kind: 'events', events, latestSequence });
                }
            },
            onStatus: (connection) => {
                if (connection !== 'catching-up') {
                    const hasRecovered = lastCatchUpFailed && connection === 'live';
                    lastCatchUpFailed = connection === 'offline';
                    refreshLink();

                    if (hasRecovered) {
                        reconnectSocket();
                    }
                }

                if (isActive) {
                    dispatch({ kind: 'connection', connection });
                }
            },
        });

        catchUp.current = () => void runner.request();

        const onEvent = async (incoming: ThreadEventEnvelope | ThreadEventPointer): Promise<void> => {
            const current = { ...initialEventState(), lastSequence: lastSequence.current };

            if (findGap(current, incoming)) {
                await runner.request();

                return;
            }

            try {
                const event = 'pointer' in incoming ? await fetchEvent(threadId, incoming.sequence) : incoming;

                if (isActive) {
                    dispatch({ kind: 'events', events: [event] });
                }
            } catch {
                await runner.request();
            }
        };

        const echo = getEcho();

        if (echo === null) {
            void runner.request();
            const stopPolling = pollWhileVisible(() => void runner.request());

            return () => {
                isActive = false;
                stopPolling();
                window.removeEventListener('online', refreshLink);
                window.removeEventListener('offline', refreshLink);
                document.removeEventListener('visibilitychange', catchUpWhenVisible);
            };
        }

        const connection = echo.connector.pusher.connection;
        hasSocket = true;
        reconnectSocket = () => {
            if (connection.state !== 'connected') {
                echo.connector.pusher.disconnect();
                echo.connector.pusher.connect();
            }
        };
        socketDownAt = connection.state === 'connected' ? null : Date.now();

        const onStateChange = ({ current }: { current: string }): void => {
            socketDownAt = current === 'connected' ? null : (socketDownAt ?? Date.now());
            refreshLink();

            if (current === 'unavailable' || current === 'disconnected' || current === 'failed') {
                dispatch({ kind: 'connection', connection: 'offline' });
            } else if (current === 'connected') {
                // Every reconnect can hide missed events, also a fast one that never reported the socket as unavailable.
                void runner.request();
            }
        };

        connection.bind('state_change', onStateChange);

        echo.private(`thread.${threadId}`)
            .listen('.thread.event', onEvent)
            // Events arrive live only from here on; those since the last catch-up reached nobody.
            .subscribed(() => void runner.request());

        void runner.request();
        const stopPolling = pollWhileVisible(() => {
            refreshLink();

            if (needsHttpCatchUp({ hasCaughtUp, lastCatchUpFailed, socketState: connection.state })) {
                void runner.request();
            }
        });

        return () => {
            isActive = false;
            stopPolling();
            window.removeEventListener('online', refreshLink);
            window.removeEventListener('offline', refreshLink);
            document.removeEventListener('visibilitychange', catchUpWhenVisible);
            connection.unbind('state_change', onStateChange);
            echo.leave(`thread.${threadId}`);
        };
    }, [threadId]);

    return { ...feed, link, retry };
}
