import { usePage } from '@inertiajs/react';
import { useEffect, useMemo, useSyncExternalStore } from 'react';
import type { PersonRef } from '@/types/people';
import type { SharedProps } from '@/types/shared';
import type { ThreadData } from '@/types/threads';
import { getEcho } from '../realtime/echo';
import { useEmbed } from '@/embed/useEmbed';
import { watchViewing } from './pageAway';
import { ownPane } from '../window/paneWindow';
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
    // oxlint-disable-next-line react-hooks/exhaustive-deps -- keyed on the people signature on purpose
    const stablePeople = useMemo(() => knownPeople, [signature]);
    // The phone app freezes timers while it is in the background, so inside it a hidden page leaves viewing at once.
    const isEmbedded = useEmbed() !== null;

    useEffect(() => {
        threadPresence.setKnownPeople(stablePeople);
    }, [stablePeople]);

    useEffect(() => (threadId === null ? undefined : threadPresence.join(threadId)), [threadId]);

    // The viewing channel is what the server reads before it notifies: a page is on it while shown and leaves after a
    // minute hidden, and a failed join leaves the person unlisted, so they are notified. The presence channel stays.
    useEffect(() => {
        const echo = getEcho();

        // The window of a pane can stand open for days, so it never keeps a notification back.
        if (threadId === null || echo === null || ownPane() !== null) {
            return undefined;
        }

        const channelName = `thread-viewing.${threadId}`;

        return watchViewing(document, () => {
            echo.join(channelName);

            return () => echo.leave(channelName);
        }, isEmbedded ? 0 : undefined);
    }, [threadId, isEmbedded]);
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
