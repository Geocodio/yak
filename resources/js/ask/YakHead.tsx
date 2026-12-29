import '../../../docs/brand/character/yak.js';
import { useEffect, useRef } from 'react';

export type YakMove = { name: 'tap' | 'hop' | 'shake'; /** A new number plays the move again. */ turn: number };

type Props = {
    mood?: YakMood;
    move?: YakMove | null;
    /** A drawing beside text stands still between its moves: only the yak in the shell lives. */
    isStill?: boolean;
    className?: string;
};

/**
 * The head of the yak, moved by the springs of the brand kit. It draws nothing and asks for no frame while it stands still;
 * between two breezes only one timer waits.
 */
export function YakHead({ mood = {}, move = null, isStill = false, className }: Props) {
    const svg = useRef<SVGSVGElement>(null);
    const drawing = useRef<YakDrawing | null>(null);
    const { working = false, fresh = false, bad = false } = mood;
    const moveName = move?.name;
    const turn = move?.turn;

    useEffect(() => {
        if (svg.current === null) {
            return;
        }

        const yak = new globalThis.Yak(svg.current, { quiet: true, still: isStill });
        drawing.current = yak;

        return () => {
            yak.stop();
            drawing.current = null;
        };
    }, [isStill]);

    useEffect(() => {
        if (!isStill) {
            drawing.current?.mood({ working, fresh, bad });
        }
    }, [isStill, working, fresh, bad]);

    useEffect(() => {
        if (moveName !== undefined) {
            drawing.current?.play(moveName);
        }
    }, [moveName, turn]);

    return <svg ref={svg} viewBox="-25 -74 50 66" className={className} aria-hidden="true" data-testid="yak-head" />;
}
