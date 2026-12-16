import { cn } from '@geocodio/console-ui';
import { Braces, Globe } from 'lucide-react';
import type { PreviewView } from './previewState';

const VIEWS: { id: PreviewView; label: string; Icon: typeof Globe }[] = [
    { id: 'page', label: 'Browser', Icon: Globe },
    { id: 'requests', label: 'API', Icon: Braces },
];

/** The Browser and API switch of the Preview toolbar; the ids stay `page` and `requests`, which saved links use. */
export function ViewSwitch({ view, onChange }: { view: PreviewView; onChange: (view: PreviewView) => void }) {
    return (
        <div role="group" aria-label="View" className="flex h-7 shrink-0 gap-px overflow-hidden rounded-control border border-hair bg-hair" data-testid="preview-view-switch">
            {VIEWS.map(({ id, label, Icon }) => (
                <button
                    key={id}
                    type="button"
                    aria-pressed={view === id}
                    onClick={() => onChange(id)}
                    data-testid={`preview-view-${id}`}
                    className={cn('inline-flex cursor-pointer items-center gap-1.5 bg-app px-2.5 text-[12px]', view === id ? 'bg-panel-2 font-medium text-body' : 'text-muted hover:text-body')}
                >
                    <Icon size={13} aria-hidden="true" />
                    {label}
                </button>
            ))}
        </div>
    );
}
