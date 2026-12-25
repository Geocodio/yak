import { router } from '@inertiajs/react';
import { Button, ConfirmDialog } from '@geocodio/console-ui';
import { Square } from 'lucide-react';
import { useState } from 'react';
import { stop } from '@/routes/threads';

/** Ends the turn that a teleport waits for. */
export function StopNowButton({ threadId, testId }: { threadId: string; testId: string }) {
    const [isConfirming, setIsConfirming] = useState(false);
    const stopNow = () => router.post(stop.url(threadId), {}, { preserveScroll: true, onFinish: () => setIsConfirming(false) });

    return (
        <>
            <Button variant="secondary" icon={<Square size={14} />} onClick={() => setIsConfirming(true)} data-testid={testId}>Stop now and teleport</Button>
            <ConfirmDialog
                open={isConfirming}
                onOpenChange={setIsConfirming}
                title="Stop now and teleport?"
                body="Yak stops mid-turn and the thread moves to the computer. The work done so far is kept."
                confirmLabel="Stop now and teleport"
                confirmTestId={`${testId}-confirm`}
                onConfirm={stopNow}
            />
        </>
    );
}
