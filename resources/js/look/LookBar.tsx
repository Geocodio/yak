import { Button, Spinner } from '@geocodio/console-ui';
import { Check } from 'lucide-react';
import { RESET_TEXT, goBack, keepLook, retrySave, undoLook, useLookState } from '@/look/lookStore';

const SAVE_FAILED_TEXT = 'Yak could not save your look. You still see it in this tab.';

/**
 * The bar of a look on trial or just saved, at the bottom of every page. It takes its own place in the column, so it
 * never covers the message box or the tab bar.
 */
export function LookBar() {
    const { status, error, action } = useLookState();

    if (status === 'idle') {
        return null;
    }

    const isSaving = status === 'saving';
    const isKeeping = status === 'trying' || (isSaving && action === 'keep');

    return (
        <div className="relative z-10 flex shrink-0 justify-center px-3 pt-1 pb-[max(env(safe-area-inset-bottom),0.75rem)]" data-testid="look-bar">
            <div role={status === 'failed' ? 'alert' : 'status'} className="flex max-w-full flex-wrap items-center justify-center gap-x-3 gap-y-2 rounded-card border border-hair-strong bg-panel px-3.5 py-2 text-[12.5px] text-body shadow-overlay">
                <span className="flex min-w-0 items-center gap-2">
                    {(isKeeping || status === 'failed') && <span className={`size-2 shrink-0 rounded-full ${status === 'failed' ? 'bg-fail' : 'bg-info'}`} aria-hidden="true" />}
                    {(status === 'kept' || status === 'reset') && <Check size={14} className="shrink-0 text-ok" aria-hidden="true" />}
                    {isKeeping && 'You are trying this look. Only this tab shows it.'}
                    {isSaving && !isKeeping && (
                        <>
                            <Spinner />
                            Saving
                        </>
                    )}
                    {status === 'failed' && (error ?? SAVE_FAILED_TEXT)}
                    {status === 'kept' && 'This is your look now, on all your devices.'}
                    {status === 'reset' && RESET_TEXT}
                </span>
                {isKeeping && (
                    <span className="flex items-center gap-2">
                        <Button variant="primary" pending={isSaving} pendingLabel="Saving" onClick={keepLook} data-testid="look-keep">
                            Keep it
                        </Button>
                        <Button onClick={goBack} disabled={isSaving} data-testid="look-go-back">
                            Go back
                        </Button>
                    </span>
                )}
                {status === 'failed' && (
                    <span className="flex items-center gap-2">
                        <Button variant="primary" onClick={retrySave}>
                            Try again
                        </Button>
                        <Button onClick={goBack}>Go back</Button>
                    </span>
                )}
                {(status === 'kept' || status === 'reset') && (
                    <Button onClick={undoLook} data-testid="look-undo">
                        Undo
                    </Button>
                )}
            </div>
        </div>
    );
}
