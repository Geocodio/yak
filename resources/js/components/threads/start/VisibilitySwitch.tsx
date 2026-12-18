import { cn } from '@geocodio/console-ui';
import { Lock, Users } from 'lucide-react';
import type { ThreadData } from '@/types/threads';

type Visibility = ThreadData['visibility'];

const OPTIONS: { value: Visibility; label: string; icon: typeof Lock }[] = [
    { value: 'team', label: 'Team', icon: Users },
    { value: 'private', label: 'Only me', icon: Lock },
];

/** Who can see the thread that starts: the team, or only the person who starts it. Same look as the mode switch beside it. On a phone it takes the next row, so Start stays beside the modes. */
export function VisibilitySwitch({ value, onChange, isLocked }: { value: Visibility; onChange: (value: Visibility) => void; isLocked: boolean }) {
    return (
        <div className="inline-flex gap-0.5 rounded-[10px] border border-hair bg-panel-2/60 p-0.5 max-sm:order-last" role="group" aria-label="Who can see this thread">
            {OPTIONS.map(({ value: option, label, icon: Icon }) => {
                const isActive = value === option;

                return (
                    <button
                        key={option}
                        type="button"
                        aria-pressed={isActive}
                        disabled={isLocked && !isActive}
                        title={isLocked && !isActive ? 'A follow-up of a private thread stays private.' : undefined}
                        onClick={() => onChange(option)}
                        className={cn(
                            'inline-flex h-[30px] items-center gap-1.5 rounded-lg pl-[9px] pr-[11px] text-[13px] font-medium transition-[color,background-color,transform] duration-150 active:scale-[0.97] disabled:cursor-not-allowed disabled:opacity-60 motion-reduce:transition-none',
                            isActive ? 'bg-panel text-body shadow-[0_1px_2px_rgba(0,0,0,0.1),0_0_0_1px_var(--border)]' : 'text-muted hover:text-body',
                        )}
                        data-testid={`start-visibility-${option}`}
                    >
                        <Icon size={14} className={isActive ? 'text-accent-text' : undefined} aria-hidden="true" />
                        {label}
                    </button>
                );
            })}
        </div>
    );
}
