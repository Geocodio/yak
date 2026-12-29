import '../../../../docs/brand/character/yak.js';
import '../../../../docs/brand/character/variations.js';
import { cn } from '@geocodio/console-ui';
import { useEffect, useRef } from 'react';
import type { YakKind } from './herd';
import { MOVES, OUTFITS } from './herdMoves';

/** Draws the yak at rest without asking the browser for a frame: a list has many of them. */
function drawAtRest(svg: SVGSVGElement, kind: YakKind): { yak: YakDrawing; rest: YakPose } {
    const outfit = OUTFITS[kind] === null ? null : globalThis.YAK_VARIATIONS[OUTFITS[kind]];
    const rest = outfit?.pose ?? {};
    const yak = new globalThis.Yak(svg);
    const { wake } = yak;
    yak.wake = () => undefined;
    yak.dress(outfit?.parts);
    yak.pose(rest);
    yak.mood({ asleep: kind === 'sleep' });
    yak.advance(3.1);
    yak.wake = wake;
    svg.setAttribute('viewBox', '-50 -100 100 106');

    return { yak, rest };
}

/** A yak of the herd, as decoration. It plays its move once when somebody points at it, or at the link or button around it. */
export function HerdYak({ kind, className }: { kind: YakKind; className?: string }) {
    const drawing = useRef<SVGSVGElement>(null);

    useEffect(() => {
        const svg = drawing.current;

        if (svg === null) {
            return;
        }

        const { yak, rest } = drawAtRest(svg, kind);
        const target = svg.closest('a, button') ?? svg;
        const move = MOVES[kind];
        let timers: number[] = [];
        const play = () => {
            if (timers.length > 0 || window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
                return;
            }

            svg.dataset.moving = 'true';

            if (move.hop) {
                yak.play('hop');
            } else if (kind === 'sleep') {
                yak.wake();
            }

            timers = move.beats.map(([at, pose]) => window.setTimeout(() => yak.pose({ ...rest, ...pose }), at * 1000));
            timers.push(window.setTimeout(() => {
                timers = [];
                delete svg.dataset.moving;

                if (kind === 'sleep') {
                    yak.stop();
                } else {
                    yak.pose(rest);
                }
            }, move.length * 1000));
        };
        target.addEventListener('pointerenter', play);

        return () => {
            target.removeEventListener('pointerenter', play);
            timers.forEach((timer) => window.clearTimeout(timer));
            yak.stop();
        };
    }, [kind]);

    return <svg ref={drawing} viewBox="-50 -100 100 106" aria-hidden="true" className={cn('select-none', className)} data-testid="herd-yak" data-kind={kind} />;
}
