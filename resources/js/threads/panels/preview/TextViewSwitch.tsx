import { cn } from '@geocodio/console-ui';

/** The Raw switch of a text page, such as `/pricing.md`: off shows it highlighted, on shows it as the app sends it. */
export function TextViewSwitch({ isRaw, onChange }: { isRaw: boolean; onChange: (isRaw: boolean) => void }) {
    return (
        <button
            type="button"
            aria-pressed={isRaw}
            onClick={() => onChange(!isRaw)}
            data-testid="preview-text-raw"
            className={cn('h-7 shrink-0 cursor-pointer rounded-control border border-hair px-2.5 text-[12px] @max-[36rem]:hidden', isRaw ? 'bg-panel-2 font-medium text-body' : 'bg-app text-muted hover:text-body')}
        >
            Raw
        </button>
    );
}
