import { Eye, MessageSquare } from 'lucide-react';
import { Prose } from '@/components/Prose';
import { PersonAvatar } from '@/components/threads/environment/PersonAvatar';
import type { ThreadEventDataMap } from '@/types/thread-events';
import { Timestamp } from './Timestamp';

/** A teammate's comment: a tint over the whole message, a label after the name, and on the thread's first one a note on what Claude does with it. */
export function CommentMessage({ comment, at }: { comment: ThreadEventDataMap['comment']; at: string }) {
    const { author } = comment;

    return (
        <div id={`comment-${comment.id}`} data-testid="thread-comment" data-comment-id={comment.id}>
            <div className="-mx-3 flex gap-3 rounded-card bg-panel-2/70 px-3 py-2.5">
                <span className="mt-0.5 shrink-0">
                    <PersonAvatar name={author.name} avatarUrl={author.avatarUrl} size={24} colour={author.colour} initials={author.initials} />
                </span>
                <div className="min-w-0 flex-1">
                    <div className="flex flex-wrap items-center gap-x-2 gap-y-1 text-[12px]">
                        <span className="font-medium text-body">{author.name}</span>
                        <span className="inline-flex h-[18px] items-center gap-1 rounded-pill border border-hair bg-panel px-[7px] text-[11px] font-medium text-muted" data-testid="thread-comment-label">
                            <MessageSquare className="size-[11px]" aria-hidden />
                            Comment
                        </span>
                        <Timestamp at={at} className="text-faint" />
                    </div>
                    <Prose html={comment.html} className="mt-1 break-words text-[13.5px] text-muted" />
                </div>
            </div>
            {comment.isFirst && (
                <p className="mt-1.5 ml-9 flex items-center gap-1.5 text-[11.5px] text-faint" data-testid="thread-comment-explained">
                    <Eye className="size-3 shrink-0" aria-hidden />
                    Claude reads this as context and does not act on it
                </p>
            )}
        </div>
    );
}
