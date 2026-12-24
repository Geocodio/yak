import { toast } from '@geocodio/console-ui';
import { router } from '@inertiajs/react';
import { homeZone } from '@/components/automations/schedule';
import { refreshThreadList } from '@/lib/threadStar';
import { update } from '@/routes/threads/idea';

type Change = { action: 'rest'; until: string | null } | { action: 'open' | 'let_go' | 'bring_back' };
type Options = { onStart?: () => void; onSuccess?: () => void; onFinish?: () => void };

/** Changes an idea and reloads the page and the sidebar. A server or a connection that fails says so in a toast of its own. */
export function changeIdea(id: string, change: Change, { onStart, onSuccess, onFinish }: Options = {}): void {
    router.put(update.url(id), change.action === 'rest' ? { ...change, timezone: homeZone() } : change, {
        preserveScroll: true,
        preserveState: true,
        onStart,
        onSuccess: () => {
            refreshThreadList();
            onSuccess?.();
        },
        onError: (errors) => toast.error(Object.values(errors)[0] ?? 'That did not work. Try again.'),
        onFinish,
    });
}
