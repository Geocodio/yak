import { Link } from '@inertiajs/react';
import { cn } from '@geocodio/console-ui';
import { ArrowDownLeft, ArrowUpRight, CircleAlert, CircleQuestionMark, type LucideIcon } from 'lucide-react';
import { useId, useState, type ReactNode } from 'react';
import { Fold } from '@/components/Fold';
import { show } from '@/routes/threads';
import { useSubThreadLinkClick } from '@/threads/dock/SubThreadPanel';
import type { ConversationItem } from './conversationItem';
import { FoldLine, LineTime, turnTime } from './FoldLine';
import { readableName, stackLine, stackText, type StackTone } from './stackLine';

const TILES: Record<StackTone, { icon: LucideIcon; className: string }> = {
    sent: { icon: ArrowUpRight, className: 'bg-info-soft text-info' },
    received: { icon: ArrowDownLeft, className: 'bg-ok-soft text-ok' },
    question: { icon: CircleQuestionMark, className: 'bg-accent-soft text-accent-text' },
    failure: { icon: CircleAlert, className: 'bg-fail-soft text-fail' },
};

export function SubThreadLink({ threadId, testId }: { threadId: string; testId?: string }) {
    const onOpenClick = useSubThreadLinkClick(threadId);

    return (
        <Link href={show.url(threadId)} onClick={onOpenClick} className="text-[12.5px] font-medium text-accent-text hover:underline" data-testid={testId}>
            Open sub-thread
        </Link>
    );
}

/** One quiet line for something that went to or came from a sub-thread; it opens to the whole text. */
export function StackRow({ tone, at, seconds = null, isStacked, isOpen, onToggle, line, children, testId, toggleTestId }: { tone: StackTone; at: string; seconds?: number | null; isStacked: boolean; isOpen: boolean; onToggle: () => void; line: ReactNode; children: ReactNode; testId: string; toggleTestId: string }) {
    const bodyId = useId();
    const { icon: Icon, className } = TILES[tone];

    return (
        <div className={cn('min-w-0 @min-[34rem]:ml-9', isStacked && '-mt-3')} data-testid={testId} data-tone={tone} data-open={isOpen}>
            <FoldLine
                isOpen={isOpen}
                onToggle={onToggle}
                bodyId={bodyId}
                className="min-h-7 text-[13px] text-muted"
                testId={toggleTestId}
                icon={
                    <span className={cn('grid size-5 shrink-0 place-items-center rounded-[6px] @max-[34rem]:mx-0.5', className)}>
                        <Icon size={13} aria-hidden />
                    </span>
                }
                meta={
                    <>
                        {seconds !== null && <span className="max-sm:hidden">{turnTime(seconds)}</span>}
                        {at !== '' && <LineTime at={at} />}
                    </>
                }
            >
                {line}
            </FoldLine>
            <Fold isOpen={isOpen}>
                {isOpen && (
                    <div id={bodyId} className="mt-1 mb-2 ml-[30px] flex flex-col @max-[34rem]:ml-9 gap-3 text-[13px] text-body">
                        {children}
                    </div>
                )}
            </Fold>
        </div>
    );
}

/** A message, question or answer between this thread and a sub-thread, or the briefs Yak sent together. */
export function StackMessageRow({ item, isStacked = false }: { item: ConversationItem; isStacked?: boolean }) {
    const [isOpen, setIsOpen] = useState(false);
    const messages = item.stackMessages ?? [];

    if (messages.length === 0) {
        return null;
    }

    const { tone, lead, name, rest } = stackLine(messages);

    return (
        <StackRow
            tone={tone}
            at={messages[0].at}
            seconds={messages.length === 1 ? messages[0].seconds : null}
            isStacked={isStacked}
            isOpen={isOpen}
            onToggle={() => setIsOpen((value) => !value)}
            line={
                <>
                    {lead}
                    <span className="font-medium text-body">{name}</span>
                    {rest}
                </>
            }
            testId="stack-message"
            toggleTestId="stack-message-toggle"
        >
            {messages.map((message, index) => (
                <div key={index}>
                    {messages.length > 1 && <p className="font-medium">{readableName(message.name)}</p>}
                    <p className="mb-1 leading-relaxed whitespace-pre-wrap wrap-break-word">{stackText(message)}</p>
                    <SubThreadLink threadId={message.threadId} />
                </div>
            ))}
        </StackRow>
    );
}
