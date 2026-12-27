import type { LucideIcon } from 'lucide-react';
import type { ReactNode } from 'react';

/** A state of the Linear panel without a list: what is the matter, and what to do about it. */
export function PanelMessage({ icon: Icon, title, children, action, testId, isAlert = false }: { icon: LucideIcon; title: string; children?: ReactNode; action?: ReactNode; testId: string; isAlert?: boolean }) {
    return (
        <div className="flex flex-wrap items-center gap-3 px-3.5 py-4" role={isAlert ? 'alert' : undefined} data-testid={testId}>
            <span className="grid size-[34px] shrink-0 place-items-center rounded-[10px] bg-panel-2 text-muted">
                <Icon size={17} aria-hidden="true" />
            </span>
            <div className="min-w-[180px] flex-1 text-[13px] leading-[1.45]">
                <p className="font-medium text-body">{title}</p>
                {children !== undefined && <p className="text-[12.5px] text-pretty text-muted">{children}</p>}
            </div>
            {action}
        </div>
    );
}
