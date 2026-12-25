import { cn } from '@geocodio/console-ui';
import { MessageSquare } from 'lucide-react';

type Props = { isNoteMode: boolean; onChange: (on: boolean) => void; isDisabled?: boolean; label?: string };

/** The Add note switch of a Preview bar; key N does the same. */
export function NoteModeToggle({ isNoteMode, onChange, isDisabled = false, label = 'Add note' }: Props) {
    return (
        <button
            type="button"
            aria-pressed={isNoteMode}
            disabled={isDisabled}
            title={`${label} (N)`}
            onClick={() => onChange(!isNoteMode)}
            className={cn(
                'inline-flex h-7 max-sm:h-9 shrink-0 cursor-pointer items-center gap-1.5 whitespace-nowrap rounded-control border px-2.5 text-[12.5px] disabled:cursor-default disabled:opacity-50',
                isNoteMode ? 'border-[var(--text)] bg-[var(--text)] text-[var(--panel)]' : 'border-hair bg-panel text-body hover:bg-panel-2',
            )}
            data-testid="note-mode-toggle"
        >
            <MessageSquare size={13} className={isNoteMode ? undefined : 'text-muted'} aria-hidden />
            {label}
            <kbd className={cn('@max-[36rem]:hidden [@media(hover:none)]:hidden rounded-[4px] border px-1 font-sans text-[10.5px] leading-[16px]', isNoteMode ? 'border-current opacity-70' : 'border-hair text-muted')}>N</kbd>
        </button>
    );
}
