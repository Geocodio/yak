import { router, usePage } from '@inertiajs/react';
import { useEffect, useRef, useState } from 'react';
import { NewThreadDialog } from '@/components/threads/start/NewThreadDialog';
import type { StartMode } from '@/components/threads/start/startDraft';
import type { SharedProps } from '@/types/shared';

type OpenOptions = { prompt?: string; mode?: StartMode; repository?: string; pullRequest?: { repo: string; number: number } };

/**
 * Mounted once in the app shell; opens the new-thread dialog on `yak:open-new-thread`, loading its data with a partial reload.
 * `newThread` is an optional prop, so any full reload of the page drops it; the host keeps the last copy so an open dialog,
 * and the prompt typed into it, survives that reload.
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

    useEffect(() => {
        const show = (event: Event) => {
            setInitial((event as CustomEvent<OpenOptions | null>).detail ?? {});
            router.reload({ only: ['newThread'], onSuccess: () => setOpen(true) });
        };
        window.addEventListener('yak:open-new-thread', show);

        return () => window.removeEventListener('yak:open-new-thread', show);
    }, []);

    if (!newThread) {
        return null;
    }

    return <NewThreadDialog open={open} onOpenChange={setOpen} initialPrompt={initial.prompt} initialMode={initial.mode} initialRepository={initial.pullRequest?.repo ?? initial.repository} initialPullRequest={initial.pullRequest} {...newThread} />;
}
