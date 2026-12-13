import { PresenceStack } from '@/components/threads/people/PresenceStack';
import { othersOf } from '@/threads/presence/people';
import { useMultiplayer } from '@/threads/presence/threadPresence';
import { useLiveSnapshot } from '@/threads/presence/useLiveLayer';
import type { PersonRef } from '@/types/people';
import type { ThreadData } from '@/types/threads';

/** The people who have this thread open, in a page header. The face of a person who looks at an output follows them. */
export function ThreadPresence({ thread, following, onFollow }: { thread: ThreadData; /** The teammate this person follows. */ following: number | null; onFollow?: (person: PersonRef) => void }) {
    const { members, myId } = useMultiplayer(thread);
    const live = useLiveSnapshot();
    const followableIds = live.threadId === thread.id ? othersOf(members, myId).filter((person) => (live.state.where[person.id as number]?.spot ?? null) !== null).map((person) => person.id as number) : [];

    return <PresenceStack members={members} myId={myId} variant="header" testId="thread-presence" followableIds={followableIds} followingId={following} onFollow={onFollow} />;
}
