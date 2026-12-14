import { Button, cn } from '@geocodio/console-ui';
import { Globe } from 'lucide-react';
import { useState } from 'react';
import { focusComposerInput } from '@/components/threads/composer/focusComposerInput';
import type { ThreadEventDataMap } from '@/types/thread-events';
import { isLimitTextLong, plainLimitText } from './publicLimitText';

/**
 * Yak wanted something a public repo thread cannot reach. The text comes from the agent, so it is shown as plain text,
 * cut when long, and the card's own words are fixed. Once a person has written after it the card stays readable and
 * offers nothing more.
 */
export function PublicLimitCard({ limit, isAnswered, canAnswer, isAnnounced = false }: { limit: ThreadEventDataMap['public_limit']; isAnswered: boolean; canAnswer: boolean; isAnnounced?: boolean }) {
    const [isOpen, setIsOpen] = useState(false);
    const source = plainLimitText(limit.source);
    const needed = plainLimitText(limit.needed);
    const isLong = isLimitTextLong(source, needed);
    const clamp = isLong && !isOpen ? 'line-clamp-3' : '';

    return (
        <div className={cn('ml-9 rounded-card border border-hair bg-panel px-4 py-3.5 text-[13px]', isAnswered && 'text-muted')} data-testid="public-limit-card" data-answered={isAnswered} {...(isAnnounced ? { role: 'status' } : {})}>
            <p className={cn('flex items-start gap-2 font-semibold [overflow-wrap:anywhere]', isAnswered ? 'text-muted' : 'text-body')}>
                <Globe size={14} className="mt-[3px] shrink-0 text-public" aria-hidden />
                <span className={cn('min-w-0', clamp)} data-testid="public-limit-title">{source} is off in public repo threads</span>
            </p>
            <p className={cn('mt-1.5 text-muted [overflow-wrap:anywhere]', clamp)} data-testid="public-limit-body">
                Yak wanted to read {needed}. Paste the part it needs, and leave out anything private, because it can end up in the pull request.
            </p>
            <div className="mt-3 flex flex-wrap items-center gap-2">
                {canAnswer && !isAnswered && (
                    <Button variant="secondary" onClick={focusComposerInput} data-testid="public-limit-add-details">
                        Add details
                    </Button>
                )}
                {isLong && (
                    <button type="button" className="cursor-pointer text-[12.5px] text-accent-text hover:underline" aria-expanded={isOpen} onClick={() => setIsOpen((value) => !value)} data-testid="public-limit-toggle">
                        {isOpen ? 'Show less' : 'Show all'}
                    </button>
                )}
            </div>
        </div>
    );
}
