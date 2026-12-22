import { Button, Dialog } from '@geocodio/console-ui';
import { useState, type ReactNode } from 'react';
import { usePublicRepoLimits } from '@/threads/usePublicRepoLimits';
import { privatePublishCopy } from './privatePublishCopy';

/**
 * Wraps a button whose label does not say that it publishes. When the thread is not team-visible
 * the click asks for confirmation first; otherwise it goes straight to onConfirm.
 */
export function PrivatePublishGate({
    required,
    onConfirm,
    children,
}: {
    required: boolean;
    onConfirm: () => void;
    children: (open: () => void) => ReactNode;
}) {
    const [isOpen, setIsOpen] = useState(false);
    const copy = privatePublishCopy(usePublicRepoLimits() !== undefined);

    const confirm = () => {
        setIsOpen(false);
        onConfirm();
    };

    return (
        <>
            {children(required ? () => setIsOpen(true) : onConfirm)}
            {isOpen && (
                <Dialog
                    open
                    onOpenChange={(open) => !open && setIsOpen(false)}
                    title={copy.title}
                    data-testid="private-publish-dialog"
                    footer={
                        <div className="flex items-center justify-end gap-2">
                            <Button variant="tertiary" onClick={() => setIsOpen(false)}>Cancel</Button>
                            <Button variant="primary" onClick={confirm} data-testid="private-publish-confirm">{copy.confirmLabel}</Button>
                        </div>
                    }
                >
                    <p className="text-[13px]">{copy.message}</p>
                </Dialog>
            )}
        </>
    );
}
