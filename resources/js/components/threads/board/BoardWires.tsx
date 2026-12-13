import { useEffect, useRef, useState, type RefObject } from 'react';
import { useMediaQuery } from '@/lib/useMediaQuery';
import type { BoardRow } from '@/types/redesign';

type Geometry = { trunk: string; branches: Record<string, { line: string; travel: string }> };
type Dot = { id: string; key: string; direction: 'sent' | 'received' };

/** A corner of this radius joins a branch to the trunk. */
const CORNER = 8;

/**
 * Lines and dots share one path, measured from the icons, so a dot sits exactly on its line. The line ends at the edge of
 * a row's icon; the dot's path runs on to its centre, and the icon's own background hides it there.
 */
function measure(card: HTMLElement): Geometry | null {
    const lead = card.querySelector('[data-board-lead]')?.getBoundingClientRect();

    if (lead === undefined) {
        return null;
    }

    const frame = card.getBoundingClientRect();
    const originX = frame.left + card.clientLeft;
    const originY = frame.top + card.clientTop;
    const x = Math.round(lead.left + lead.width / 2 - originX) + 0.5;
    const top = Math.round(lead.bottom - originY);
    const branches: Geometry['branches'] = {};
    let last = top;

    card.querySelectorAll<HTMLElement>('[data-board-node]').forEach((node) => {
        const box = node.getBoundingClientRect();
        const y = Math.round(box.top + box.height / 2 - originY) + 0.5;
        const left = Math.round(box.left - originX);
        const corner = `Q${x} ${y} ${x + CORNER} ${y}`;
        last = y - CORNER;
        branches[node.dataset.boardNode as string] = {
            line: `M${x} ${y - CORNER}${corner}H${left - 2}`,
            travel: `M${x} ${top - lead.height / 2}V${y - CORNER}${corner}H${left + box.width / 2}`,
        };
    });

    return { trunk: `M${x} ${top}V${last}`, branches };
}

/** The messages that arrived since the last look, as dots. The first look only remembers what is there. */
function useDots(rows: BoardRow[]): { dots: Dot[]; remove: (id: string) => void } {
    const seen = useRef<Map<string, number> | null>(null);
    const [dots, setDots] = useState<Dot[]>([]);

    useEffect(() => {
        const newest = new Map(rows.map((row) => [row.key, Math.max(-1, ...row.messages.map((message) => message.id))]));
        const before = seen.current;
        seen.current = newest;

        if (before === null) {
            return;
        }

        const arrived = rows.flatMap((row) =>
            row.messages
                .filter((message) => message.id > (before.get(row.key) ?? -1))
                .slice(-1)
                .map((message): Dot => ({ id: `${row.key}:${message.id}`, key: row.key, direction: message.direction })),
        );

        if (arrived.length > 0) {
            setDots((current) => [...current, ...arrived]);
        }
    }, [rows]);

    return { dots, remove: (id) => setDots((current) => current.filter((dot) => dot.id !== id)) };
}

/** The line from the main thread to every row, and a dot for each message that travels along it. Pure decoration. */
export function BoardWires({ card, rows }: { card: RefObject<HTMLElement | null>; rows: BoardRow[] }) {
    const [geometry, setGeometry] = useState<Geometry | null>(null);
    const isStill = useMediaQuery('(prefers-reduced-motion: reduce)');
    const { dots, remove } = useDots(rows);
    const keys = rows.map((row) => row.key).join('|');

    // Not a layout effect: the card's ref is set only after the layout effects of its children.
    useEffect(() => {
        const element = card.current;

        if (element === null) {
            return;
        }

        const draw = () => setGeometry(measure(element));
        draw();
        const observer = new ResizeObserver(draw);
        observer.observe(element);

        return () => observer.disconnect();
    }, [card, keys]);

    if (geometry === null) {
        return null;
    }

    return (
        <div aria-hidden className="pointer-events-none absolute inset-0 z-[1]" data-testid="board-wires">
            <svg className="absolute inset-0 size-full overflow-visible" fill="none" stroke="var(--border-strong)" strokeWidth="1">
                <path d={geometry.trunk} />
                {Object.entries(geometry.branches).map(([key, branch]) => (
                    <path key={key} d={branch.line} />
                ))}
            </svg>
            {!isStill &&
                dots.map((dot, index) =>
                    geometry.branches[dot.key] === undefined ? null : (
                        <span key={dot.id} className="board-dot" data-direction={dot.direction} data-testid="board-dot" style={{ offsetPath: `path('${geometry.branches[dot.key].travel}')`, animationDelay: `${(index % 6) * 160}ms` }} onAnimationEnd={() => remove(dot.id)} />
                    ),
                )}
        </div>
    );
}
