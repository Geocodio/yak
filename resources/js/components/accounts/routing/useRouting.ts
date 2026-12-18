import { router } from '@inertiajs/react';
import { toast } from '@geocodio/console-ui';
import { useMemo, useState } from 'react';
import { update } from '@/routes/settings/claude-accounts/routes';
import type { Routing } from '@/types/claudeAccounts';
import { undoOf, withChanges, type RouteChange } from './routes';

/** The grid with the changes that are on their way to the server, so a click shows at once. */
export function useRouting<Saved extends Routing | undefined>(saved: Saved, only: string[]) {
    const [pending, setPending] = useState<RouteChange[]>([]);
    const routing = useMemo(() => (saved ? withChanges(saved, pending) : saved) as Saved, [saved, pending]);

    const send = (changes: RouteChange[], onSaved?: () => void) => {
        setPending((current) => [...changes, ...current]);
        router.put(update.url(), { routes: changes }, {
            only: [...only, 'errors'],
            preserveScroll: true,
            preserveState: true,
            async: true,
            onSuccess: onSaved,
            onError: (errors) => toast.error('Could not save the route', { description: Object.values(errors)[0] }),
            onFinish: () => setPending((current) => current.filter((change) => !changes.includes(change))),
        });
    };

    const route = (changes: RouteChange[], message: string) => {
        const undo = routing ? undoOf(routing, changes) : null;

        send(changes, () => toast.success(message, undo ? { action: { label: 'Undo', onClick: () => send(undo) } } : undefined));
    };

    return { routing, route };
}
