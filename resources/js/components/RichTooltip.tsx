import { Tooltip } from '@base-ui/react/tooltip';
import { cn } from '@geocodio/console-ui';
import { useId, type ReactElement, type ReactNode } from 'react';

/**
 * A small card that shows on hover and on keyboard focus, for detail that would clutter the screen as text: a round's
 * summary, a commit's message, the breakdown of a meter. Built the way the console-ui `Tooltip` is (Base UI, the
 * trigger's own element through `render`, `aria-describedby` wired by hand), but it takes rich content where that one
 * takes a string. The trigger must be focusable: a button, a link, or an element with `tabIndex={0}`.
 */
export function RichTooltip({ content, children, side = 'top', align = 'center', className }: { content: ReactNode; children: ReactElement; side?: 'top' | 'bottom' | 'left' | 'right'; align?: 'start' | 'center'; className?: string }) {
    const id = useId();

    if (content === null || content === undefined || content === false) {
        return children;
    }

    return (
        <Tooltip.Provider delay={250}>
            <Tooltip.Root>
                <Tooltip.Trigger render={children} aria-describedby={id} />
                <Tooltip.Portal>
                    <Tooltip.Positioner side={side} align={align} sideOffset={8} className="z-50 outline-none">
                        <Tooltip.Popup id={id} role="tooltip" className={cn('ui-floating max-w-[280px] rounded-card border border-hair bg-panel px-3 py-2 text-[12px] leading-[18px] text-muted shadow-overlay', className)} data-testid="rich-tooltip">
                            {content}
                        </Tooltip.Popup>
                    </Tooltip.Positioner>
                </Tooltip.Portal>
            </Tooltip.Root>
        </Tooltip.Provider>
    );
}

/** The bold first line of a rich tooltip. */
export function TipTitle({ children }: { children: ReactNode }) {
    return <span className="mb-0.5 block text-[12.5px] font-semibold text-body">{children}</span>;
}

/** The quiet hint at the end of a rich tooltip, such as "Click to compare". */
export function TipHint({ children }: { children: ReactNode }) {
    return <span className="mt-1 block text-[11.5px] text-faint">{children}</span>;
}
