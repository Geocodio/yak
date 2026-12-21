import { cn } from '@geocodio/console-ui';
import { useLayoutEffect, useRef, useState } from 'react';

/**
 * Exactly the step a person approves, in code. A step longer than four lines, or wider than the card, is cut with Show
 * all, which opens the whole text in a box that scrolls.
 */
export function HeldCommand({ command, className }: { command: string; className?: string }) {
    const code = useRef<HTMLElement>(null);
    const [isOpen, setIsOpen] = useState(false);
    const [isLong, setIsLong] = useState(false);

    useLayoutEffect(() => {
        const node = code.current;

        if (node === null || isOpen) {
            return;
        }

        const measure = () => setIsLong(node.scrollWidth > node.clientWidth + 1 || node.scrollHeight > node.clientHeight + 1);
        measure();
        const observer = new ResizeObserver(measure);
        observer.observe(node);

        return () => observer.disconnect();
    }, [command, isOpen]);

    return (
        <div className={cn('flex items-start gap-2 rounded-control bg-panel-2 px-2.5 py-[7px]', className)} data-testid="held-step-command">
            <code
                ref={code}
                tabIndex={isOpen ? 0 : undefined}
                role={isOpen ? 'region' : undefined}
                aria-label={isOpen ? 'Full command' : undefined}
                className={cn('block min-w-0 flex-1 font-mono text-[12px] leading-[18px] text-body', isOpen ? 'max-h-80 overflow-auto wrap-anywhere whitespace-pre-wrap' : 'max-h-[72px] overflow-hidden text-ellipsis whitespace-pre')}
                data-testid="held-step-command-text"
            >
                {command}
            </code>
            {(isLong || isOpen) && (
                <button type="button" onClick={() => setIsOpen(!isOpen)} aria-expanded={isOpen} className="shrink-0 cursor-pointer rounded-[3px] text-[12px] leading-[18px] text-accent-text hover:underline hover:underline-offset-[3px]" data-testid="held-step-command-toggle">
                    {isOpen ? 'Show less' : 'Show all'}
                </button>
            )}
        </div>
    );
}
