import { useEffect, useState } from 'react';
import { missing as missingRoute } from '@/routes/threads/api-requests';

const CHUNK_SIZE = 50;

/**
 * Which of the given request ids are no longer in the thread, read once for every card of the conversation and read
 * again when `version` changes (the live `api_requests.changed` event). Null until the first answer arrives.
 */
export function useMissingRequests(threadId: string, requestIds: string[], version: number): Set<string> | null {
    const [missing, setMissing] = useState<Set<string> | null>(null);
    const key = requestIds.join(',');

    useEffect(() => {
        if (requestIds.length === 0) {
            setMissing(null);

            return;
        }

        let isCurrent = true;

        const read = (ids: string[]) =>
            fetch(missingRoute.url(threadId, { query: { ids } }), { credentials: 'same-origin', headers: { Accept: 'application/json' } }).then((response) =>
                response.ok ? (response.json() as Promise<{ missing: string[] }>).then((answer) => answer.missing) : Promise.reject(new Error('unreadable')),
            );
        const chunks = Array.from({ length: Math.ceil(requestIds.length / CHUNK_SIZE) }, (_, index) => requestIds.slice(index * CHUNK_SIZE, (index + 1) * CHUNK_SIZE));

        // The endpoint reads at most 200 ids, and a long list is a long URL, so the ids go in chunks. A chunk that fails marks nothing.
        Promise.all(chunks.map(read))
            .then((answers) => isCurrent && setMissing(new Set(answers.flat())))
            .catch(() => undefined);

        return () => {
            isCurrent = false;
        };
    // oxlint-disable-next-line react-hooks/exhaustive-deps -- keyed on the joined ids, the array is new every render
    }, [threadId, key, version]);

    return missing;
}
