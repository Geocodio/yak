import { cn } from '@geocodio/console-ui';
import type { ComponentType, ReactNode } from 'react';

type LineIcon = ComponentType<{ size?: number; className?: string; 'aria-hidden'?: boolean }>;

/** One value to filter on in the column beside a view of Observations, with how many entries it has. `mark` is a drawn icon in place of `icon`; it stands still, as it names a state and nothing happens here. */
export function FilterLine({ icon: Icon, mark, ink = 'text-muted', label, count, isPressed, onClick }: { icon?: LineIcon; mark?: ReactNode; ink?: string; label: string; count: number; isPressed: boolean; onClick: () => void }) {
    return (
        <button type="button" aria-pressed={isPressed} onClick={onClick} className={cn('-mx-2 flex w-[calc(100%+16px)] cursor-pointer items-center gap-2 rounded-control px-2 py-1 text-left text-[13px]', isPressed ? 'bg-accent-soft font-medium' : 'hover:bg-panel-2')}>
            {Icon === undefined ? null : <Icon size={13} className={cn('shrink-0', ink)} aria-hidden />}
            {mark === undefined ? null : <span className="flex shrink-0 items-center [&_*]:animate-none! [&_*]:after:animate-none! [&_*]:before:animate-none!" aria-hidden>{mark}</span>}
            <span className="min-w-0 flex-1 [overflow-wrap:anywhere]">{label}</span>
            <span className="tnum text-muted">{count}</span>
        </button>
    );
}
