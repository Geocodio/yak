import { Button, Dialog } from '@geocodio/console-ui';
import { router } from '@inertiajs/react';
import { Loader2 } from 'lucide-react';
import { useEffect } from 'react';
import { signIn } from '@/routes/connections';
import type { ConnectionRow } from '@/types/connections';

const CHECK_EVERY_MS = 3000;

/**
 * The Mac app opens a service's sign-in page in the browser, which finishes the sign-in in its own session. This page
 * starts it, then reloads the connections until the row says the viewer is signed in.
 */
export function SignInWaitingDialog({ connection, onClose }: { connection: ConnectionRow | null; onClose: () => void }) {
    const connectionId = connection?.id ?? null;
    const isSignedIn = connection?.isSignedIn ?? false;

    useEffect(() => {
        if (connectionId === null) {
            return;
        }

        window.location.assign(signIn.url(connectionId));
        const timer = window.setInterval(() => router.reload({ only: ['connections'] }), CHECK_EVERY_MS);

        return () => window.clearInterval(timer);
    }, [connectionId]);

    useEffect(() => {
        if (isSignedIn) {
            onClose();
        }
    }, [isSignedIn, onClose]);

    return (
        <Dialog
            open={connection !== null}
            onOpenChange={(open) => !open && onClose()}
            title={`Sign in to ${connection?.name ?? ''} in your browser`}
            description="Your browser opened the sign-in page. It must be signed in to Yak as you."
            width="w-[30rem]"
            footer={
                <>
                    <Button variant="tertiary" onClick={onClose}>Close</Button>
                    <Button variant="secondary" onClick={() => connectionId !== null && window.location.assign(signIn.url(connectionId))} data-testid="connection-sign-in-again">Open the sign-in again</Button>
                </>
            }
        >
            <p className="flex items-center gap-2 text-[13px] text-muted" role="status" data-testid="connection-sign-in-waiting">
                <Loader2 className="size-3.5 animate-spin motion-reduce:animate-none" aria-hidden />
                Waiting for the sign-in. This closes by itself when it is done.
            </p>
        </Dialog>
    );
}
