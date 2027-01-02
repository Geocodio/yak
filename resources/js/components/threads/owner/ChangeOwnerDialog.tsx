import { Button, Dialog, Select } from '@geocodio/console-ui';
import { router } from '@inertiajs/react';
import { useCallback, useEffect, useState } from 'react';
import { fetchJsonWithRetry } from '@/lib/fetchJsonWithRetry';
import { refreshThreadList } from '@/lib/threadStar';
import { update } from '@/routes/threads/owner';
import { show } from '@/routes/threads/share';
import type { ThreadShareState } from '@/types/thread-share';
import type { ThreadData } from '@/types/threads';

const SAVE_FAILED = 'Could not change the owner. Try again.';

/** Hands the thread and its sub-threads to a teammate. The sharing answer lists who can open its repositories. */
export function ChangeOwnerDialog({ thread, onClose }: { thread: ThreadData; onClose: () => void }) {
    const [people, setPeople] = useState<ThreadShareState['people'] | null>(null);
    const [hasLoadFailed, setHasLoadFailed] = useState(false);
    const [userId, setUserId] = useState('');
    const [isSaving, setIsSaving] = useState(false);
    const [error, setError] = useState<string | null>(null);

    const load = useCallback(() => {
        setHasLoadFailed(false);
        fetchJsonWithRetry<ThreadShareState>(show.url(thread.id))
            .then((loaded) => setPeople(loaded.people.filter(({ role }) => role === null)))
            .catch(() => setHasLoadFailed(true));
    }, [thread.id]);

    useEffect(load, [load]);

    const fail = () => {
        setError(SAVE_FAILED);

        return false;
    };
    const save = () => {
        setError(null);
        router.put(update.url(thread.id), { user_id: Number(userId) }, {
            preserveScroll: true,
            preserveState: true,
            onStart: () => setIsSaving(true),
            onFinish: () => setIsSaving(false),
            onSuccess: () => { refreshThreadList(); onClose(); },
            onError: (errors) => setError(errors.user_id ?? SAVE_FAILED),
            onHttpException: fail,
            onNetworkError: fail,
        });
    };

    return (
        <Dialog
            open
            onOpenChange={(open) => !open && !isSaving && onClose()}
            title="Change owner"
            description="The thread moves to the new owner's list, and Yak asks and tells them from then on. Sub-threads follow."
            width="w-[min(440px,100vw)]"
            data-testid="change-owner-dialog"
            footer={
                <div className="flex justify-end gap-2">
                    <Button variant="tertiary" disabled={isSaving} onClick={onClose}>Cancel</Button>
                    <Button variant="primary" disabled={userId === '' || isSaving} pending={isSaving} onClick={save} data-testid="change-owner-submit">Change owner</Button>
                </div>
            }
        >
            {hasLoadFailed ? (
                <div className="flex items-center justify-between gap-2 text-[13px] text-fail" role="alert">
                    Could not load the people.
                    <Button variant="tertiary" onClick={load}>Try again</Button>
                </div>
            ) : (
                <div className="flex flex-col gap-1.5">
                    <label htmlFor="change-owner-person" className="text-[13px] font-medium text-body">New owner</label>
                    <Select
                        id="change-owner-person"
                        options={[{ value: '', label: people === null ? 'Loading…' : people.length === 0 ? 'Nobody else can open this thread' : 'Pick a person' }, ...(people ?? []).map(({ id, name }) => ({ value: String(id), label: name }))]}
                        value={userId}
                        onChange={(value) => setUserId(value ?? '')}
                        disabled={people === null || people.length === 0 || isSaving}
                        data-testid="change-owner-person"
                    />
                    {error !== null && <p className="text-[13px] text-fail" role="alert" data-testid="change-owner-error">{error}</p>}
                </div>
            )}
        </Dialog>
    );
}
