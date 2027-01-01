import { cn } from '@geocodio/console-ui';
import { Land } from '@/land/Land';
import { projectPlace } from '@/land/landShape';

/** The colour and the mountain per tone. Colours come from the theme, so every theme and the dark side have their own. */
const TONES = ['text-accent', 'text-merged', 'text-brand', 'text-ok', 'text-warn'] as const;
const RIDGES = [
    'M2 20L9.2 6.5L12.8 12.6L15.4 9.6L22 20Z',
    'M2 20L7.4 9.6L10.8 14.6L16 5L22 20Z',
    'M2 20L6.4 12.4L12 5L17.4 12L22 20Z',
    'M2 20L6 11.4L8.8 15L12.8 6.4L15.8 12.6L18 10.4L22 20Z',
    'M2 20L8.4 13.4L14.8 4.6L17.6 12.4L22 20Z',
] as const;

export const projectTone = (tone: number): string => TONES[tone % TONES.length];

/** The mark of a project: its own small mountain. It says nothing that the name beside it does not say. */
export function ProjectMark({ tone, size = 16, className }: { tone: number; size?: number; className?: string }) {
    return (
        <svg width={size} height={size} viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth={size >= 28 ? 1.4 : 1.9} strokeLinejoin="round" className={cn('shrink-0', projectTone(tone), className)} data-tone={tone} data-testid="project-mark" aria-hidden>
            <path d={RIDGES[tone % RIDGES.length]} />
            <path d="M2 20C6 16.4 9 15.6 12.6 16.8S19 18 22 20Z" fill="currentColor" stroke="none" />
        </svg>
    );
}

/** The mountains of the project behind the top of its page. */
export function ProjectTerrain({ tone, className }: { tone: number; className?: string }) {
    return (
        <div className={cn('pointer-events-none absolute', projectTone(tone), className)}>
            <Land place={projectPlace} isTinted testId="project-land" />
        </div>
    );
}
