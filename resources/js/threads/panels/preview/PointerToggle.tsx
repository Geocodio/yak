import { cn } from '@geocodio/console-ui';
import { Eye, EyeOff } from 'lucide-react';

/** Whether teammates on this file see my pointer; shown only while somebody else is on the file. */
export function PointerToggle({ isVisible, onChange }: { isVisible: boolean; onChange: (isVisible: boolean) => void }) {
    const Icon = isVisible ? Eye : EyeOff;

    return (
        <button
            type="button"
            aria-pressed={isVisible}
            aria-label={isVisible ? 'Pointer visible' : 'Pointer hidden'}
            title={isVisible ? 'Others can see your pointer' : 'Others cannot see your pointer'}
            onClick={() => onChange(!isVisible)}
            className="inline-flex h-7 shrink-0 cursor-pointer items-center gap-1.5 whitespace-nowrap rounded-control border border-hair bg-panel px-2.5 text-[12.5px] text-body hover:bg-panel-2"
            data-testid="live-pointer-toggle"
        >
            <Icon size={13} aria-hidden className={cn(isVisible && 'text-info')} />
            <span className="@max-[36rem]:hidden">{isVisible ? 'Pointer visible' : 'Pointer hidden'}</span>
        </button>
    );
}
