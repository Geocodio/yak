import { Button, Dialog, Textarea } from '@geocodio/console-ui';
import { router } from '@inertiajs/react';
import { useState } from 'react';
import { rerun } from '@/routes/threads';

/**
 * "Run again" for one sub-thread: it starts again on the same branch and pull request. An empty brief keeps the
 * old one; a new brief replaces it. The person who presses becomes the one who asked.
 */
export function RunAgainDialog({ childId, name, onClose, onDone }: { childId: string; name: string; onClose: () => void; onDone?: () => void }) {
    const [brief, setBrief] = useState('');
    const [error, setError] = useState<string | null>(null);
    const [isSending, setIsSending] = useState(false);

    const send = () => {
        if (isSending) {
            return;
        }

        router.post(rerun.url(childId), brief.trim() === '' ? {} : { brief: brief.trim() }, {
            preserveScroll: true,
            onStart: () => {
                setIsSending(true);
                setError(null);
            },
            onSuccess: onClose,
            onError: (errors) => setError(errors.stack ?? errors.brief ?? 'Could not run it again.'),
            onFinish: () => {
                setIsSending(false);
                onDone?.();
            },
        });
    };

    return (
        <Dialog
            open
            onOpenChange={(open) => !open && !isSending && onClose()}
            title={`Run ${name} again`}
            description="It starts again on the same branch and pull request. Leave the brief empty to keep it."
            data-testid="run-again-dialog"
        >
            <div className="flex flex-col gap-3">
                <Textarea
                    autoFocus
                    rows={4}
                    value={brief}
                    maxLength={20000}
                    disabled={isSending}
                    onChange={(event) => setBrief(event.target.value)}
                    onKeyDown={(event) => {
                        if ((event.metaKey || event.ctrlKey) && event.key === 'Enter') {
                            event.preventDefault();
                            send();
                        }
                    }}
                    placeholder="New brief (optional). Say what should change."
                    aria-label="New brief"
                    data-testid="run-again-brief"
                />
                {error !== null && <p className="text-[12.5px] text-fail" role="alert" data-testid="run-again-error">{error}</p>}
                <div className="flex justify-end gap-2">
                    <Button variant="secondary" onClick={onClose} disabled={isSending}>Cancel</Button>
                    <Button variant="primary" onClick={send} pending={isSending} data-testid="run-again-send">Run again</Button>
                </div>
            </div>
        </Dialog>
    );
}
