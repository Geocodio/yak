import { usePage } from '@inertiajs/react';
import { useEffect, useMemo, useSyncExternalStore } from 'react';
import type { PersonRef } from '@/types/people';
import type { SharedProps } from '@/types/shared';
import type { ThreadData } from '@/types/threads';
import { getEcho } from '../realtime/echo';
import { csrfToken } from '@/lib/csrfToken';
import { update as updatePresenceAway } from '@/routes/threads/presence-away';
import { createAwayReporter, watchPageAway } from './pageAway';
import { othersOf } from './people';
import { createThreadPresence, type PresenceChannelLike, type PresenceSnapshot } from './presenceStore';

const OFFLINE_STATES = ['unavailable', 'disconnected', 'failed'];
let isWatchingConnection = false;

/**
 * The one presence store of the page; the thread page joins it, the header, composer and sidebar read it.
 * While the socket is down nobody counts as here; a short `connecting` blip keeps the faces.
 */
export const threadPresence = createThreadPresence((channelName) => {
    const echo = getEcho();

    if (echo !== null && !isWatchingConnection) {
        isWatchingConnection = true;
        echo.connector.pusher.connection.bind('state_change', ({ current }: { current: string }) => {
            if (OFFLINE_STATES.includes(current)) {
                threadPresence.forgetMembers();
            }
        });
    }

    return echo === null ? null : { channel: echo.join(channelName) as unknown as PresenceChannelLike, leave: () => echo.leave(channelName) };
});

/** Joins the thread's presence channel while the page shows it; null joins nothing. */
export function useJoinThreadPresence(threadId: string | null, knownPeople: PersonRef[]): void {
    const signature = knownPeople.map((person) => `${person.id}:${person.colour}`).join(',');
    const stablePeople = useMemo(() => knownPeople, [signature]);

    useEffect(() => {
        threadPresence.setKnownPeople(stablePeople);
    }, [stablePeople]);

    useEffect(() => (threadId === null ? undefined : threadPresence.join(threadId)), [threadId]);

    // A page out of sight for a minute tells the server it is away, so the person may be notified. The page stays on
    // the channel, so others still see them. A failed request leaves the person counted as viewing nothing more than
    // before: the server then notifies, which is the safe side.
    useEffect(() => {
        if (threadId === null) {
            return undefined;
        }

        const reporter = createAwayReporter((away) => {
            void fetch(updatePresenceAway.url(threadId), {
                method: 'PUT',
                credentials: 'same-origin',
                keepalive: true,
                headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-XSRF-TOKEN': csrfToken(), 'X-Requested-With': 'XMLHttpRequest' },
                body: JSON.stringify({ away }),
            }).catch(() => undefined);
        });
        const stopWatching = watchPageAway(document, reporter.report);

        return () => {
            stopWatching();
            reporter.release();
        };
    }, [threadId]);
}

export function useThreadPresence(): PresenceSnapshot {
    return useSyncExternalStore(threadPresence.subscribe, threadPresence.getSnapshot, threadPresence.getSnapshot);
}

/** What every multiplayer surface gates on: shared work, or someone else here. */
export function useMultiplayer(thread: Pick<ThreadData, 'id' | 'sharedWorkStartedAt'>): { myId: number | null; isShared: boolean; members: PersonRef[]; others: PersonRef[]; isLayerOn: boolean } {
    const snapshot = useThreadPresence();
    const myId = usePage<SharedProps>().props.auth.user?.id ?? null;
    const members = useMemo(() => (snapshot.threadId === thread.id ? snapshot.members : []), [snapshot, thread.id]);
    const others = useMemo(() => othersOf(members, myId), [members, myId]);
    const isShared = thread.sharedWorkStartedAt !== null;

    return { myId, isShared, members, others, isLayerOn: isShared || others.length > 0 };
}
