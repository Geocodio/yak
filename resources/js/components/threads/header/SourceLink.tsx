import { IconBrandGithub } from '@tabler/icons-react';
import { CalendarClock, Mail, MessageSquare, ShieldAlert, Terminal, Zap } from 'lucide-react';
import type { ComponentType } from 'react';
import type { ThreadMessageVia } from '@/types/threads';

const SOURCE_MARK: Record<string, ComponentType<{ className?: string; 'aria-hidden'?: boolean }>> = {
    slack: MessageSquare,
    linear: Zap,
    sentry: ShieldAlert,
    github: IconBrandGithub,
    email: Mail,
    automation: CalendarClock,
};

/** A source with its mark and label, linked to where the work came from when the source has a page. An email names who sent it. */
export function SourceLink({ source, starterName = null, testId = 'source-link' }: { source: ThreadMessageVia; starterName?: string | null; testId?: string }) {
    const Mark = SOURCE_MARK[source.key] ?? Terminal;
    const label = source.reference ? `${source.label} ${source.reference}` : source.key === 'email' && starterName !== null ? `Email from ${starterName}` : source.label;
    const content = (
        <>
            <Mark className="size-3.5 shrink-0" aria-hidden />
            <span className="min-w-0 [overflow-wrap:anywhere]">{label}</span>
        </>
    );
    const classes = 'inline-flex min-w-0 max-w-full items-center gap-1.5 text-muted';

    return source.url ? (
        <a href={source.url} target="_blank" rel="noreferrer" className={`${classes} underline-offset-2 hover:text-body hover:underline`} data-testid={testId}>
            {content}
        </a>
    ) : (
        <span className={classes} data-testid={testId}>
            {content}
        </span>
    );
}
