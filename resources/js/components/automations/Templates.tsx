import { cn } from '@geocodio/console-ui';
import { CalendarClock, FlaskConical, Gauge, RotateCcw, ShieldAlert, type LucideIcon } from 'lucide-react';
import { TEMPLATES, type Template, type TemplateKey } from './templates';

const ICONS: Record<TemplateKey, LucideIcon> = {
    'ci-run-time': Gauge,
    'flaky-tests': FlaskConical,
    'security-advisories': ShieldAlert,
    'weekly-digest': CalendarClock,
    'thread-retro': RotateCcw,
};

/** Five starts for the describe box. A click writes the sentence into the box; nothing is sent. */
export function Templates({ onPick, isCentered }: { onPick: (template: Template) => void; isCentered: boolean }) {
    return (
        <div className={cn('mt-3.5', isCentered && 'text-center')} data-testid="automation-templates">
            <p className="mb-2 px-1 text-[11px] font-semibold uppercase tracking-[0.06em] text-faint">Or start from</p>
            <div className={cn('flex flex-wrap gap-2', isCentered && 'justify-center')} role="group" aria-label="Templates">
                {TEMPLATES.map((template) => {
                    const Icon = ICONS[template.key];

                    return (
                        <button
                            key={template.key}
                            type="button"
                            title={template.hint}
                            onClick={() => onPick(template)}
                            className={cn(
                                'inline-flex min-h-9 cursor-pointer items-center gap-2 rounded-[10px] border border-hair bg-panel py-1.5 pl-2.5 pr-3 text-left text-[13px] font-medium text-body max-sm:min-h-10',
                                'shadow-[0_1px_0_rgba(26,26,31,0.04),0_1px_2px_rgba(26,26,31,0.06)] transition-[transform,box-shadow,border-color,background-color] duration-150',
                                'hover:-translate-y-px hover:border-[var(--accent-edge)] hover:bg-[var(--accent-tint)]',
                                'active:translate-y-px active:scale-[0.98] active:bg-[var(--accent-tint-strong)] active:shadow-none',
                                'focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-[var(--accent-edge)]',
                                'motion-reduce:transition-none motion-reduce:hover:translate-y-0',
                            )}
                            data-testid="automation-template"
                        >
                            <Icon size={14} className="shrink-0 text-accent-text" aria-hidden="true" />
                            {template.label}
                        </button>
                    );
                })}
            </div>
        </div>
    );
}
