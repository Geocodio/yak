import { Button, cn } from '@geocodio/console-ui';
import { useEffect, useRef, type ClipboardEvent } from 'react';
import { methodTone } from './methodTone';

const methods = ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'];

type Props = {
    method: string;
    path: string;
    /** The app's host, greyed in front of the path; null without an address. */
    host: string | null;
    isNew: boolean;
    isSending: boolean;
    isDisabled: boolean;
    onMethod: (method: string) => void;
    onPath: (path: string) => void;
    onPathBlur: () => void;
    /** Gets the pasted text first; true when it was a curl command and was taken. */
    onPaste: (text: string) => boolean;
};

/** The method, the path and the Send button. A new request starts with the path in focus. */
export function AddressBar({ method, path, host, isNew, isSending, isDisabled, onMethod, onPath, onPathBlur, onPaste }: Props) {
    const pathInput = useRef<HTMLInputElement>(null);

    useEffect(() => {
        if (isNew) {
            pathInput.current?.focus();
        }
    }, [isNew]);

    const paste = (event: ClipboardEvent<HTMLInputElement>) => {
        if (onPaste(event.clipboardData.getData('text'))) {
            event.preventDefault();
        }
    };

    return (
        <div className="flex items-center gap-2 px-3 pt-3 @max-[44rem]:flex-wrap">
            <div className="flex min-w-0 flex-1 items-center rounded-control border border-hair bg-app focus-within:border-accent @max-[44rem]:basis-full">
                <select aria-label="Method" value={method} onChange={(event) => onMethod(event.target.value)} className={cn('shrink-0 cursor-pointer border-r border-hair bg-transparent py-1.5 pl-2.5 pr-1 font-mono text-[12px] font-semibold outline-none', methodTone(method))}>
                    {methods.map((candidate) => (
                        <option key={candidate}>{candidate}</option>
                    ))}
                </select>
                {host !== null && <span className="shrink-0 pl-1.5 font-mono text-[12.5px] text-faint" data-testid="api-host">{host}</span>}
                <input
                    ref={pathInput}
                    aria-label="Path"
                    value={path}
                    onChange={(event) => onPath(event.target.value)}
                    onBlur={onPathBlur}
                    onPaste={paste}
                    placeholder="Type a path, or pick an endpoint below"
                    spellCheck={false}
                    className="min-w-0 flex-1 bg-transparent py-1.5 pr-2.5 font-mono text-[12.5px] text-body outline-none placeholder:text-faint"
                />
            </div>
            <Button type="submit" variant="primary" className="@max-[44rem]:w-full" disabled={isDisabled || isSending} data-testid="api-send">
                {isSending ? 'Sending' : 'Send'}
            </Button>
        </div>
    );
}
