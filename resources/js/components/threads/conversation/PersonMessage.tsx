import { useState, type ReactNode } from 'react';
import { cn } from '@geocodio/console-ui';
import { Link } from '@inertiajs/react';
import { Clock, Laptop, ListChecks, RotateCw, ShieldCheck } from 'lucide-react';
import { MessageWithAttachments } from '@/components/attachments/Attachments';
import { Prose } from '@/components/Prose';
import { effortLabel } from '@/components/accounts/accountAppearance';
import { AnsweredQuestionsCard } from '@/components/threads/conversation/AnsweredQuestionsCard';
import { EmailRequestBody } from '@/components/threads/conversation/EmailRequestBody';
import { ChannelCard } from '@/components/threads/conversation/ChannelCard';
import { ReviewFeedback, ReviewStateBadge } from '@/components/threads/conversation/ReviewFeedback';
import { PersonAvatar } from '@/components/threads/environment/PersonAvatar';
import { SourceLink } from '@/components/threads/header/SourceLink';
import type { MediaItem } from '@/types/tasks';
import { Timestamp } from './Timestamp';
import { show } from '@/routes/threads';
import { usePublicRepoLimits } from '@/threads/usePublicRepoLimits';
import type { ThreadMessage } from '@/types/threads';
import type { ThreadNote } from '@/types/thread-notes';
import { intentCaption } from './intentCaption';
import { NoteSetCard } from './NoteSetCard';

/** A phone folds a message longer than this many characters behind a button. */
const LONG_MESSAGE_CHARACTERS = 320;

export function PersonMessage({ message, pending, onOpenMedia, origin, modelLabels = {}, showsModel = true, deliveryNote, footer, isRequest = false, notes = [], isLayerOn = false, onShowNotePin }: { notes?: ThreadNote[]; isLayerOn?: boolean; onShowNotePin?: (number: number) => void; showsModel?: boolean; /** Where the message is on its way to a subagent, in place of "Not read yet". */ deliveryNote?: string; /** What a person can do with the message, under it. */ footer?: ReactNode; isRequest?: boolean; origin?: 'local'; modelLabels?: Record<string, string>; message: ThreadMessage; pending: boolean; onOpenMedia: (media: MediaItem[], index: number) => void }) {
    const [isExpanded, setIsExpanded] = useState(false);
    const isPublicRepo = usePublicRepoLimits() !== undefined;
    const isLong = !message.email && !message.review && !message.answeredQuestions && !message.noteSet && message.bodyHtml.replace(/<[^>]*>/g, '').length > LONG_MESSAGE_CHARACTERS;

    const avatarUrl = message.review?.avatarUrl ?? message.channelCard?.avatarUrl ?? null;
    const body = (
        <MessageWithAttachments attachments={message.attachments} onOpenMedia={onOpenMedia}>
            {message.review ? <ReviewFeedback review={message.review} /> : message.answeredQuestions ? <AnsweredQuestionsCard answered={message.answeredQuestions} /> : message.noteSet ? <NoteSetCard noteSet={message.noteSet} notes={notes} isLayerOn={isLayerOn} onShowPin={onShowNotePin} /> : message.email ? <EmailRequestBody email={message.email} className={cn(!message.channelCard && 'mt-1')} /> : <Prose html={message.bodyHtml} className={cn(!message.channelCard && 'mt-1', isLong && !isExpanded && 'max-sm:line-clamp-5')} />}
        </MessageWithAttachments>
    );

    if (message.isRetry) {
        return (
            <div className="flex items-center gap-2 pl-9 text-[12px] text-faint" data-testid="thread-message-retry">
                <RotateCw className="size-3" aria-hidden />
                <span>Retry {message.retryNumber}</span>
                <Timestamp at={message.sentAt} />
            </div>
        );
    }

    return (
        <div
            id={`message-${message.uuid ?? message.id}`}
            className="group/message flex scroll-mt-3 gap-3 rounded-[10px]"
            data-testid={pending ? 'thread-message-pending' : 'thread-message'}
            title={pending && deliveryNote === undefined ? 'Yak reads this as soon as it can.' : undefined}
        >
            <span className="mt-0.5 shrink-0">
                <PersonAvatar name={message.author?.name ?? message.authorName} avatarUrl={avatarUrl ?? message.author?.avatarUrl ?? null} size={24} colour={message.author?.colour ?? null} initials={message.author?.initials ?? message.authorInitials} />
            </span>
            <div className="min-w-0 flex-1">
                <div className="flex flex-wrap items-baseline gap-x-2 text-[12px]">
                    {message.startedFrom && <span className="text-faint">Written by Yak for</span>}
                    <a href={`#message-${message.uuid ?? message.id}`} className="font-medium text-body hover:underline" data-testid="thread-message-link">{message.author?.name ?? message.authorName}</a>
                    {message.startedFrom && (
                        <span className="min-w-0 truncate text-faint" data-testid="thread-message-started-from">
                            from{' '}
                            {message.startedFrom.threadId === null ? 'a private thread' : <Link href={show.url(message.startedFrom.threadId)} className="text-accent-text hover:underline">{message.startedFrom.title}</Link>}
                        </span>
                    )}
                    {message.answeredQuestions && <span className="text-faint">{message.answeredQuestions.cancelled ? (message.answeredQuestions.questions.length === 1 ? "cancelled Yak's question" : "cancelled Yak's questions") : message.answeredQuestions.leftToClaude ? 'left the choice to Yak' : message.answeredQuestions.questions.length === 1 ? "answered Yak's question" : "answered Yak's questions"}</span>}
                    {message.via && (
                        <span className="inline-flex items-center gap-1 text-faint" data-testid="thread-message-via">
                            {message.review?.state ? 'reviewed in' : message.isReply && message.channelCard?.channel === 'linear' ? 'commented in' : message.isReply ? 'replied in' : message.authorName === 'Yak' ? 'from' : 'via'}
                            <SourceLink source={message.via} />
                        </span>
                    )}
                    {message.review && <ReviewStateBadge state={message.review.state} />}
                    <a href={`#message-${message.uuid ?? message.id}`} className="hover:underline">
                        <Timestamp at={message.sentAt} className="cursor-pointer text-faint" />
                    </a>
                    {origin === 'local' && (
                        <span className="inline-flex items-center gap-1 rounded-pill bg-panel-2 py-px pr-2 pl-1.5 text-[11px] text-muted" title="This turn ran on your computer" data-testid="thread-message-origin-local">
                            <Laptop className="size-[11px]" aria-hidden />
                            Your computer
                        </span>
                    )}
                    {(message.intent === 'held_step' || message.intent === 'allowed_list') && (
                        <span className="inline-flex items-center gap-1 rounded-pill bg-panel-2 py-px pr-2 pl-1.5 text-[11px] text-muted" data-testid="thread-message-hold-marker">
                            {message.intent === 'held_step' ? <ShieldCheck className="size-[11px]" aria-hidden /> : <ListChecks className="size-[11px]" aria-hidden />}
                            {message.intent === 'held_step' ? 'From held step' : 'From allowed list'}
                        </span>
                    )}
                    {(message.decision?.role === 'request' || message.decision?.role === 'both') && (
                        <span className="text-faint" data-testid="message-after-decision">
                            After the decision
                        </span>
                    )}
                    {!pending && deliveryNote !== undefined && <span className="text-faint" data-testid="thread-message-delivery">{deliveryNote}</span>}
                    {pending && (
                        <span className="inline-flex items-baseline gap-1 text-faint" data-testid="thread-message-not-read">
                            <Clock className="size-3 self-center" aria-hidden />
                            {deliveryNote ?? 'Not read yet'}
                        </span>
                    )}
                    {showsModel && message.model && <span className="rounded-pill bg-panel-2 px-2 py-0.5 text-[11px] text-muted">{modelLabels[message.model] ?? message.model}{message.effort ? ` · ${effortLabel(message.effort)}` : ''}</span>}
                </div>
                {message.channelCard && !message.review ? (
                    <ChannelCard card={message.channelCard}>{body}</ChannelCard>
                ) : (
                    body
                )}
                {isLong && !isExpanded && (
                    <button type="button" onClick={() => setIsExpanded(true)} className="-my-1.5 inline-flex h-11 cursor-pointer items-center text-[12.5px] text-accent-text hover:underline sm:hidden" data-testid="thread-message-expand">
                        {isRequest ? 'Show the full request' : 'Show the full message'}
                    </button>
                )}
                {message.intent !== null && intentCaption(message.intent, isPublicRepo) !== null && (
                    <p className="mt-1 text-[12px] text-faint" data-testid="thread-message-intent">
                        {intentCaption(message.intent, isPublicRepo)}
                    </p>
                )}
                {footer}
            </div>
        </div>
    );
}
