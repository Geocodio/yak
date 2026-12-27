import { cn } from '@geocodio/console-ui';
import { useEffect, useRef, useState, type KeyboardEvent, type PointerEvent, type RefObject } from 'react';
import { conversationLimits, conversationWidthCss, DEFAULT_CONVERSATION, fitConversation } from './conversationWidth';

const KEY_STEP = 16;

type Drag = { pointerId: number; startX: number; startWidth: number; width: number };

/**
 * The line between the conversation and the open view, which a person drags to share out the room. `width` is the width the person chose; the
 * line shows and moves the one that fits now. A drag writes the width to `row` directly, so the page renders once, at its end.
 */
export function ConversationResizeHandle({ row, width, beside, onChange }: { row: RefObject<HTMLDivElement | null>; width: number; /** The width of the right rail in the same row. */ beside: number; onChange: (width: number) => void }) {
    const [rowWidth, setRowWidth] = useState(0);
    const [draggedWidth, setDraggedWidth] = useState<number | null>(null);
    const drag = useRef<Drag | null>(null);
    const limits = conversationLimits(rowWidth - beside);
    const shown = draggedWidth ?? fitConversation(width, limits);

    useEffect(() => {
        const element = row.current;

        if (element === null) {
            return;
        }

        const observer = new ResizeObserver(() => setRowWidth(element.clientWidth));
        observer.observe(element);

        return () => observer.disconnect();
    }, [row]);

    const draw = (next: number): void => row.current?.style.setProperty('--conversation-width', conversationWidthCss(next, beside));

    const end = (isKept: boolean): void => {
        const ended = drag.current;

        if (ended === null) {
            return;
        }

        drag.current = null;
        delete row.current?.dataset.resizing;
        setDraggedWidth(null);

        if (isKept && ended.width !== ended.startWidth) {
            onChange(ended.width);
        } else {
            draw(width);
        }
    };
    const latestEnd = useRef(end);
    latestEnd.current = end;

    const isDragging = draggedWidth !== null;
    useEffect(() => {
        if (!isDragging) {
            return;
        }

        // Comes before every other use of Escape, such as the one that closes a view.
        const onKeyDown = (event: globalThis.KeyboardEvent): void => {
            if (event.key === 'Escape') {
                event.preventDefault();
                event.stopImmediatePropagation();
                latestEnd.current(false);
            }
        };
        window.addEventListener('keydown', onKeyDown, true);

        return () => window.removeEventListener('keydown', onKeyDown, true);
    }, [isDragging]);
    // The view can close, or the window can turn narrow, in the middle of a drag.
    useEffect(() => () => latestEnd.current(false), []);

    const onPointerDown = (event: PointerEvent<HTMLDivElement>): void => {
        if (event.button !== 0 || !event.isPrimary || row.current === null) {
            return;
        }

        // Without this the drag selects text. It also stops the focus, so the line takes that itself.
        event.preventDefault();
        event.currentTarget.focus({ preventScroll: true });
        event.currentTarget.setPointerCapture(event.pointerId);
        drag.current = { pointerId: event.pointerId, startX: event.clientX, startWidth: shown, width: shown };
        row.current.dataset.resizing = 'true';
        setDraggedWidth(shown);
    };

    const onPointerMove = (event: PointerEvent<HTMLDivElement>): void => {
        const current = drag.current;

        if (current === null || event.pointerId !== current.pointerId) {
            return;
        }

        current.width = fitConversation(current.startWidth + event.clientX - current.startX, limits);
        draw(current.width);
        setDraggedWidth(current.width);
    };

    const onKeyDown = (event: KeyboardEvent): void => {
        if ((event.key !== 'ArrowLeft' && event.key !== 'ArrowRight') || event.altKey || event.ctrlKey || event.metaKey) {
            return;
        }

        event.preventDefault();
        const next = fitConversation(shown + (event.key === 'ArrowRight' ? KEY_STEP : -KEY_STEP), limits);

        // At a limit the key changes nothing, so a wider choice from a wider window stays.
        if (!isDragging && next !== shown) {
            onChange(next);
        }
    };

    return (
        <div
            role="separator"
            tabIndex={0}
            aria-orientation="vertical"
            aria-label="Width of the conversation"
            aria-valuenow={shown}
            aria-valuemin={limits.min}
            aria-valuemax={limits.max}
            aria-valuetext={`${shown} pixels`}
            title="Drag to change the width, double-click to reset"
            onPointerDown={onPointerDown}
            onPointerMove={onPointerMove}
            onPointerUp={(event) => event.pointerId === drag.current?.pointerId && end(true)}
            onPointerCancel={() => end(false)}
            onLostPointerCapture={() => end(false)}
            onDoubleClick={() => onChange(DEFAULT_CONVERSATION)}
            onKeyDown={onKeyDown}
            className="group absolute inset-y-0 -left-1 w-1.5 cursor-col-resize touch-none select-none focus-visible:outline-none pointer-coarse:-left-3 pointer-coarse:w-6"
            data-testid="conversation-resize-handle"
        >
            {/* Over the whole page while dragging: a frame under the pointer gets no events, and the cursor stays. */}
            {isDragging && <div className="fixed inset-0 cursor-col-resize" />}
            <span
                className={cn('pointer-events-none absolute inset-y-0 left-[3px] w-[3px] bg-hair opacity-0 transition-opacity duration-150 group-hover:opacity-100 group-focus-visible:bg-muted group-focus-visible:opacity-100 motion-reduce:transition-none pointer-coarse:left-[11px]', isDragging && 'opacity-100')}
                aria-hidden
            />
        </div>
    );
}
