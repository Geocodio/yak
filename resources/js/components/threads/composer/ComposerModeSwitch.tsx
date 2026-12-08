import { cn } from '@geocodio/console-ui';
import { MessageSquare, Sparkles } from 'lucide-react';

import type { ComposerMode } from '@/threads/comments/composerMode';

export type { ComposerMode };

const OPTIONS: { id: ComposerMode; label: string; icon: typeof Sparkles }[] = [
    { id: 'ask', label: 'Ask Claude', icon: Sparkles },
    { id: 'comment', label: 'Comment', icon: MessageSquare },
];

/** Chooses whether the next message is a request to Claude or a comment for the team. */
export function ComposerModeSwitch({ mode, onChange }: { mode: ComposerMode; onChange: (mode: ComposerMode) => void }) {
    return (
        <div role="group" aria-label="Send as" className="flex shrink-0 gap-0.5 rounded-[9px] bg-panel-2 p-0.5" data-testid="composer-mode-switch">
            {OPTIONS.map(({ id, label, icon: Icon }) => (
                <button
                    key={id}
                    type="button"
                    aria-pressed={mode === id}
                    data-testid={`composer-mode-${id}`}
                    onClick={() => onChange(id)}
                    className={cn('inline-flex h-6 cursor-pointer items-center justify-center gap-1.5 rounded-[7px] px-2 text-[12px]', mode === id ? 'bg-panel font-medium text-body shadow-[0_0_0_1px_var(--hair),0_1px_2px_rgb(0_0_0/0.1)]' : 'text-muted hover:text-body')}
                >
                    <Icon size={12} aria-hidden />
                    {label}
                </button>
            ))}
        </div>
    );
}
