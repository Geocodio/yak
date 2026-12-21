import { cn } from '@geocodio/console-ui';
import { BookOpen, CircleHelp, Clock, Filter, GitBranch, GitPullRequest, Lock, ListChecks, MessageSquare, Gauge, Sparkles, Tag, TriangleAlert } from 'lucide-react';
import type { ComponentType, ReactNode } from 'react';
import type { IconName, Tone } from './boardModel.ts';

/** Scrolls an element of the page into view, without the glide for a person who asks the OS for less motion. */
export function scrollToId(id: string, block: ScrollLogicalPosition = 'start'): void {
    document.getElementById(id)?.scrollIntoView({ behavior: window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth', block });
}

const TONES: Record<Tone, string> = {
    accent: 'bg-accent-soft text-accent-text',
    mute: 'bg-panel-2 text-muted',
    ok: 'bg-ok-soft text-ok',
    merged: 'bg-merged-soft text-merged',
    brand: 'bg-brand-soft text-brand',
    warn: 'bg-warn-soft text-warn',
    fail: 'bg-fail-soft text-fail',
};

export const ICONS: Record<IconName, ComponentType<{ size?: number; className?: string; 'aria-hidden'?: boolean | 'true' }>> = {
    clock: Clock,
    branch: GitBranch,
    gauge: Gauge,
    filter: Filter,
    spark: Sparkles,
    book: BookOpen,
    pr: GitPullRequest,
    message: MessageSquare,
    help: CircleHelp,
    tag: Tag,
    lock: Lock,
    list: ListChecks,
};

/** A small label with a tone: a level, a count, the state of a thread. */
export function Chip({ tone = 'mute', children, className }: { tone?: Tone; children: ReactNode; className?: string }) {
    return <span className={cn('inline-flex h-5 shrink-0 items-center gap-1 whitespace-nowrap rounded-chip px-1.5 text-[11.5px] font-medium', TONES[tone], className)}>{children}</span>;
}

export function Dot({ tone = 'mute', className }: { tone?: Tone | 'idle'; className?: string }) {
    const color = { accent: 'bg-accent', mute: 'bg-faint', ok: 'bg-ok', merged: 'bg-merged', brand: 'bg-brand', warn: 'bg-warn', fail: 'bg-fail', idle: 'bg-idle' }[tone];

    return <span aria-hidden="true" className={cn('inline-block size-[7px] shrink-0 rounded-full', color, className)} />;
}

const ALERT_TONES = { fail: 'bg-fail-soft [&_svg.lead]:text-fail', warn: 'bg-warn-soft [&_svg.lead]:text-warn', info: 'bg-panel-2' } as const;

/** What is going on and what to do next: a tinted box with a title, a sentence and its actions. */
export function Alert({ tone, icon, title, children, actions, role = 'status', testId }: { tone: keyof typeof ALERT_TONES; icon?: ReactNode; title: string; children?: ReactNode; actions?: ReactNode; role?: 'status' | 'alert'; testId?: string }) {
    return (
        <div role={role} data-testid={testId} className={cn('ab-rise flex items-start gap-2.5 rounded-card px-3 py-2.5 text-[13px]', ALERT_TONES[tone])}>
            {icon ?? <TriangleAlert size={15} aria-hidden="true" className="lead mt-0.5 shrink-0" />}
            <div className="min-w-0 flex-1">
                <div className="font-semibold">{title}</div>
                {children !== undefined && <div className="mt-0.5 text-muted">{children}</div>}
                {actions !== undefined && <div className="mt-2 flex flex-wrap items-center gap-1.5">{actions}</div>}
            </div>
        </div>
    );
}

/** A box for a number: narrow, centred, with the digits lined up. */
export function NumberField({ value, onChange, label, min = 1, max, className, disabled = false }: { value: number; onChange: (value: number) => void; label: string; min?: number; max?: number; className?: string; disabled?: boolean }) {
    return (
        <input
            type="number"
            inputMode="numeric"
            aria-label={label}
            min={min}
            max={max}
            value={value}
            disabled={disabled}
            onChange={(event) => {
                const next = Math.trunc(Number(event.target.value));

                if (event.target.value !== '' && Number.isFinite(next)) {
                    onChange(Math.max(min, max === undefined ? next : Math.min(next, max)));
                }
            }}
            className={cn('h-7 w-14 rounded-control border border-hair-strong bg-panel text-center text-[13px] tabular-nums text-body transition-[border-color,box-shadow] duration-150 focus:border-accent focus:outline-none focus:ring-3 focus:ring-accent-soft disabled:opacity-60', className)}
        />
    );
}

/** The heading of a part of the page: an icon, a title and what is at the right. */
export function SectionHead({ icon, title, children, id }: { icon?: ReactNode; title: string; children?: ReactNode; id?: string }) {
    return (
        <div className="flex flex-wrap items-center justify-between gap-x-3 gap-y-1">
            <h2 id={id} className="flex items-center gap-2 text-[14px] font-semibold">
                {icon}
                {title}
            </h2>
            {children !== undefined && <div className="text-[12.5px] text-muted">{children}</div>}
        </div>
    );
}

export function SkeletonLine({ className }: { className?: string }) {
    return <span aria-hidden="true" className={cn('ab-shimmer block h-3 rounded-[6px]', className)} />;
}
