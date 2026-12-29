import { cn } from '@geocodio/console-ui';
import { Fragment, useEffect, useMemo, useRef, useState, type MouseEvent, type ReactNode } from 'react';
import { createPortal } from 'react-dom';
import { DraftCard } from './CommentCards';
import { SpotEditor } from './CommentEditor';
import { useQuestions } from './questions/context';
import { PlaceQuestions } from './questions/QuestionsList';
import { useReview } from './ReviewContext';

const LINE = '[data-line]';

/** Where the notes of a line go: right after its block, or inside an item before the list under it. */
function placeHost(block: HTMLElement, host: HTMLElement): void {
    const row = block.closest('tr');
    const table = row?.closest('table');

    if (table) {
        table.after(host);
    } else if (block.tagName === 'LI') {
        block.insertBefore(host, block.querySelector(':scope > ul, :scope > ol'));
    } else {
        block.after(host);
    }
}

/**
 * A text whose lines take comments and questions, such as the description or an issue. A click on a line opens the editor under it, and
 * each line has a button for the keyboard. `placeOf` gives the place of a line, and `children` draws the text.
 */
export function AnnotatedText({ html, placeOf, children }: { html: string; placeOf: (line: number) => string; children: ReactNode }) {
    const { draft, spot, openSpot, isPhone, areCommentsShown, headSha, shownText } = useReview();
    const scrolledTo = useRef<number | null>(null);
    const container = useRef<HTMLDivElement>(null);
    const [hosts, setHosts] = useState<Map<string, HTMLElement>>(new Map());
    const [lines, setLines] = useState<number[]>([]);

    // The text is HTML of the server, so React does not know its lines.
    useEffect(() => {
        const blocks = [...(container.current?.querySelectorAll<HTMLElement>(LINE) ?? [])];
        const buttons = blocks.map((block) => {
            const button = document.createElement('button');
            button.type = 'button';
            button.className = 'text-line-button';
            button.textContent = '+';
            button.setAttribute('aria-label', `Ask or comment on: ${(block.textContent ?? '').trim().slice(0, 60)}`);
            (block.tagName === 'TR' ? (block.querySelector('td, th') ?? block) : block).prepend(button);

            return button;
        });
        setLines(blocks.map((block) => Number(block.dataset.line)));

        return () => buttons.forEach((button) => button.remove());
    }, [html]);

    const places = useMemo(() => new Map(lines.map((line) => [placeOf(line), line])), [lines, placeOf]);
    const comments = areCommentsShown ? draft.comments.filter(({ place }) => places.has(place)) : [];
    const open = spot !== null && places.has(spot.place) ? spot : null;
    const asked = useQuestions().shownPlaces.filter((place) => places.has(place));
    const used = [...new Set([...comments.map(({ place }) => place), ...asked, ...(open === null || isPhone ? [] : [open.place])])];
    const usedKey = used.join('\n');

    useEffect(() => {
        const next = new Map<string, HTMLElement>();
        usedKey.split('\n').forEach((place) => {
            const block = container.current?.querySelector<HTMLElement>(`[data-line="${places.get(place)}"]`);

            if (block) {
                const host = document.createElement('div');
                host.className = 'text-line-notes';
                placeHost(block, host);
                next.set(place, host);
            }
        });
        setHosts(next);

        return () => next.forEach((host) => host.remove());
    }, [usedKey, places, html]);

    useEffect(() => {
        const picked = places.get(open?.place ?? shownText?.place ?? '');
        const block = picked === undefined ? null : container.current?.querySelector<HTMLElement>(`[data-line="${picked}"]`);
        block?.setAttribute('data-picked', '');

        // A live update of the text must not move a person who scrolled on.
        if (block && open === null && shownText !== null && scrolledTo.current !== shownText.key) {
            scrolledTo.current = shownText.key;
            block.scrollIntoView({ block: 'center' });
        }

        return () => block?.removeAttribute('data-picked');
    }, [open, shownText, places, html]);

    const pick = (event: MouseEvent) => {
        const target = event.target as Element;
        const block = target.closest<HTMLElement>(LINE);
        const isOwnButton = target.closest('.text-line-button') !== null;

        if (block === null || target.closest('.text-line-notes') !== null || (!isOwnButton && (target.closest('a, button, input, summary, img, video') !== null || window.getSelection()?.isCollapsed === false))) {
            return;
        }

        const place = placeOf(Number(block.dataset.line));
        const copy = block.cloneNode(true) as HTMLElement;
        copy.querySelectorAll('.text-line-button, .text-line-notes, ul, ol').forEach((part) => part.remove());
        openSpot({ place, startLine: null, quote: (copy.textContent ?? '').trim().slice(0, 1000) || null, headSha, isKept: true, textKey: place });
    };

    return (
        <div ref={container} onClick={pick} className="annotated-text" data-testid="annotated-text">
            {children}
            {used.map((place) => {
                const host = hosts.get(place);

                return host === undefined ? null : (
                    <Fragment key={place}>
                        {createPortal(
                            <div className="my-2 flex flex-col gap-2">
                                {comments.filter((comment) => comment.place === place).map((comment, index) => <DraftCard key={index} comment={comment} />)}
                                {asked.includes(place) && <PlaceQuestions place={place} />}
                                {open?.place === place && !isPhone && <SpotEditor spot={open} />}
                            </div>,
                            host,
                        )}
                    </Fragment>
                );
            })}
            {open !== null && isPhone && <SpotEditor spot={open} />}
        </div>
    );
}

/** Comments on a text whose line is gone, because somebody changed the text since. */
export function LostComments({ prefix, html }: { prefix: string; html: string }) {
    const { draft } = useReview();
    const known = useMemo(() => new Set([...html.matchAll(/data-line="(\d+)"/g)].map(([, line]) => `${prefix}${line}`)), [html, prefix]);
    const lost = draft.comments.filter(({ place }) => place.startsWith(prefix) && !known.has(place));

    return lost.length === 0 ? null : (
        <div className={cn('mb-4 flex flex-col gap-2')}>
            {lost.map((comment, index) => <DraftCard key={index} comment={comment} label="On a line that changed since" />)}
        </div>
    );
}
