import { Button } from '@geocodio/console-ui';
import { CornerDownLeft } from 'lucide-react';
import { useEffect, useId, useRef, useState } from 'react';
import { similarLead } from './holdReply';

/** The longest scope the server takes. */
const SCOPE_LIMIT = 200;

/** True when nothing is left of the scope once its spaces and full stop go. */
const isBlank = (scope: string): boolean => scope.trim().replace(/\.$/, '').trim() === '';

/**
 * The sentence that Allow similar sends, with Yak's draft of the scope selected for the person to edit in place.
 * Enter sends and Esc cancels.
 */
export function ScopeEditor({ draft, isPending, onSend, onCancel }: { draft: string; isPending: boolean; onSend: (scope: string) => void; onCancel: () => void }) {
    const [scope, setScope] = useState(draft);
    const input = useRef<HTMLInputElement>(null);
    const id = useId();

    useEffect(() => {
        input.current?.focus();
        input.current?.select();
    }, []);

    return (
        <form
            className="mt-3.5"
            noValidate
            data-testid="hold-scope-editor"
            onSubmit={(event) => {
                event.preventDefault();
                if (!isBlank(scope) && !isPending) {
                    onSend(scope.trim());
                }
            }}
            onKeyDown={(event) => {
                if (event.key === 'Escape' && !isPending) {
                    event.preventDefault();
                    event.stopPropagation();
                    onCancel();
                }
            }}
        >
            <div className="flex cursor-text flex-wrap items-center gap-x-1 gap-y-0.5 rounded-control border border-hair-strong bg-panel px-2.5 py-[5px] text-[13px] leading-5 shadow-card transition-[border-color,box-shadow] duration-(--duration-quick) focus-within:border-accent focus-within:ring-3 focus-within:ring-accent-soft hover:border-faint focus-within:hover:border-accent motion-reduce:transition-none @max-[34rem]:text-[16px] @max-[34rem]:leading-[22px]" onClick={() => input.current?.focus()}>
                <label htmlFor={id} className="whitespace-nowrap text-muted">
                    {similarLead}
                </label>
                <input
                    ref={input}
                    id={id}
                    value={scope}
                    onChange={(event) => setScope(event.target.value)}
                    maxLength={SCOPE_LIMIT}
                    autoComplete="off"
                    spellCheck={false}
                    enterKeyHint="send"
                    disabled={isPending}
                    className="-mx-0.5 max-w-full min-w-[6ch] rounded-[3px] bg-accent-soft px-1 text-body outline-0 [field-sizing:content] disabled:opacity-60"
                    data-testid="hold-scope-input"
                />
                <span className="-ml-1 text-muted" aria-hidden>
                    .
                </span>
            </div>
            <div className="mt-2.5 flex flex-wrap gap-2 @max-[34rem]:flex-col @max-[34rem]:*:h-11 @max-[34rem]:*:w-full">
                <Button type="submit" variant="primary" pending={isPending} disabled={isBlank(scope)} data-testid="hold-scope-send">
                    Send
                    <CornerDownLeft className="size-3 opacity-70" aria-hidden />
                </Button>
                <Button variant="tertiary" onClick={onCancel} disabled={isPending} data-testid="hold-scope-cancel">
                    Cancel
                </Button>
            </div>
        </form>
    );
}
