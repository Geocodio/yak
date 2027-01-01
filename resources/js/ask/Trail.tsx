import { useEffect, useRef } from 'react';
import { whileThinking } from './motion';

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
