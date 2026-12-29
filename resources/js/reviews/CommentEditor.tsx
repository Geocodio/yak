import { Button, Sheet, Textarea } from '@geocodio/console-ui';
import { useEffect, useRef, useState, type KeyboardEvent } from 'react';
import { keycaps } from '@/commandPalette/shortcuts';
import { isMacPlatform } from '@/commandPalette/platform';
import { placeLabel, parsePlace } from './place';
import { useReview, type Spot } from './ReviewContext';

type Props = {
    initialText?: string;
    saveLabel: string;
    /** The lines a suggestion starts from; null where a line cannot be changed. */
    suggestFrom: string | null;
    onSave: (text: string) => void;
    onCancel: () => void;
    onText?: (text: string) => void;
};

/** A block that GitHub offers as a change to commit. The fence is longer than any in the code. */
export function suggestionBlock(code: string): string {
    const fence = '`'.repeat(Math.max(3, ...[...code.matchAll(/`+/g)].map(([ticks]) => ticks.length + 1)));

    return `${fence}suggestion\n${code}\n${fence}`;
}

/** Writes one comment. Mod+Enter saves it, Mod+G suggests a changed line, and Esc closes it. */
export function CommentEditor({ initialText = '', saveLabel, suggestFrom, onSave, onCancel, onText }: Props) {
    const [text, setText] = useState(initialText);
    const field = useRef<HTMLTextAreaElement>(null);
    const isEmpty = text.trim() === '';

    useEffect(() => {
        field.current?.focus({ preventScroll: true });
        field.current?.setSelectionRange(field.current.value.length, field.current.value.length);
    }, []);

    const change = (next: string) => {
        setText(next);
        onText?.(next);
    };

    const suggest = () => {
        if (suggestFrom !== null) {
            change([text.trimEnd(), suggestionBlock(suggestFrom)].filter((part) => part !== '').join('\n\n'));
            field.current?.focus();
        }
    };

    const onKeyDown = (event: KeyboardEvent) => {
        const isMod = event.metaKey || event.ctrlKey;

        if (event.key === 'Escape') {
            event.stopPropagation();
            onCancel();
        } else if (isMod && !event.shiftKey && event.key === 'Enter') {
            event.preventDefault();
            if (!isEmpty) {
                onSave(text.trim());
            }
        } else if (isMod && event.key.toLowerCase() === 'g' && suggestFrom !== null) {
            event.preventDefault();
            suggest();
        }
    };

    return (
        <div className="flex flex-col gap-2.5" onKeyDown={onKeyDown} data-testid="review-comment-editor">
            <Textarea ref={field} value={text} onChange={(event) => change(event.target.value)} rows={3} placeholder="Write a comment for the review" aria-label="Comment" className="max-h-80 min-h-[76px] [field-sizing:content]" />
            <div className="flex flex-wrap items-center gap-2">
                <Button variant="primary" onClick={() => onSave(text.trim())} disabled={isEmpty} title={keycaps(['mod', 'Enter'], isMacPlatform()).join(' ')}>
                    {saveLabel}
                </Button>
                {suggestFrom !== null && (
                    <Button onClick={suggest} title={keycaps(['mod', 'G'], isMacPlatform()).join(' ')}>
                        Suggest a change
                    </Button>
                )}
                <Button variant="tertiary" className="ml-auto" onClick={onCancel}>
                    Cancel
                </Button>
            </div>
        </div>
    );
}

/**
 * What opens under a line that a person clicked, in the code and in the texts. Its first action adds a comment to the
 * pending review. Other things to do with a line belong here too.
 */
export function SpotEditor({ spot }: { spot: Spot }) {
    const { draft, headSha, closeSpot, texts, isPhone } = useReview();
    const place = parsePlace(spot.place);
    const label = placeLabel(spot.place, spot.startLine);
    const save = (body: string) => {
        draft.addComment({ place: spot.place, startLine: spot.startLine, headSha: spot.headSha, pageSha: headSha, body, quote: spot.quote, isKept: spot.isKept });
        texts.set(spot.textKey, '');
        closeSpot();
    };
    const editor = (
        <CommentEditor
            key={spot.textKey}
            initialText={texts.get(spot.textKey)}
            saveLabel="Add to review"
            suggestFrom={place.kind === 'code' && place.side === 'new' && !spot.isKept ? spot.quote : null}
            onSave={save}
            onCancel={closeSpot}
            onText={(text) => texts.set(spot.textKey, text)}
        />
    );

    if (isPhone) {
        return (
            <Sheet open onOpenChange={(isOpen) => !isOpen && closeSpot()} title={label} side="bottom">
                <div className="flex flex-col gap-3 pb-[calc(1rem+env(safe-area-inset-bottom))]">
                    {spot.quote !== null && <pre className="m-0 max-h-32 overflow-auto rounded-control bg-panel-2 px-3 py-2 font-mono text-[12px] whitespace-pre-wrap" tabIndex={0} aria-label="The lines">{spot.quote}</pre>}
                    {editor}
                </div>
            </Sheet>
        );
    }

    return (
        <section className="rounded-card border border-hair bg-panel p-3 font-sans text-[13px] shadow-overlay" aria-label={`Comment on ${label}`} data-testid="review-spot">
            {spot.startLine !== null && place.kind === 'code' && <p className="m-0 mb-2 text-[12px] font-medium text-muted">Lines {spot.startLine} to {place.line}</p>}
            {editor}
        </section>
    );
}
