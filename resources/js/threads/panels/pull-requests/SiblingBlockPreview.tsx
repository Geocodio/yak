import { cn } from '@geocodio/console-ui';
import { ChevronRight } from 'lucide-react';
import { useState } from 'react';
import { Fold } from '@/components/Fold';
import { Prose } from '@/components/Prose';

/** The "Related pull requests" text written into this pull request's body, rendered from its Markdown. */
export function SiblingBlockPreview({ html, testId }: { html: string; testId: string }) {
    const [isOpen, setIsOpen] = useState(false);

    return (
        <div className="border-t border-hair">
            <button type="button" aria-expanded={isOpen} onClick={() => setIsOpen((value) => !value)} data-testid={testId} className="flex w-full cursor-pointer items-center gap-1.5 px-3 py-2 text-left text-[12.5px] text-muted">
                <ChevronRight size={12} aria-hidden className={cn('transition-[rotate] duration-150 motion-reduce:transition-none', isOpen && 'rotate-90')} />
                What this PR says about the others
            </button>
            <Fold isOpen={isOpen}>
                <Prose html={html} className="mx-3 mb-3 rounded-chip bg-panel-2 p-2.5 text-[12px] [&>:first-child]:mt-0 [&>:last-child]:mb-0" />
            </Fold>
        </div>
    );
}
