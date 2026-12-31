import { cn } from '@geocodio/console-ui';
import { ringPath } from '@/lib/contour';

/** The colour and the shape per tone. Colours come from the theme, so every theme and the dark side have their own. */
const TONES = ['text-accent', 'text-merged', 'text-brand', 'text-ok', 'text-warn'] as const;
const HILLS = [3, 5, 4, 2, 6] as const;

const SHAPES = HILLS.map((hills) => ({ outer: ringPath(9.5, 1.02, 0.98, 12, hills, 1.1), inner: ringPath(3.6, 1.02, 0.98, 12, hills, 1.6), middle: ringPath(6.4, 1.02, 0.98, 12, hills, 1.3) }));

export const projectTone = (tone: number): string => TONES[tone % TONES.length];

/** The mark of a project: a small hill drawn as contour lines. It says nothing that the name beside it does not say. */
export function ProjectMark({ tone, size = 16, className }: { tone: number; size?: number; className?: string }) {
    const shape = SHAPES[tone % SHAPES.length];

    return (
        <svg width={size} height={size} viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth={size >= 28 ? 1.4 : 1.8} strokeLinejoin="round" className={cn('shrink-0', projectTone(tone), className)} aria-hidden>
            <path d={shape.outer} />
            {size >= 28 && <path d={shape.middle} opacity={0.7} />}
            <path d={shape.inner} fill="currentColor" stroke="none" />
        </svg>
    );
}

const BACKDROP_RINGS = [18, 44, 76, 112, 152, 196, 244, 296, 352];
const BACKDROPS = HILLS.map((hills) => BACKDROP_RINGS.map((radius) => ringPath(radius, 1.35, 0.85, 400, hills, 1.1)));

/** The terrain of the project behind the top of its page. */
export function ProjectTerrain({ tone, className }: { tone: number; className?: string }) {
    return (
        <svg viewBox="0 200 800 400" preserveAspectRatio="xMidYMid slice" fill="none" stroke="currentColor" className={cn('pointer-events-none absolute', projectTone(tone), className)} aria-hidden>
            {BACKDROPS[tone % BACKDROPS.length].map((path, index) => (
                <path key={path} d={path} strokeWidth={index % 4 === 0 ? 1.8 : 1} opacity={0.42 - index * 0.035} />
            ))}
        </svg>
    );
}
