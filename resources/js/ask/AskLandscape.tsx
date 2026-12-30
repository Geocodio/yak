import { useEffect, useRef } from 'react';
import { whileThinking } from './motion';

const RINGS = 15;
const POINTS = 30;

function ringPath(index: number, width: number, height: number, phase: number): string {
    const radius = 70 + index * 52 + index * index * 1.6;
    const points = Array.from({ length: POINTS }, (_, point): [number, number] => {
        const angle = (point / POINTS) * 2 * Math.PI;
        const wobble = 1 + 0.13 * Math.sin(2 * angle + index * 0.3 + phase) + 0.075 * Math.sin(3 * angle - index * 0.42 + phase * 1.4) + 0.03 * Math.sin(5 * angle + index * 0.8 - phase * 0.9);

        return [width * 0.5 + Math.cos(angle) * radius * wobble * 1.45, height * 0.55 + Math.sin(angle) * radius * wobble * 0.82];
    });
    const at = (point: number) => points[(point + POINTS) % POINTS];
    let path = `M${at(0).map((value) => value.toFixed(1)).join()}`;

    for (let point = 0; point < POINTS; point++) {
        const [before, start, end, after] = [at(point - 1), at(point), at(point + 1), at(point + 2)];
        path += `C${[start[0] + (end[0] - before[0]) / 6, start[1] + (end[1] - before[1]) / 6, end[0] - (after[0] - start[0]) / 6, end[1] - (after[1] - start[1]) / 6, end[0], end[1]].map((value) => value.toFixed(1)).join()}`;
    }

    return path;
}

/** The height lines behind the conversation. They move only while Yak thinks. */
export function AskLandscape({ isThinking }: { isThinking: boolean }) {
    const svg = useRef<SVGSVGElement>(null);
    const think = useRef<((isThinking: boolean) => void) | null>(null);

    useEffect(() => {
        const element = svg.current;

        if (element === null) {
            return;
        }

        let phase = 1.2;
        const draw = () => [...element.children].forEach((ring, index) => ring.setAttribute('d', ringPath(index, element.clientWidth, element.clientHeight, phase)));
        const observer = new ResizeObserver(draw);
        observer.observe(element);
        const drive = whileThinking((passed, energy) => {
            phase += passed * energy * 0.85;
            draw();
        });
        think.current = drive;

        return () => {
            observer.disconnect();
            drive(false);
            think.current = null;
        };
    }, []);

    useEffect(() => think.current?.(isThinking), [isThinking]);

    return (
        <svg ref={svg} className="ask-landscape pointer-events-none absolute inset-0 size-full" aria-hidden="true">
            {Array.from({ length: RINGS }, (_, index) => <path key={index} />)}
        </svg>
    );
}

/** The line that wanders while Yak works on an answer. */
export function Trail() {
    const svg = useRef<SVGSVGElement>(null);

    useEffect(() => {
        const element = svg.current;

        if (element === null) {
            return;
        }

        let time = 0;
        const draw = (energy: number) => {
            const width = element.clientWidth;
            const middle = element.clientHeight / 2;
            const steps = Math.max(16, Math.min(90, Math.round(width / 7)));
            const points = Array.from({ length: steps + 1 }, (_, step) => {
                const x = (step / steps) * width;
                const wander = Math.sin(x / 34 - time * 5) * 0.65 + Math.sin(x / 71 + time * 3.1) * 0.5;

                return `${x.toFixed(1)} ${(middle + energy * Math.sin((Math.PI * step) / steps) * middle * 0.68 * wander).toFixed(2)}`;
            });
            element.firstElementChild?.setAttribute('d', `M${points.join('L')}`);
        };
        draw(1);
        const drive = whileThinking((passed, energy) => {
            time += passed;
            draw(energy);
        });
        drive(true);

        return () => drive(false);
    }, []);

    return <svg ref={svg} className="ask-trail h-5 w-full" aria-hidden="true"><path /></svg>;
}
