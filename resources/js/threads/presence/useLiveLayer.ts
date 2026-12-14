import { useEffect, useMemo, useSyncExternalStore } from 'react';
import type { ThreadData } from '@/types/threads';
import { appKey, cursorsAt, draftsAt, peopleAt, type Spot } from './liveLayer';
import { createLiveLayer } from './liveStore';
import { threadPresence, useMultiplayer } from './threadPresence';

/** The one live layer of the page, on the thread's presence channel. */
export const liveLayer = createLiveLayer(threadPresence, {
    now: () => Date.now(),
    setTimeout: (callback, milliseconds) => globalThis.setTimeout(callback, milliseconds),
    clearTimeout: (handle) => globalThis.clearTimeout(handle as ReturnType<typeof setTimeout>),
});

/** Tells the live layer who I am; called once by the thread page. */
export function useLiveLayerSync(myId: number | null): void {
    useEffect(() => {
        liveLayer.setMyId(myId);
    }, [myId]);
}

export function useLiveSnapshot() {
    return useSyncExternalStore(liveLayer.subscribe, liveLayer.getSnapshot, liveLayer.getSnapshot);
}

/** Says where this person is while the component is mounted; null (or unmounting) says nowhere. */
export function useReportSpot(spot: Spot | null): void {
    const target = spot?.target ?? null;
    const path = spot?.path ?? null;
    const app = spot?.app ?? null;

    useEffect(() => {
        liveLayer.report(target === null ? null : { target, path, ...appKey(app) });
    }, [target, path, app]);

    useEffect(() => () => liveLayer.report(null), []);
}

/** Teammates at a spot; everything is empty while the spot is null or nobody else is here. */
export function useLiveSpot(thread: Pick<ThreadData, 'id' | 'sharedWorkStartedAt'>, spot: Spot | null) {
    const { myId, members, others } = useMultiplayer(thread);
    const snapshot = useLiveSnapshot();
    const target = spot?.target ?? null;
    const path = spot?.path ?? null;
    const app = spot?.app ?? null;

    return useMemo(() => {
        const at = target === null ? null : { target, path, ...appKey(app) };

        if (at === null || others.length === 0 || snapshot.threadId !== thread.id) {
            return { others: [], cursors: [], drafts: [], isPointerVisible: snapshot.isPointerVisible };
        }

        return {
            others: peopleAt(snapshot.state, members, myId, at),
            cursors: cursorsAt(snapshot.state, members, myId, at, snapshot.now),
            drafts: draftsAt(snapshot.state, members, myId, at),
            isPointerVisible: snapshot.isPointerVisible,
        };
    }, [snapshot, members, others.length, myId, target, path, app, thread.id]);
}
