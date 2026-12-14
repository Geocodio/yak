import { Tooltip, cn } from '@geocodio/console-ui';
import type { ThreadPreviewApp } from '@/types/threads';

type Props = {
    apps: ThreadPreviewApp[];
    selectedName: string;
    onSelect: (name: string) => void;
};

/**
 * The apps of the chosen sandbox as one segmented control. An app without an address needs a rebuild: it stays in the
 * control and in the tab order (`aria-disabled`, not `disabled`) so that its reason can be read.
 */
export function AppSwitcher({ apps, selectedName, onSelect }: Props) {
    return (
        <div role="radiogroup" aria-label="App" className="flex h-7 shrink-0 gap-px overflow-hidden rounded-control border border-hair bg-hair" data-testid="preview-app-switcher">
            {apps.map((app) => {
                const isUnavailable = app.url === null;
                const button = (
                    <button
                        type="button"
                        role="radio"
                        aria-checked={app.name === selectedName}
                        aria-disabled={isUnavailable}
                        onClick={() => !isUnavailable && onSelect(app.name)}
                        data-testid={`preview-app-${app.name}`}
                        className={cn(
                            'inline-flex items-center bg-app px-2.5 font-mono text-[12px]',
                            isUnavailable ? 'cursor-default text-faint' : 'cursor-pointer hover:text-body',
                            app.name === selectedName ? 'bg-panel-2 font-medium text-body' : !isUnavailable && 'text-muted',
                        )}
                    >
                        {app.name}
                    </button>
                );

                return isUnavailable ? (
                    <Tooltip key={app.name} label="Rebuild this preview to reach this app">
                        {button}
                    </Tooltip>
                ) : (
                    <span key={app.name} className="contents">
                        {button}
                    </span>
                );
            })}
        </div>
    );
}
