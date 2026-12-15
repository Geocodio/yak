import { Tooltip, cn } from '@geocodio/console-ui';
import { MessageSquare, Sparkles } from 'lucide-react';

import type { ComposerMode } from '@/threads/comments/composerMode';

export type { ComposerMode };

const OPTIONS: { id: ComposerMode; label: string; explanation: string; icon: typeof Sparkles }[] = [
    { id: 'ask', label: 'Ask Yak', explanation: 'Ask Yak: send a request that Yak works on', icon: Sparkles },
    { id: 'comment', label: 'Comment', explanation: 'Comment: a note for the team that Yak does not act on', icon: MessageSquare },
];

/**
 * Chooses whether the next message is a request to Claude or a comment for the team. In a narrow composer the
 * buttons show only their icons; the label stays as the accessible name, and the tooltip opens at once on hover.
 */
export function ComposerModeSwitch({ mode, onChange }: { mode: ComposerMode; onChange: (mode: ComposerMode) => void }) {
    return (
        <div role="group" aria-label="Send as" className="flex shrink-0 gap-0.5 rounded-[9px] bg-panel-2 p-0.5" data-testid="composer-mode-switch">
            {OPTIONS.map(({ id, label, explanation, icon: Icon }) => (
                <Tooltip key={id} label={explanation} delay={0}>
                    <button
                        type="button"
                        aria-pressed={mode === id}
                        data-testid={`composer-mode-${id}`}
                        onClick={() => onChange(id)}
                        className={cn('inline-flex h-6 cursor-pointer items-center justify-center gap-1.5 rounded-[7px] px-2 text-[12px] @max-sm:px-1.5', mode === id ? 'bg-panel font-medium text-body shadow-[0_0_0_1px_var(--hair),0_1px_2px_rgb(0_0_0/0.1)]' : 'text-muted hover:text-body')}
                    >
                        <Icon size={12} aria-hidden />
                        <span className="@max-sm:sr-only">{label}</span>
                    </button>
                </Tooltip>
            ))}
        </div>
    );
}
