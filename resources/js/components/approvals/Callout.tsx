import type { ReactNode } from 'react';

const SURFACE = { neutral: 'bg-panel-2', ok: 'bg-ok-soft', fail: 'bg-fail-soft', warn: 'bg-warn-soft' } as const;

export function Callout({ tone, icon, children }: { tone: keyof typeof SURFACE; icon: ReactNode; children: ReactNode }) {
    return (
        <div role="status" className={`flex w-full items-start gap-3 rounded-card border border-hair p-4 text-left ${SURFACE[tone]}`}>
            <div className="mt-0.5 shrink-0">{icon}</div>
            <div className="min-w-0 flex-1 space-y-1.5 text-[13px]">{children}</div>
        </div>
    );
}
