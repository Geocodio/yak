import { Button, Sheet } from '@geocodio/console-ui';
import { useEffect, useRef, useState } from 'react';
import { FloatingBox } from '@/threads/notes/FloatingBox';
import { useMediaQuery } from '@/lib/useMediaQuery';
import { FIELD } from './CommentForm';
import { placeLabel, readyQuestions } from './places';
import type { ReviewSpot } from './types';
import type { ReviewQuestions } from './useReviewQuestions';

type Props = {
    review: ReviewQuestions;
    spot: ReviewSpot;
    /** The element of the line that was clicked. */
    anchor: HTMLElement | null;
    onClose: () => void;
};

function readDraft(key: string): string {
    try {
        return localStorage.getItem(key) ?? '';
    } catch {
        return '';
    }
}

/** Text that was not sent stays when the editor closes. */
function keepDraft(key: string, text: string): void {
    try {
        if (text === '') {
            localStorage.removeItem(key);
        } else {
            localStorage.setItem(key, text);
        }
    } catch {
        // A browser that keeps nothing still has the text until the editor closes.
    }
}

/**
 * Opens at the place a person clicked: ask Yak about it, or write a comment there. A box at the line, and on a phone a
 * sheet from the bottom with the line in view above it. Give it a `key` per place, so each keeps its own text.
 */
export function QuestionEditor({ review, spot, anchor, onClose }: Props) {
    const isPhone = !useMediaQuery('(min-width: 640px)');
    const label = placeLabel(spot.place);

    useEffect(() => {
        if (isPhone) {
            anchor?.scrollIntoView({ block: 'start', behavior: window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth' });
        }
    }, [anchor, isPhone]);

    const close = (): void => {
        onClose();
        anchor?.focus({ preventScroll: true });
    };
    const form = <EditorForm review={review} spot={spot} label={label} onClose={close} />;

    if (isPhone) {
        return (
            <Sheet open onOpenChange={(isOpen) => !isOpen && close()} side="bottom" title={`Ask about ${label}`} hideTitle data-testid="question-sheet">
                <div className="pb-2">{form}</div>
            </Sheet>
        );
    }

    return (
        <FloatingBox anchor={anchor ?? document.body} align="start" onDismiss={close} className="w-[340px] max-w-[calc(100vw-16px)] rounded-card border border-hair bg-panel p-2.5 shadow-overlay">
            {form}
        </FloatingBox>
    );
}

function EditorForm({ review, spot, label, onClose }: { review: ReviewQuestions; spot: ReviewSpot; label: string; onClose: () => void }) {
    const key = `${review.draftKey}:${spot.place}${spot.check === undefined ? '' : `:${spot.check}`}`;
    const [text, setText] = useState(() => readDraft(key));
    const [adding, setAdding] = useState(false);
    const [added, setAdded] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const field = useRef<HTMLTextAreaElement>(null);
    const isEmpty = text.trim() === '';

    useEffect(() => field.current?.focus({ preventScroll: true }), []);

    const change = (next: string): void => {
        setText(next);
        setAdded(false);
        keepDraft(key, next);
    };
    const ask = (question: string): void => {
        review.ask(spot, question);
        // A ready question leaves what the person wrote.
        if (question === text.trim()) {
            keepDraft(key, '');
        }
        onClose();
    };
    const add = async (): Promise<void> => {
        setAdding(true);
        setError(null);

        try {
            await review.addToReview(spot, text.trim());
            change('');
            setAdded(true);
        } catch (failure) {
            setError(failure instanceof Error ? failure.message : 'Yak could not add the comment. Try again.');
        }
        setAdding(false);
    };

    return (
        <div
            className="flex flex-col gap-2 font-sans text-[12.5px]"
            data-testid="question-editor"
            onKeyDown={(event) => {
                event.stopPropagation();

                if (event.key === 'Escape') {
                    onClose();
                }
            }}
        >
            <span className="font-medium text-body">{label}</span>
            {spot.quote && <p className="max-h-16 overflow-hidden rounded-control bg-panel-2 px-2 py-1 font-mono text-[11.5px] break-words text-muted">{spot.quote}</p>}
            <textarea
                ref={field}
                className={FIELD}
                rows={3}
                maxLength={4000}
                value={text}
                placeholder="Ask about this, or write a comment"
                aria-label={`Question or comment about ${label}`}
                onChange={(event) => change(event.target.value)}
                onKeyDown={(event) => {
                    if (event.key === 'Enter' && (event.metaKey || event.ctrlKey) && !isEmpty) {
                        event.preventDefault();
                        ask(text.trim());
                    }
                }}
            />
            <div className="flex flex-wrap gap-1.5">
                {readyQuestions(spot.place, spot.check).map((question) => (
                    <button key={question} type="button" className="rounded-full border border-hair px-2.5 py-1 text-[12px] text-muted hover:bg-panel-2 hover:text-body" onClick={() => ask(question)}>
                        {question}
                    </button>
                ))}
            </div>
            {!review.isOnline && <p className="text-muted" role="status">You are offline. A question goes out when you are back.</p>}
            {added && <p className="text-muted" role="status">Added to your pending review on GitHub.</p>}
            {error !== null && <p className="text-fail" role="alert">{error}</p>}
            <div className="flex justify-end gap-2">
                <Button variant="secondary" className="h-7" disabled={isEmpty || !review.isOnline} pending={adding} onClick={() => void add()}>Add to review</Button>
                <Button variant="primary" className="h-7" disabled={isEmpty} onClick={() => ask(text.trim())}>Ask Yak</Button>
            </div>
        </div>
    );
}

/**
 * A button that opens the editor at itself: "Ask about this pull request" with the place `all`, and "Ask Yak why" at a
 * check that fails with `{ place: 'all', quote: 'Check: tests', check: 'tests' }`.
 */
export function AskButton({ review, spot, label, className }: { review: ReviewQuestions; spot: ReviewSpot; label: string; className?: string }) {
    const [anchor, setAnchor] = useState<HTMLElement | null>(null);
    const button = useRef<HTMLButtonElement>(null);

    return (
        <>
            <Button ref={button} variant="secondary" className={className} onClick={() => setAnchor(button.current)}>{label}</Button>
            {anchor !== null && <QuestionEditor key={spot.place + (spot.check ?? '')} review={review} spot={spot} anchor={anchor} onClose={() => setAnchor(null)} />}
        </>
    );
}
