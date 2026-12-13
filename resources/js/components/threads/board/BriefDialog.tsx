import { Button, Dialog, Textarea } from '@geocodio/console-ui';
import { useState } from 'react';

type Props = {
    title: string;
    description: string;
    brief: string;
    sendLabel: string;
    isPending: boolean;
    error: string | null;
    onSend: (brief: string) => void;
    onClose: () => void;
};

/** The brief of one part as a person can change it, before the start or for another run. */
export function BriefDialog({ title, description, brief, sendLabel, isPending, error, onSend, onClose }: Props) {
    const [text, setText] = useState(brief);
    const canSend = text.trim() !== '' && !isPending;

    return (
        <Dialog open onOpenChange={(open) => !open && !isPending && onClose()} title={title} description={description} width="w-[520px]" data-testid="board-brief-dialog">
            <form
                className="flex flex-col gap-3"
                onSubmit={(event) => {
                    event.preventDefault();
                    if (canSend) {
                        onSend(text.trim());
                    }
                }}
            >
                <Textarea
                    autoFocus
                    rows={7}
                    maxLength={20000}
                    value={text}
                    disabled={isPending}
                    onChange={(event) => setText(event.target.value)}
                    onKeyDown={(event) => {
                        if (event.key === 'Enter' && (event.metaKey || event.ctrlKey)) {
                            event.preventDefault();
                            event.currentTarget.form?.requestSubmit();
                        }
                    }}
                    aria-label="Brief"
                    data-testid="board-brief-text"
                />
                {error !== null && (
                    <p className="text-[12.5px] text-fail" role="alert" data-testid="board-brief-error">
                        {error}
                    </p>
                )}
                <div className="flex justify-end gap-2">
                    <Button variant="secondary" onClick={onClose} disabled={isPending}>
                        Cancel
                    </Button>
                    <Button type="submit" variant="primary" pending={isPending} disabled={!canSend} data-testid="board-brief-send">
                        {sendLabel}
                    </Button>
                </div>
            </form>
        </Dialog>
    );
}
