import { FoldVertical } from 'lucide-react';
import { formatTokens } from '@/threads/contextWindow';
import type { ConversationItem } from './conversationItem';

/** Marks where Claude Code compacted the session; the messages above it stay as they were. */
export function CompactionDivider({ compaction }: { compaction: NonNullable<ConversationItem['compaction']> }) {
    const how = compaction.trigger === 'manual' ? 'Compacted with /compact' : 'Compacted automatically';
    const tokens = compaction.preTokens !== null && compaction.postTokens !== null ? ` · ${formatTokens(compaction.preTokens)} → ${formatTokens(compaction.postTokens)} tokens` : '';

    return (
        <div className="flex items-center gap-3 text-[11px] text-muted" data-testid="compaction-divider" data-trigger={compaction.trigger}>
            <span className="h-px flex-1 bg-hair" />
            <span className="inline-flex items-center gap-1.5">
                <FoldVertical size={12} aria-hidden />
                {how}
                {tokens}
            </span>
            <span className="h-px flex-1 bg-hair" />
        </div>
    );
}
