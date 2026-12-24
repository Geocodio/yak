import { router, usePage } from '@inertiajs/react';
import { useEffect, useRef, useState } from 'react';
import { NewThreadDialog } from '@/components/threads/start/NewThreadDialog';
import type { SharedProps } from '@/types/shared';

type OpenOptions = { prompt?: string; repository?: string; pullRequest?: { repo: string; number: number } };

/**
 * Mounted once in the app shell; opens the new-thread dialog on `yak:open-new-thread`, loading its data with a partial reload.
 * `newThread` is an optional prop, so any full reload of the page drops it; the host keeps the last copy so an open dialog,
 * and the prompt typed into it, survives that reload. Each opening asks for it again, so the form starts from the latest picks.
 */
export function NewThreadDialogHost() {
    const loaded = usePage<SharedProps>().props.newThread;
    const lastLoaded = useRef(loaded);
    if (loaded) {
        lastLoaded.current = loaded;
    }
    const newThread = loaded ?? lastLoaded.current;
    const [open, setOpen] = useState(false);
    const [initial, setInitial] = useState<OpenOptions>({});
    const [loading, setLoading] = useState<'loading' | 'failed' | null>(null);

    const load = () => {
        const fail = (): false => {
            setLoading('failed');

            return false;
        };
        setLoading('loading');
        router.reload({ only: ['newThread'], onSuccess: () => setLoading(null), onNetworkError: fail, onHttpException: fail });
    };

    useEffect(() => {
        const show = (event: Event) => {
            setInitial((event as CustomEvent<OpenOptions | null>).detail ?? {});
            // A second press of the shortcut leaves the form, and what is typed in it, as it is.
            if (!open) {
                setOpen(true);
                load();
            }
        };
        window.addEventListener('yak:open-new-thread', show);

        return () => window.removeEventListener('yak:open-new-thread', show);
    }, [open]);

    return <NewThreadDialog open={open} onOpenChange={setOpen} loading={loading} onRetry={load} initialPrompt={initial.prompt} initialRepository={initial.pullRequest?.repo ?? initial.repository} initialPullRequest={initial.pullRequest} data={newThread} />;
}
