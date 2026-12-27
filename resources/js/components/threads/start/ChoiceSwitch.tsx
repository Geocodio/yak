import { cn } from '@geocodio/console-ui';
import type { LucideIcon } from 'lucide-react';

export type Choice<Value extends string> = { value: Value; label: string; icon: LucideIcon; disabledReason?: string };

/** A few words beside each other, of which one is on. The start forms use it for the kind of work and for who can see it. */
export function ChoiceSwitch<Value extends string>({ label, choices, value, onChange, disabled = false, className, testId }: { label: string; choices: Choice<Value>[]; value: Value; onChange: (value: Value) => void; disabled?: boolean; className?: string; testId: string }) {
    return (
        <div className={cn('inline-flex gap-0.5 rounded-[10px] border border-hair bg-panel-2/60 p-0.5', className)} role="group" aria-label={label}>
            {choices.map(({ value: option, label: words, icon: Icon, disabledReason }) => {
                const isActive = value === option;

                return (
                    <button
                        key={option}
                        type="button"
                        aria-pressed={isActive}
                        disabled={disabled || disabledReason !== undefined}
                        title={disabledReason}
                        onClick={() => onChange(option)}
                        className={cn(
                            'inline-flex h-[30px] items-center justify-center gap-1.5 whitespace-nowrap rounded-lg pl-[9px] pr-[11px] text-[13px] font-medium transition-[color,background-color,transform] duration-150 active:scale-[0.97] disabled:cursor-not-allowed disabled:opacity-60 motion-reduce:transition-none',
                            isActive ? 'bg-panel text-body shadow-[0_1px_2px_rgba(0,0,0,0.1),0_0_0_1px_var(--border)]' : 'text-muted hover:text-body',
                        )}
                        data-testid={`${testId}-${option}`}
                    >
                        <Icon size={14} className={isActive ? 'text-accent-text' : undefined} aria-hidden="true" />
                        {words}
                    </button>
                );
            })}
        </div>
    );
}
