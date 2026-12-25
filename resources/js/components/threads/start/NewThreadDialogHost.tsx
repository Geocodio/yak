import { router, usePage } from '@inertiajs/react';
import { useEffect, useRef, useState } from 'react';
import { NewThreadDialog } from '@/components/threads/start/NewThreadDialog';
import type { StartMode } from '@/components/threads/start/startDraft';
import type { SharedProps } from '@/types/shared';
import type { SharedFile } from '@/types/threads';

type OpenOptions = { prompt?: string; mode?: StartMode; repository?: string; pullRequest?: { repo: string; number: number }; idea?: { isPrivate: boolean; files: SharedFile[] } };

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
        let isAnswered = false;
        const answer = (outcome: 'failed' | null): false => {
            isAnswered = true;
            setLoading(outcome);

            return false;
        };
        const fail = () => answer('failed');
        // Another page that opens meanwhile takes the answer away, and with it the dialog that waits for it.
        const finish = () => {
            if (!isAnswered) {
                setOpen(false);
                setLoading(null);
            }
        };
        setLoading('loading');
        // Errors of an earlier form can come with the answer; the data for this one is there all the same.
        router.reload({ only: ['newThread'], onSuccess: () => void answer(null), onError: () => void answer(null), onNetworkError: fail, onHttpException: fail, onFinish: finish });
    };

    useEffect(() => {
        const show = (event: Event) => {
            // A second press of the shortcut leaves the form, and what is typed in it, as it is. A form with the text of
            // an idea stays one, so that text is never kept as a draft.
            setInitial((current) => (open && current.idea !== undefined ? current : ((event as CustomEvent<OpenOptions | null>).detail ?? {})));
            if (!open) {
                setOpen(true);
                load();
            }
        };
        window.addEventListener('yak:open-new-thread', show);

        return () => window.removeEventListener('yak:open-new-thread', show);
    }, [open]);

    return <NewThreadDialog open={open} onOpenChange={setOpen} loading={loading} onRetry={load} initialPrompt={initial.prompt} initialMode={initial.mode} initialRepository={initial.pullRequest?.repo ?? initial.repository} initialPullRequest={initial.pullRequest} idea={initial.idea} data={newThread} />;
}
