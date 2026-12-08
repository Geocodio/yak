import type { cursorsAt } from '@/threads/presence/liveLayer';
import { pagePosition, type FrameRect } from './frameMessages';

type Props = {
    cursors: ReturnType<typeof cursorsAt>;
    rects: Record<string, FrameRect | null>;
    scroll: { x: number; y: number };
    width: number;
    height: number;
};

/** Teammates' pointers over the frame, each at its element's box plus the fraction inside it; none for an element this frame does not have. */
export function LiveCursors({ cursors, rects, scroll, width, height }: Props) {
    return (
        <>
            {cursors.map((cursor) => {
                const rect = rects[`cursor:${cursor.person.id}`];

                if (rect == null) {
                    return null;
                }

                const { left, top } = pagePosition(rect, scroll);
                const x = left + cursor.x * rect.width;
                const y = top + cursor.y * rect.height;

                if (x < 0 || y < 0 || x > width || y > height) {
                    return null;
                }

                return (
                    <div
                        key={cursor.person.id}
                        className="live-cursor"
                        style={{ translate: `${x}px ${y}px` }}
                        data-testid="live-cursor"
                        data-person-id={cursor.person.id}
                        data-person-colour={cursor.person.colour ?? undefined}
                        data-idle={cursor.isIdle ? 'true' : 'false'}
                        data-mode={cursor.mode}
                    >
                        <svg width="14" height="18" viewBox="0 0 14 18" aria-hidden>
                            <path d="M1.5 1.5 L1.5 14 L4.8 11 L7.2 16.4 L9.4 15.4 L7 10.2 L11.6 10 Z" fill="var(--person)" stroke="var(--bg)" strokeWidth="1.5" strokeLinejoin="round" />
                        </svg>
                        {cursor.mode === 'note' && <span className="live-cursor-note" />}
                        <span className="live-cursor-tag">{cursor.person.firstName}</span>
                    </div>
                );
            })}
        </>
    );
}
