import { useEffect, useState } from 'react';
import { index as peopleIndex } from '@/routes/threads/people';
import type { MentionPeopleResponse, MentionPerson } from '@/types/thread-comments';

const cache = new Map<string, MentionPerson[]>();
const pending = new Map<string, Promise<MentionPerson[]>>();

function load(threadId: string): Promise<MentionPerson[]> {
    const existing = pending.get(threadId);

    if (existing !== undefined) {
        return existing;
    }

    const request = fetch(peopleIndex.url(threadId), { headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' }, credentials: 'same-origin' })
        .then(async (response) => {
            if (!response.ok) {
                throw new Error('people');
            }

            const people = ((await response.json()) as MentionPeopleResponse).people;
            cache.set(threadId, people);

            return people;
        })
        .finally(() => pending.delete(threadId));

    pending.set(threadId, request);

    return request;
}

/** The people who can see the thread, fetched once per thread and page visit, and only once `isWanted` first turns true. */
export function useMentionPeople(threadId: string, isWanted: boolean): { people: MentionPerson[] | null; failed: boolean } {
    const [people, setPeople] = useState<MentionPerson[] | null>(() => cache.get(threadId) ?? null);
    const [failed, setFailed] = useState(false);

    useEffect(() => {
        setPeople(cache.get(threadId) ?? null);
        setFailed(false);
    }, [threadId]);

    useEffect(() => {
        if (!isWanted || cache.has(threadId)) {
            return;
        }

        let isCurrent = true;
        load(threadId)
            .then((loaded) => isCurrent && setPeople(loaded))
            .catch(() => isCurrent && setFailed(true));

        return () => {
            isCurrent = false;
        };
    }, [threadId, isWanted]);

    return { people: people ?? cache.get(threadId) ?? null, failed };
}
