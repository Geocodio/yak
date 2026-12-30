import { Button, Sheet, Textarea } from '@geocodio/console-ui';
import { useEffect, useRef, useState, type KeyboardEvent } from 'react';
import { keycaps } from '@/commandPalette/shortcuts';
import { isMacPlatform } from '@/commandPalette/platform';
import { placeLabel, parsePlace } from './place';
import { useQuestions } from './questions/context';
import { readyQuestions } from './questions/places';
import { useReview, type Spot } from './ReviewContext';

type Props = {
    initialText?: string;
    saveLabel: string;
    /** The lines a suggestion starts from; null where a line cannot be changed. */
    suggestFrom: string | null;
    onSave: (text: string) => void;
    onCancel: () => void;
    onText?: (text: string) => void;
    /** Offers to ask Yak about the place, with the typed text or one of the ready questions. */
    ask?: { ready: string[]; onAsk: (question: string) => void };
};

/** A block that GitHub offers as a change to commit. The fence is longer than any in the code. */
export function suggestionBlock(code: string): string {
    const fence = '`'.repeat(Math.max(3, ...[...code.matchAll(/`+/g)].map(([ticks]) => ticks.length + 1)));

    return `${fence}suggestion\n${code}\n${fence}`;
}

/** Writes one comment. Mod+Enter saves it, Mod+G suggests a changed line, and Esc closes it. */
export function CommentEditor({ initialText = '', saveLabel, suggestFrom, onSave, onCancel, onText, ask }: Props) {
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
            <Textarea ref={field} value={text} onChange={(event) => change(event.target.value)} rows={3} placeholder={ask === undefined ? 'Write a comment for the review' : 'Ask Yak, or write a comment'} aria-label="Comment" className="max-h-80 min-h-[76px] [field-sizing:content]" />
            {ask !== undefined && (
                <div className="flex flex-wrap gap-1.5" role="group" aria-label="Ask Yak">
                    {ask.ready.map((question) => (
                        <button key={question} type="button" className="cursor-pointer rounded-full border border-hair px-2.5 py-1 text-[12px] text-muted hover:bg-panel-2 hover:text-body max-lg:min-h-9" onClick={() => ask.onAsk(question)}>
                            {question}
                        </button>
                    ))}
                </div>
            )}
            <div className="flex flex-wrap items-center gap-2">
                <Button variant="primary" onClick={() => onSave(text.trim())} disabled={isEmpty} title={keycaps(['mod', 'Enter'], isMacPlatform()).join(' ')}>
                    {saveLabel}
                </Button>
                {ask !== undefined && (
                    <Button onClick={() => ask.onAsk(text.trim())} disabled={isEmpty}>
                        Ask Yak
                    </Button>
                )}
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
 * What opens under a line that a person clicked, in the code and in the texts. It adds a comment to the pending review
 * or asks Yak about the line.
 */
export function SpotEditor({ spot }: { spot: Spot }) {
    const { draft, headSha, closeSpot, texts, isPhone } = useReview();
    const questions = useQuestions();
    const place = parsePlace(spot.place);
    const label = placeLabel(spot.place, spot.startLine);
    const save = (body: string) => {
        draft.addComment({ place: spot.place, startLine: spot.startLine, headSha: spot.headSha, pageSha: headSha, body, quote: spot.quote, isKept: spot.isKept });
        texts.set(spot.textKey, '');
        closeSpot();
    };
    const ask = (question: string) => {
        questions.ask({ place: spot.place, quote: spot.quote }, question);
        // A ready question leaves what the person typed.
        if (question === texts.get(spot.textKey)?.trim()) {
            texts.set(spot.textKey, '');
        }
        closeSpot();
    };

    const box = useRef<HTMLElement>(null);

    // The sheet covers the lower half of a phone, so the line goes to the top, where it stays in view. On a wider screen
    // the editor of a low line opens below the fold, so it scrolls just far enough to show.
    useEffect(() => {
        if (!isPhone) {
            box.current?.scrollIntoView({ block: 'nearest' });

            return undefined;
        }

        const frame = requestAnimationFrame(() => {
            const picked = document.querySelector<HTMLElement>('[data-picked], .note-range-selected');

            if (picked !== null) {
                // Room for the header of a file, which stays at the top.
                picked.style.scrollMarginTop = '4rem';
                picked.scrollIntoView({ block: 'start', behavior: window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth' });
            }
        });

        return () => cancelAnimationFrame(frame);
    }, [isPhone, spot.textKey, spot.place]);

    const editor = (
        <>
        <CommentEditor
            key={spot.textKey}
            initialText={texts.get(spot.textKey)}
            saveLabel="Add to review"
            suggestFrom={place.kind === 'code' && place.side === 'new' && !spot.isKept ? spot.quote : null}
            onSave={save}
            onCancel={closeSpot}
            onText={(text) => texts.set(spot.textKey, text)}
            ask={{ ready: readyQuestions(spot.place), onAsk: ask }}
        />
        {!questions.isOnline && <p className="m-0 mt-2 text-[12px] text-muted" role="status">You are offline. A question goes out when you are back.</p>}
        </>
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
        <section ref={box} className="scroll-my-2 rounded-card border border-hair bg-panel p-3 font-sans text-[13px] shadow-overlay" aria-label={`Ask or comment on ${label}`} data-testid="review-spot">
            {spot.startLine !== null && place.kind === 'code' && <p className="m-0 mb-2 text-[12px] font-medium text-muted">Lines {spot.startLine} to {place.line}</p>}
            {editor}
        </section>
    );
}
