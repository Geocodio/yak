import { useId, useState } from 'react';
import { cn } from '@geocodio/console-ui';
import { ChevronDown, Mail } from 'lucide-react';
import { Prose } from '@/components/Prose';
import type { EmailRequest } from '@/types/threads';

/** A forwarded mail longer than this many characters folds behind a button. */
const LONG_FORWARD_CHARACTERS = 1400;

/** The request of an email thread: the person's note first, then the forwarded mail as a quiet block with its own header. */
export function EmailRequestBody({ email, className }: { email: EmailRequest; className?: string }) {
    const forwarded = email.forwarded;
    const bodyId = useId();
    const [isExpanded, setIsExpanded] = useState(false);
    const isLong = forwarded !== null && forwarded.bodyHtml.replace(/<[^>]*>/g, '').length > LONG_FORWARD_CHARACTERS;
    const header = forwarded === null ? [] : ([['From', forwarded.from], ['Date', forwarded.date], ['Subject', forwarded.subject]] as const).filter(([, value]) => value);

    return (
        <div className={className} data-testid="email-request">
            {email.noteHtml !== '' && <Prose html={email.noteHtml} />}
            {forwarded !== null && (
                <section className={cn('rounded-card border border-hair bg-panel-2 px-3.5 py-3', email.noteHtml !== '' && 'mt-3')} aria-label="Forwarded message" data-testid="email-forwarded">
                    <h3 className="flex items-center gap-1.5 text-[12.5px] font-medium text-muted">
                        <Mail className="size-3.5" aria-hidden />
                        Forwarded message
                    </h3>
                    {header.length > 0 && (
                        <dl className="mt-2 grid grid-cols-[auto_minmax(0,1fr)] gap-x-3 gap-y-0.5 text-[12.5px]">
                            {header.map(([label, value]) => (
                                <div key={label} className="contents">
                                    <dt className="text-faint">{label}</dt>
                                    <dd className="min-w-0 break-words text-body">{value}</dd>
                                </div>
                            ))}
                        </dl>
                    )}
                    <div
                        id={bodyId}
                        className={cn('mt-2.5 border-t border-hair pt-2.5', isLong && !isExpanded && 'relative max-h-56 overflow-hidden')}
                    >
                        <Prose html={forwarded.bodyHtml} />
                        {isLong && !isExpanded && <span className="pointer-events-none absolute inset-x-0 bottom-0 h-10 bg-gradient-to-t from-panel-2 to-transparent" aria-hidden />}
                    </div>
                    {isLong && (
                        <button
                            type="button"
                            onClick={() => setIsExpanded((current) => !current)}
                            aria-expanded={isExpanded}
                            aria-controls={bodyId}
                            className="mt-1 inline-flex h-11 cursor-pointer items-center gap-1 text-[12.5px] text-accent-text hover:underline focus-visible:ring-2 focus-visible:ring-accent focus-visible:outline-none sm:h-8"
                            data-testid="email-forwarded-toggle"
                        >
                            <ChevronDown className={cn('size-3.5 transition-transform duration-150 motion-reduce:transition-none', isExpanded && 'rotate-180')} aria-hidden />
                            {isExpanded ? 'Show less' : 'Show the whole email'}
                        </button>
                    )}
                </section>
            )}
        </div>
    );
}
