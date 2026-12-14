import type { FrameAnchor } from '../output/frameMessages.ts';
import {
    applyCursor,
    applyNoteDraft,
    applyWhere,
    appKey,
    CURSOR_EVERY_MS,
    CURSOR_GONE_MS,
    DRAFT_EVERY_MS,
    DRAFT_TEXT_MAX,
    EMPTY_LIVE_STATE,
    forgetPeople,
    isSameSpot,
    peopleAt,
    readCursorPayload,
    readNoteDraftPayload,
    readWherePayload,
    SCROLL_EVERY_MS,
    type DraftAnchor,
    type LiveState,
    type Spot,
} from './liveLayer.ts';
import { othersOf, uniqueMembers } from './people.ts';
import type { createThreadPresence } from './presenceStore.ts';

type Presence = Pick<ReturnType<typeof createThreadPresence>, 'subscribe' | 'getSnapshot' | 'send' | 'on'>;

export type LiveClock = {
    now(): number;
    setTimeout(fn: () => void, ms: number): unknown;
    clearTimeout(handle: unknown): void;
};

export type LiveSnapshot = { threadId: string | null; state: LiveState; mine: Spot | null; isPointerVisible: boolean; now: number };

const TICK_MS = 1000;

/** At most one run per `everyMs`; calls in between keep only the latest run, which goes out at the end of the gap. */
function createThrottle(clock: LiveClock, everyMs: number) {
    let lastAt = Number.NEGATIVE_INFINITY;
    let timer: unknown = null;
    let pending: (() => void) | null = null;

    const fire = (): void => {
        timer = null;
        const run = pending;
        pending = null;

        if (run !== null) {
            lastAt = clock.now();
            run();
        }
    };

    return {
        schedule(run: () => void): void {
            pending = run;

            if (timer !== null) {
                return;
            }

            const wait = lastAt + everyMs - clock.now();

            if (wait <= 0) {
                fire();
            } else {
                timer = clock.setTimeout(fire, wait);
            }
        },
        cancel(): void {
            pending = null;

            if (timer !== null) {
                clock.clearTimeout(timer);
                timer = null;
            }
        },
    };
}

/**
 * What teammates do on an output, carried on the presence channel as `where`, `cursor` and `note-draft`.
 * Who sent a signal is whoever the socket says; nothing is sent while nobody else is at my spot, and
 * everything a person sent is forgotten the moment they leave.
 */
export function createLiveLayer(presence: Presence, clock: LiveClock) {
    let myId: number | null = null;
    let threadId: string | null = null;
    let state: LiveState = EMPTY_LIVE_STATE;
    let mine: Spot | null = null;
    let myScroll: number | null = null;
    let isPointerVisible = true;
    let knownIds = new Set<number>();
    let isCursorOut = false;
    let lastDraft: { anchor: DraftAnchor } | null = null;
    let tickTimer: unknown = null;
    let pendingLeave: unknown = null;
    let view: LiveSnapshot = { threadId, state, mine, isPointerVisible, now: clock.now() };
    const listeners = new Set<() => void>();
    const cursorThrottle = createThrottle(clock, CURSOR_EVERY_MS);
    const draftThrottle = createThrottle(clock, DRAFT_EVERY_MS);
    const scrollThrottle = createThrottle(clock, SCROLL_EVERY_MS);

    const members = () => presence.getSnapshot().members;
    const hasCompany = (): boolean => mine !== null && peopleAt(state, members(), myId, mine).length > 0;

    const publish = (): void => {
        view = { threadId, state, mine, isPointerVisible, now: clock.now() };
        listeners.forEach((listener) => listener());
    };

    const syncTick = (): void => {
        const needsTick = Object.keys(state.cursors).length > 0;

        if (needsTick && tickTimer === null) {
            tickTimer = clock.setTimeout(() => {
                tickTimer = null;
                const now = clock.now();
                state = { ...state, cursors: Object.fromEntries(Object.entries(state.cursors).filter(([, cursor]) => now - cursor.at <= CURSOR_GONE_MS)) };
                publish();
                syncTick();
            }, TICK_MS);
        } else if (!needsTick && tickTimer !== null) {
            clock.clearTimeout(tickTimer);
            tickTimer = null;
        }
    };

    const update = (next: LiveState): void => {
        state = next;
        publish();
        syncTick();
    };

    const sendWhere = (): void => {
        presence.send('where', { target: mine?.target ?? null, path: mine?.path ?? null, ...appKey(mine?.app), scrollY: myScroll }, myId);
    };

    const stopSending = (): void => {
        cursorThrottle.cancel();
        draftThrottle.cancel();
        scrollThrottle.cancel();
        isCursorOut = false;
        lastDraft = null;
    };

    const moveTo = (spot: Spot | null): void => {
        if (spot === null ? mine === null : isSameSpot(mine, spot)) {
            return;
        }

        mine = spot;
        myScroll = null;
        stopSending();
        sendWhere();
        publish();
    };

    const onPresence = (): void => {
        const snapshot = presence.getSnapshot();
        const ids = uniqueMembers(snapshot.members).map((member) => member.id as number);

        if (snapshot.threadId !== threadId) {
            threadId = snapshot.threadId;
            state = EMPTY_LIVE_STATE;
            knownIds = new Set();
            stopSending();
        } else {
            state = forgetPeople(state, ids);
        }

        if (othersOf(snapshot.members, myId).length === 0) {
            stopSending();
        }

        const hasNewMember = ids.some((id) => !knownIds.has(id));
        knownIds = new Set(ids);

        if (hasNewMember && mine !== null) {
            sendWhere();
        }

        publish();
        syncTick();
    };

    presence.on('where', (payload, senderId) => {
        const read = readWherePayload(payload);

        if (read !== null) {
            update(applyWhere(state, senderId, read, clock.now()));
        }
    });
    presence.on('cursor', (payload, senderId) => {
        const read = readCursorPayload(payload);

        if (read !== null) {
            update(applyCursor(state, senderId, read, clock.now()));
        }
    });
    presence.on('note-draft', (payload, senderId) => {
        const read = readNoteDraftPayload(payload);

        if (read !== null) {
            update(applyNoteDraft(state, senderId, read, clock.now()));
        }
    });
    presence.subscribe(onPresence);

    const api = {
        setMyId(id: number | null): void {
            myId = id;
        },

        /**
         * A null waits one task before it goes out, so leaving one output for another (one panel unmounts,
         * the next one mounts) reaches teammates as one move and a follower is not dropped in between.
         */
        report(spot: Spot | null): void {
            if (spot === null) {
                if (mine !== null && pendingLeave === null) {
                    pendingLeave = clock.setTimeout(() => {
                        pendingLeave = null;
                        moveTo(null);
                    }, 0);
                }

                return;
            }

            if (pendingLeave !== null) {
                clock.clearTimeout(pendingLeave);
                pendingLeave = null;
            }

            moveTo(spot);
        },

        reportScroll(scrollY: number): void {
            if (!hasCompany()) {
                return;
            }

            scrollThrottle.schedule(() => {
                if (hasCompany()) {
                    myScroll = scrollY;
                    sendWhere();
                }
            });
        },

        sendCursor(anchor: FrameAnchor, x: number, y: number, mode: 'point' | 'note'): void {
            if (!isPointerVisible || !hasCompany()) {
                return;
            }

            cursorThrottle.schedule(() => {
                if (mine !== null && isPointerVisible && hasCompany() && presence.send('cursor', { target: mine.target, path: mine.path, ...appKey(mine.app), anchor, x, y, mode }, myId)) {
                    isCursorOut = true;
                }
            });
        },

        hideCursor(): void {
            cursorThrottle.cancel();

            if (isCursorOut && mine !== null) {
                presence.send('cursor', { target: mine.target, path: mine.path, ...appKey(mine.app), anchor: null, x: 0, y: 0, mode: 'point' }, myId);
            }
            isCursorOut = false;
        },

        setPointerVisible(on: boolean): void {
            if (on === isPointerVisible) {
                return;
            }

            isPointerVisible = on;

            if (!on) {
                api.hideCursor();
            }
            publish();
        },

        isPointerVisible: (): boolean => isPointerVisible,

        sendDraft(anchor: DraftAnchor, text: string): void {
            if (!hasCompany()) {
                return;
            }

            const cut = Array.from(text).slice(0, DRAFT_TEXT_MAX).join('');

            draftThrottle.schedule(() => {
                if (mine !== null && hasCompany() && presence.send('note-draft', { target: mine.target, path: mine.path, ...appKey(mine.app), anchor, text: cut }, myId)) {
                    lastDraft = { anchor };
                }
            });
        },

        endDraft(): void {
            draftThrottle.cancel();

            if (lastDraft !== null && mine !== null) {
                presence.send('note-draft', { target: mine.target, path: mine.path, ...appKey(mine.app), anchor: lastDraft.anchor, text: null }, myId);
            }
            lastDraft = null;
        },

        subscribe(listener: () => void): () => void {
            listeners.add(listener);

            return () => listeners.delete(listener);
        },

        getSnapshot: (): LiveSnapshot => view,
    };

    return api;
}
