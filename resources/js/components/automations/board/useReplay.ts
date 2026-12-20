import { useCallback, useEffect, useRef, useState } from 'react';
import type { BoxId } from './boardModel.ts';
import { pointAt, type LaidEdge } from './edges.ts';
import { replayEnd, type ReplayStep } from './runs.ts';

export type ReplayView = { isPlaying: boolean; caption: string | null; reached: Set<BoxId>; flashing: Set<BoxId>; litEdges: Set<string> };

const IDLE: ReplayView = { isPlaying: false, caption: null, reached: new Set(), flashing: new Set(), litEdges: new Set() };

const wait = (ms: number): Promise<void> => new Promise((resolve) => setTimeout(resolve, ms));

/**
 * Plays the path of a run over the board: the boxes it did not reach fade, each line it took lights up, and one dot travels along it
 * while a caption says what happened. Under Reduce Motion the dot stays away and each step only lights its box.
 */
export function useReplay(edges: LaidEdge[], dot: React.RefObject<HTMLElement | null>) {
    const [view, setView] = useState<ReplayView>(IDLE);
    const token = useRef(0);
    const edgesRef = useRef(edges);
    edgesRef.current = edges;

    // Leaving the page stops a replay that is still running.
    useEffect(() => () => void (token.current += 1), []);

    const stop = useCallback(() => {
        token.current += 1;
        setView(IDLE);
    }, []);

    const play = useCallback(async (steps: ReplayStep[]) => {
        const mine = ++token.current;
        const isReduced = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
        const alive = (): boolean => token.current === mine;
        const reached = new Set<BoxId>();
        const lit = new Set<string>();
        const show = (caption: string | null, flash: BoxId[]) => setView({ isPlaying: true, caption, reached: new Set(reached), flashing: new Set(flash), litEdges: new Set(lit) });

        if (isReduced) {
            // The end state stays until the person stops it, so there is nothing to wait for and nothing moves.
            const end = replayEnd(steps);
            setView({ isPlaying: true, caption: steps[steps.length - 1]?.caption ?? null, reached: new Set(end.reached), flashing: new Set(), litEdges: new Set(end.edges) });

            return;
        }

        for (const step of steps) {
            if (!alive()) {
                return;
            }

            const edge = step.from === null || step.from === step.to ? undefined : edgesRef.current.find((one) => one.from === step.from && one.to === step.to);

            if (step.from !== null) {
                reached.add(step.from);
            }

            show(step.caption, step.from === null ? [step.to] : []);

            if (edge !== undefined) {
                lit.add(edge.key);
                show(step.caption, []);
                const element = dot.current;

                if (element !== null && !isReduced) {
                    const start = performance.now();
                    const duration = 700;
                    await new Promise<void>((resolve) => {
                        const tick = (now: number) => {
                            const f = Math.min(1, (now - start) / duration);
                            const eased = f < 0.5 ? 2 * f * f : 1 - (-2 * f + 2) ** 2 / 2;
                            const [x, y] = pointAt(edge.curve, eased);
                            element.style.transform = `translate(${x}px, ${y}px)`;
                            element.style.opacity = '1';

                            if (f < 1 && alive()) {
                                requestAnimationFrame(tick);
                            } else {
                                resolve();
                            }
                        };
                        requestAnimationFrame(tick);
                    });
                }
            }

            reached.add(step.to);
            show(step.caption, [step.to]);
            await wait(isReduced ? 350 : 520);
        }

        if (!alive()) {
            return;
        }

        if (dot.current !== null) {
            dot.current.style.opacity = '0';
        }

        show(steps[steps.length - 1]?.caption ?? null, []);
        await wait(isReduced ? 900 : 1400);

        if (alive()) {
            setView(IDLE);
        }
    }, [dot]);

    return { view, play, stop };
}
