import { csrfToken } from '@/lib/csrfToken';
import { warm } from '@/routes/threads/preview';
import { isWarmDue } from './warmOnRest.logic';

export { REST_MILLISECONDS, WARMING_PANELS, warmsOnRest } from './warmOnRest.logic';

const lastWarmedAt = new Map<string, number>();

/** Asks the server to wake the sandbox and start the dev server, at most once a minute per thread. */
export function warmThread(threadId: string, now: number = Date.now()): void {
    if (!isWarmDue(lastWarmedAt.get(threadId), now)) {
        return;
    }

    lastWarmedAt.set(threadId, now);
    void fetch(warm.url(threadId), { method: 'POST', credentials: 'same-origin', headers: { 'X-XSRF-TOKEN': csrfToken(), Accept: 'application/json' } }).catch(() => undefined);
}
