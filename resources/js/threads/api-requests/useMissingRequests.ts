import { useEffect, useState } from 'react';
import { missing as missingRoute } from '@/routes/threads/api-requests';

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

        fetch(missingRoute.url(threadId, { query: { ids: requestIds } }), { credentials: 'same-origin', headers: { Accept: 'application/json' } })
            .then((response) => (response.ok ? (response.json() as Promise<{ missing: string[] }>) : null))
            .then((answer) => isCurrent && answer !== null && setMissing(new Set(answer.missing)))
            .catch(() => undefined);

        return () => {
            isCurrent = false;
        };
    }, [threadId, key, version]);

    return missing;
}
