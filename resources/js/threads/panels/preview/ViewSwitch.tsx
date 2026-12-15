import { cn } from '@geocodio/console-ui';
import type { PreviewView } from './previewState';

const VIEWS: { id: PreviewView; label: string }[] = [
    { id: 'page', label: 'Page' },
    { id: 'requests', label: 'Requests' },
];

/** The Page and Requests switch of the Preview toolbar. */
export function ViewSwitch({ view, onChange }: { view: PreviewView; onChange: (view: PreviewView) => void }) {
    return (
        <div role="group" aria-label="View" className="flex h-7 shrink-0 gap-px overflow-hidden rounded-control border border-hair bg-hair" data-testid="preview-view-switch">
            {VIEWS.map(({ id, label }) => (
                <button
                    key={id}
                    type="button"
                    aria-pressed={view === id}
                    onClick={() => onChange(id)}
                    data-testid={`preview-view-${id}`}
                    className={cn('cursor-pointer bg-app px-2.5 text-[12px]', view === id ? 'bg-panel-2 font-medium text-body' : 'text-muted hover:text-body')}
                >
                    {label}
                </button>
            ))}
        </div>
    );
}
