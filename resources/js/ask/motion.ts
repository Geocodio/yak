export const isCalm = (): boolean => window.matchMedia('(prefers-reduced-motion: reduce)').matches;

/** A damped spring as a CSS easing. */
function spring(damping: number, turns: number): string {
    const points = Array.from({ length: 41 }, (_, index) => {
        const time = index / 40;

        return index === 40 ? '1' : (1 - Math.exp(-damping * time) * Math.cos(turns * 2 * Math.PI * time)).toFixed(4);
    });

    return `linear(${points.join(',')})`;
}

export const SOFT_SPRING = spring(7.5, 0.55);

/** Runs `draw` on every frame while Yak thinks, with an energy that rises and falls, and stops when all is still. */
export function whileThinking(draw: (seconds: number, energy: number) => void): (isThinking: boolean) => void {
    let isThinking = false;
    let energy = 0;
    let frame: number | null = null;
    let last = 0;

    const tick = (now: number) => {
        const passed = Math.min(0.05, (now - last) / 1000);
        last = now;
        energy += ((isThinking ? 1 : 0) - energy) * Math.min(1, passed * 4.5);

        if (energy < 0.004 && !isThinking) {
            energy = 0;
            frame = null;
            draw(passed, 0);

            return;
        }
        draw(passed, energy);
        frame = requestAnimationFrame(tick);
    };

    return (next) => {
        isThinking = next && !isCalm();

        if (isThinking && frame === null) {
            last = performance.now();
            frame = requestAnimationFrame(tick);
        }
    };
}

/** What a person typed in the palette flies to where it goes: the yak, or the row of its new thread. */
export function flyText(text: string, from: DOMRect | null, to: Element | null | undefined): void {
    const target = to?.getBoundingClientRect();

    if (isCalm() || from === null || target === undefined || target.width === 0) {
        return;
    }

    const lane = document.createElement('div');
    const pill = document.createElement('span');
    lane.className = 'ask-flight';
    lane.setAttribute('aria-hidden', 'true');
    pill.textContent = text;
    lane.append(pill);
    document.body.append(lane);
    const top = Math.min(from.top, target.top) - 34;
    lane.animate([{ transform: `translateX(${Math.max(8, from.left)}px)` }, { transform: `translateX(${target.left}px)` }], { duration: 640, easing: 'cubic-bezier(.45,0,.3,1)', fill: 'forwards' });
    const flight = pill.animate([
        { transform: `translateY(${from.top}px) scale(.96)`, opacity: 1 },
        { transform: `translateY(${Math.max(8, top)}px) scale(1)`, opacity: 1, offset: 0.42, easing: 'cubic-bezier(.5,0,.8,.5)' },
        { transform: `translateY(${target.top}px) scale(${Math.min(1, Math.max(24, target.width) / Math.max(1, pill.offsetWidth)).toFixed(3)})`, opacity: 0.2 },
    ], { duration: 640, easing: 'cubic-bezier(.2,.6,.4,1)', fill: 'forwards' });
    flight.onfinish = () => lane.remove();
    flight.oncancel = () => lane.remove();
}
