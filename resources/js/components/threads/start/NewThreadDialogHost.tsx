import { router, usePage } from '@inertiajs/react';
import { useCallback, useEffect, useRef, useState } from 'react';
import { NewThreadDialog } from '@/components/threads/start/NewThreadDialog';
import type { StartMode } from '@/components/threads/start/startDraft';
import { form as newThreadForm } from '@/routes/threads/new';
import type { PickedTicket } from '@/types/linear';
import type { ProjectRef } from '@/types/projects';
import type { SharedProps } from '@/types/shared';
import type { IdeaStart } from '@/types/threads';

type OpenOptions = { prompt?: string; mode?: StartMode; repository?: string; pullRequest?: { repo: string; number: number }; idea?: IdeaStart; project?: ProjectRef; ticket?: PickedTicket };
type FormData = NonNullable<SharedProps['newThread']>;

/**
 * Mounted once in the app shell; opens the new-thread dialog on `yak:open-new-thread`. The data of the form is read ahead,
 * on the first page and again on every other one, because a started thread or a changed setting changes it. So the dialog
 * opens with the form in it. Each opening reads it once more, behind the form, for a tab that stood still for long.
 */
export function NewThreadDialogHost() {
    const { props: { newThread: reloaded }, url } = usePage<SharedProps>();
    const [data, setData] = useState<FormData>();
    const [hasFailed, setHasFailed] = useState(false);
    const [open, setOpen] = useState(false);
    const [opening, setOpening] = useState<{ count: number; options: OpenOptions }>({ count: 0, options: {} });
    const reading = useRef<AbortController | null>(null);

    const load = useCallback(async () => {
        reading.current?.abort();
        const controller = new AbortController();
        reading.current = controller;
        setHasFailed(false);
        try {
            const response = await fetch(newThreadForm.url(), { headers: { Accept: 'application/json' }, credentials: 'same-origin', signal: controller.signal });
            if (!response.ok) {
                throw new Error(`Request failed (${response.status})`);
            }
            const answer = (await response.json()) as FormData;
            if (!controller.signal.aborted) {
                setData(answer);
            }
        } catch {
            if (!controller.signal.aborted) {
                setHasFailed(true);
            }
        } finally {
            if (reading.current === controller) {
                reading.current = null;
            }
        }
    }, []);

    const path = url.split(/[?#]/)[0];
    useEffect(() => {
        void load();

        return () => reading.current?.abort();
    }, [path, load]);

    // A saved setting, such as the default visibility, changes the form while the page stays the same.
    useEffect(() => router.on('finish', ({ detail: { visit } }) => {
        if (visit.method !== 'get') {
            void load();
        }
    }), [load]);

    // The form reloads the prop itself when an account or access to a repository arrives.
    useEffect(() => {
        if (reloaded) {
            setData(reloaded);
        }
    }, [reloaded]);

    useEffect(() => {
        const show = (event: Event) => {
            const options = (event as CustomEvent<OpenOptions | null>).detail ?? {};
            // A second press of the shortcut leaves the form, its ticket and what is typed in it as they are. A form with the text of
            // an idea stays one, so that text is never kept as a draft.
            setOpening((current) => (open ? (current.options.idea !== undefined ? current : { ...current, options: { ticket: current.options.ticket, ...options } }) : { count: current.count + 1, options }));
            if (!open) {
                setOpen(true);
                if (reading.current === null) {
                    void load();
                }
            }
        };
        window.addEventListener('yak:open-new-thread', show);

        return () => window.removeEventListener('yak:open-new-thread', show);
    }, [open, load]);

    const { count, options } = opening;

    return <NewThreadDialog open={open} onOpenChange={setOpen} openingCount={count} hasFailed={hasFailed} onRetry={() => void load()} initialPrompt={options.prompt} initialMode={options.mode} initialRepository={options.pullRequest?.repo ?? options.repository} initialPullRequest={options.pullRequest} idea={options.idea} initialProject={options.project} pickedTicket={options.ticket} onTicketDrop={() => setOpening((current) => ({ ...current, options: { ...current.options, ticket: undefined } }))} data={data} />;
}
