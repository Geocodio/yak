import { cn } from '@geocodio/console-ui';
import { useLayoutEffect, useRef, useState } from 'react';

/** The held step as one line of code; a line too long for the card offers Show all. */
export function HeldCommand({ command, className }: { command: string; className?: string }) {
    const code = useRef<HTMLElement>(null);
    const [isOpen, setIsOpen] = useState(false);
    const [isLong, setIsLong] = useState(false);

    useLayoutEffect(() => {
        const node = code.current;

        if (node === null || isOpen) {
            return;
        }

        const measure = () => setIsLong(node.scrollWidth > node.clientWidth + 1);
        measure();
        const observer = new ResizeObserver(measure);
        observer.observe(node);

        return () => observer.disconnect();
    }, [command, isOpen]);

    return (
        <div className={cn('flex items-start gap-2 rounded-control bg-panel-2 px-2.5 py-[7px]', className)} data-testid="held-step-command">
            <code ref={code} className={cn('min-w-0 flex-1 font-mono text-[12px] leading-[18px] text-body', isOpen ? 'wrap-anywhere whitespace-pre-wrap' : 'truncate whitespace-nowrap')} title={isOpen ? undefined : command}>
                {command}
            </code>
            {(isLong || isOpen) && (
                <button type="button" onClick={() => setIsOpen(!isOpen)} aria-expanded={isOpen} className="shrink-0 cursor-pointer rounded-[3px] text-[12px] leading-[18px] text-accent-text hover:underline hover:underline-offset-[3px]">
                    {isOpen ? 'Show less' : 'Show all'}
                </button>
            )}
        </div>
    );
}
