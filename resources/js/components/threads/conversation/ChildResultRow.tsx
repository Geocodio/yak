import { useState } from 'react';
import { Prose } from '@/components/Prose';
import type { ConversationItem } from './conversationItem';
import { replyLine } from './foldConversation';
import { StackRow, SubThreadLink } from './StackMessageRow';
import { readableName } from './stackLine';

/**
 * A sub-thread's report (or failure) where it reached this thread: one line that opens to the whole report. Closed by
 * default, so the reply right after it is what gets read; a failure opens by itself.
 */
export function ChildResultRow({ item, isStacked = false }: { item: ConversationItem; isStacked?: boolean }) {
    const result = item.childResult;
    const [isOpen, setIsOpen] = useState(result?.state === 'failed');

    if (!result) {
        return null;
    }

    const report = item.stackMessages?.[0];
    const isFailed = result.state === 'failed';
    const words = replyLine(result);

    return (
        <StackRow
            tone={isFailed ? 'failure' : 'received'}
            at={result.at}
            seconds={report?.seconds ?? null}
            isStacked={isStacked}
            isOpen={isOpen}
            onToggle={() => setIsOpen((value) => !value)}
            line={
                <>
                    <span className="font-medium text-body" data-testid="child-result-title">
                        {readableName(report?.name ?? result.title)}
                    </span>
                    {isFailed ? ' failed' : ' reported back'}
                    {words !== '' && `: ${words}`}
                </>
            }
            testId={`child-result-${result.id}`}
            toggleTestId="child-result-toggle"
        >
            <div data-testid="child-result-body">
                <Prose html={result.html} className="mb-1.5" />
                <SubThreadLink threadId={result.childThreadId} testId="child-result-open" />
            </div>
        </StackRow>
    );
}
