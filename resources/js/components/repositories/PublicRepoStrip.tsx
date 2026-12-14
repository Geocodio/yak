import { Globe } from 'lucide-react';
import { cn } from '@geocodio/console-ui';
import type { ReactNode } from 'react';

/** The tinted line under a composer that says what a public repo changes. The text starts after "Public repo." */
export function PublicRepoStrip({ children, className }: { children: ReactNode; className?: string }) {
    return (
        <p className={cn('flex items-start gap-2 border-t border-hair bg-public-soft px-3.5 py-2.5 text-[12.5px] leading-normal text-public [overflow-wrap:anywhere]', className)} data-testid="public-repo-strip">
            <Globe size={13} className="mt-[3px] shrink-0" aria-hidden />
            <span className="min-w-0">
                <strong className="font-semibold">Public repo.</strong> {children}
            </span>
        </p>
    );
}
