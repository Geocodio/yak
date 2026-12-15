import type { PersonRef } from '../../types/people.ts';
import { presenceColours } from './colours.ts';
import { othersOf, uniqueMembers } from './people.ts';

/** The subset of Echo's PresenceChannel the store uses. */
export type PresenceChannelLike = {
    here(callback: (members: PersonRef[]) => void): PresenceChannelLike;
    joining(callback: (member: PersonRef) => void): PresenceChannelLike;
    leaving(callback: (member: PersonRef) => void): PresenceChannelLike;
    whisper(name: string, payload: object): PresenceChannelLike;
    listenForWhisper(name: string, callback: (payload: unknown, metadata?: { user_id?: string | number }) => void): PresenceChannelLike;
};

/** Null means no realtime: the store stays empty. */
export type JoinChannel = (channelName: string) => { channel: PresenceChannelLike; leave: () => void } | null;

export type PresenceSnapshot = { threadId: string | null; members: PersonRef[] };

type WhisperHandler = (payload: unknown, senderId: number) => void;

/** One presence channel at a time, observable through `subscribe` / `getSnapshot`. */
export function createThreadPresence(joinChannel: JoinChannel) {
    let rawMembers: PersonRef[] = [];
    let knownPeople: PersonRef[] = [];
    let snapshot: PresenceSnapshot = { threadId: null, members: [] };
    let wantedThreadId: string | null = null;
    let isAway = false;
    let current: { threadId: string; channel: PresenceChannelLike; leave: () => void; listening: Set<string> } | null = null;
    const listeners = new Set<() => void>();
    const handlers = new Map<string, Set<WhisperHandler>>();

    const publish = (): void => {
        const unique = uniqueMembers(rawMembers);
        const colours = presenceColours(unique, knownPeople);

        snapshot = { threadId: current?.threadId ?? null, members: unique.map((member) => ({ ...member, colour: colours.get(member.id as number) ?? null })) };
        listeners.forEach((listener) => listener());
    };

    const listenFor = (name: string): void => {
        const joined = current;

        if (joined === null || joined.listening.has(name)) {
            return;
        }

        joined.listening.add(name);
        joined.channel.listenForWhisper(name, (payload, metadata) => {
            if (current !== joined) {
                return;
            }

            const senderId = Number(metadata?.user_id);
            const isPresent = Number.isFinite(senderId) && uniqueMembers(rawMembers).some((member) => member.id === senderId);

            if (isPresent) {
                handlers.get(name)?.forEach((handler) => handler(payload, senderId));
            }
        });
    };

    const leaveCurrent = (): void => {
        current?.leave();
        current = null;
        rawMembers = [];
    };

    const connect = (): void => {
        leaveCurrent();

        if (wantedThreadId === null) {
            return;
        }

        const threadId = wantedThreadId;
        const joined = isAway ? null : joinChannel(`thread-presence.${threadId}`);

        if (joined !== null) {
            const entry = { threadId, ...joined, listening: new Set<string>() };
            current = entry;
            joined.channel
                .here((members) => {
                    if (current === entry) {
                        rawMembers = members;
                        publish();
                    }
                })
                .joining((member) => {
                    if (current === entry) {
                        rawMembers = [...rawMembers, member];
                        publish();
                    }
                })
                .leaving((member) => {
                    if (current === entry) {
                        rawMembers = rawMembers.filter((known) => known.id !== member.id);
                        publish();
                    }
                });
            handlers.forEach((_, name) => listenFor(name));
        }

        // Without a channel the snapshot still names the thread, with nobody in it.
        snapshot = { threadId, members: [] };
        listeners.forEach((listener) => listener());
    };

    return {
        join(threadId: string): () => void {
            wantedThreadId = threadId;
            connect();

            return () => {
                if (wantedThreadId === threadId) {
                    wantedThreadId = null;
                    leaveCurrent();
                    snapshot = { threadId: null, members: [] };
                    listeners.forEach((listener) => listener());
                }
            };
        },

        /** A page that has been out of sight leaves the channel and joins again, with its whisper handlers, when it is back. */
        setAway(away: boolean): void {
            if (away === isAway) {
                return;
            }

            isAway = away;
            connect();
        },

        /** Forgets who is here while the socket is down; the channel's next `here` fills the list again. */
        forgetMembers(): void {
            rawMembers = [];
            publish();
        },

        setKnownPeople(people: PersonRef[]): void {
            knownPeople = people;
            publish();
        },

        subscribe(listener: () => void): () => void {
            listeners.add(listener);

            return () => listeners.delete(listener);
        },

        getSnapshot: (): PresenceSnapshot => snapshot,

        /** Whispers only while joined and someone else is here. */
        send(name: string, payload: object, myId: number | null): boolean {
            if (current === null || othersOf(rawMembers, myId).length === 0) {
                return false;
            }

            current.channel.whisper(name, payload);

            return true;
        },

        on(name: string, handler: WhisperHandler): () => void {
            const set = handlers.get(name) ?? new Set<WhisperHandler>();
            set.add(handler);
            handlers.set(name, set);
            listenFor(name);

            return () => set.delete(handler);
        },
    };
}
