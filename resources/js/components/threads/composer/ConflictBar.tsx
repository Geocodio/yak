import { router } from '@inertiajs/react';
import { Button, toast } from '@geocodio/console-ui';
import { useState } from 'react';
import { askToFix } from '@/threads/askToFix';

/** The row on top of the composer when the pull request has merge conflicts and nobody works on them. */
export function ConflictBar({ threadId, rowId, label }: { threadId: string; rowId: number; label: string }) {
    const [isAsking, setIsAsking] = useState(false);

    const ask = async () => {
        setIsAsking(true);

        try {
            await askToFix(threadId, rowId);
            router.reload({ only: ['composer'], showProgress: false, onFinish: () => setIsAsking(false) });
        } catch (caught) {
            setIsAsking(false);
            toast.error('Could not ask Yak to fix it', { description: caught instanceof Error ? caught.message : undefined });
        }
    };

    // The composer opens its tools row when something inside it takes focus; on a phone that moves this bar between the
    // press and the release of a tap, so focus here stays here.
    return (
        <div onFocus={(event) => event.stopPropagation()} className="flex items-center gap-3 border-b border-hair px-3.5 py-2 text-[13px] max-lg:basis-full" data-testid="thread-conflict-bar">
            <span className="min-w-0 flex-1 truncate font-semibold text-body">{label}</span>
            <Button variant="secondary" pending={isAsking} onClick={() => void ask()} data-testid="thread-conflict-fix">
                Fix merge conflicts
            </Button>
        </div>
    );
}
