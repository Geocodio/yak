import { cn } from '@geocodio/console-ui';
import { ChevronRight } from 'lucide-react';
import type { ComponentProps, ReactNode } from 'react';

/** A line of text that opens more below it. */
export function Disclosure({ label, className, children, ...details }: { label: string; className?: string; children: ReactNode } & Pick<ComponentProps<'details'>, 'open' | 'onToggle'>) {
    return (
        <details {...details} className={cn('group/disclosure text-[12.5px]', className)}>
            <summary className="flex w-fit cursor-pointer list-none items-center gap-1.5 rounded-control text-muted hover:text-body max-md:min-h-9 [&::-webkit-details-marker]:hidden">
                <ChevronRight size={14} className="shrink-0 transition-transform duration-150 group-open/disclosure:rotate-90 motion-reduce:transition-none" aria-hidden />
                {label}
            </summary>
            {children}
        </details>
    );
}
