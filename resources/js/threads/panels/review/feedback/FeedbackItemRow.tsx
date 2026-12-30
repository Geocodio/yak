import { Button, cn } from '@geocodio/console-ui';
import { ChevronRight } from 'lucide-react';
import { useId, useState, type ReactNode } from 'react';
import { YakAvatar } from '@/components/brand/YakAvatar';
import { Prose } from '@/components/Prose';
import { PersonAvatar } from '@/components/threads/environment/PersonAvatar';
import { clockTime } from '@/components/threads/reviews/reviewWords';
import type { FeedbackItem } from '@/types/feedback';
import type { ReviewTabItem } from '@/types/reviews';
import { ErrorLine, Sentence, StatusMark } from '../ReviewParts';
import { STATUS_TEXT } from '../ReviewStatusParts';
import { FeedbackChoice } from './FeedbackChoice';
import { FeedbackReply } from './FeedbackReply';
import { buttonsOf, hintOf, itemStateView, type FeedbackButton } from './feedbackWords';
import type { FeedbackActions } from './useFeedbackActions';

const TONE = { ...STATUS_TEXT, bad: 'text-fail' };

const LINK = 'inline-flex min-h-6 items-center gap-0.5 text-[12.5px] text-accent-text hover:underline max-sm:min-h-11';

/** Whether the first sentence leaves something out that a person has to read. A press on what somebody from outside wrote hands all of it to Yak, so that always shows whole. */
const hasMore = ({ html, sentence, isOutside }: FeedbackItem): boolean => {
    const bare = (text: string) => text.replace(/<[^>]*>/g, ' ').replace(/&\w+;|&#\d+;|[`\s]/g, '').length;

    return isOutside || /<(img|a|pre|ul|ol|table)\b/.test(html) || bare(html) > bare(sentence.replace(/[&<>"']/g, '')) + 1;
};

/** The code a comment hangs under. The last line is the one it is about. */
function Code({ item }: { item: FeedbackItem }) {
    return item.code.length === 0 ? null : (
        <div role="group" aria-label={`Code in ${item.file}`} className="overflow-x-auto rounded-control border border-hair bg-app py-1 font-mono text-[11.5px] leading-5" tabIndex={0} data-testid={`feedback-code-${item.key}`}>
            {item.code.map((line, index) => (
                <div key={index} className={cn('flex w-max min-w-full whitespace-pre', index === item.code.length - 1 && 'bg-warn-soft')}>
                    <span className="w-10 shrink-0 pr-3 text-right text-muted select-none">{line.number}</span>
                    <span className="w-3 shrink-0 text-muted select-none">{line.change === 'added' ? '+' : line.change === 'removed' ? '-' : ''}</span>
                    <span className="pr-3">{line.text || ' '}</span>
                </div>
            ))}
        </div>
    );
}

/** What was said under the comment so far. */
function Talk({ item }: { item: FeedbackItem }) {
    return item.talk.length === 0 ? null : (
        <ul className="m-0 grid list-none gap-2.5 p-0" aria-label="The talk so far">
            {item.talk.map((line) => (
                <li key={line.key} className="grid grid-cols-[20px_minmax(0,1fr)] gap-x-2 text-[13px] leading-5 text-body">
                    {line.isYak ? <YakAvatar className="size-5 rounded-[6px] [&>*]:size-4" /> : <PersonAvatar name={line.author.name} avatarUrl={line.author.avatarUrl} size={20} />}
                    <div className="min-w-0 [overflow-wrap:anywhere]">
                        <span className="font-semibold">{line.author.isViewer ? 'You' : line.author.name}</span>
                        {line.isOutside && <span className="text-muted"> from outside</span>}
                        {line.at !== null && <span className="text-[12px] text-muted"> {clockTime(line.at)}</span>}
                        <Prose html={line.html} className="text-[13px]" />
                    </div>
                </li>
            ))}
        </ul>
    );
}

export type FeedbackItemContext = {
    threadId: string;
    actions: FeedbackActions;
    canAct: boolean;
    canSendAsPerson: boolean;
    connectGitHubUrl: string;
    /** All comments, so a choice shows both sides. */
    items: FeedbackItem[];
    /** What the plan of Yak knows about the same comment: a choice it made by itself. */
    planOf: (key: string) => ReviewTabItem | undefined;
    /** The question that Yak asks about a comment. */
    renderQuestion: (key: string) => ReactNode;
    reviewUrl: string;
};

function Detail({ item, context }: { item: FeedbackItem; context: FeedbackItemContext }) {
    const { actions, canAct } = context;
    const [isReplying, setIsReplying] = useState(false);
    const hint = hintOf(item);
    const choice = item.state === 'fixed' ? (context.planOf(item.key)?.choice ?? null) : null;
    const hasReplyBox = canAct && (item.state === 'answer' || item.state === 'not_posted' || (isReplying && !['posting', 'choose'].includes(item.state)));
    const buttons = canAct ? buttonsOf(item).filter(({ action }) => !(action === 'reply' && hasReplyBox)) : [];
    const press = ({ action }: FeedbackButton) => {
        if (action === 'reply') {
            setIsReplying(true);
        } else {
            void actions.press(item, action);
        }
    };
    const question = item.state === 'decide' ? context.renderQuestion(item.key) : null;

    return (
        <div className="grid gap-3 px-3 pt-1 pb-3 @max-[640px]:px-2" data-testid={`feedback-detail-${item.key}`}>
            <Code item={item} />
            {hasMore(item) && <Prose html={item.html} className="text-[13px]" />}
            <Talk item={item} />
            {item.reason !== null && item.reason !== '' && <p className="m-0 text-[13px] leading-5 text-muted"><Sentence text={item.reason} /></p>}
            {item.state === 'fixed' && item.sha !== null && <p className="m-0 text-[13px] leading-5 text-body">Fixed in {item.commitUrl === null ? item.sha : <a href={item.commitUrl} target="_blank" rel="noreferrer" className="font-mono text-accent-text hover:underline" aria-label={`See the change ${item.sha}`} data-testid={`feedback-commit-${item.key}`}>{item.sha}</a>}</p>}
            {hint !== null && <p className="m-0 text-[13px] leading-5 text-muted" data-testid={`feedback-hint-${item.key}`}>{hint}</p>}
            {item.state === 'choose' && canAct && <FeedbackChoice members={context.items.filter(({ clash }) => clash === item.clash)} onChoose={(login, reason) => actions.choose(item, login, reason)} />}
            {question !== null && <div className="overflow-hidden rounded-card border border-hair bg-panel">{question}</div>}
            {!canAct && item.reply !== null && <blockquote className="m-0 rounded-control bg-panel-2 px-3 py-2 text-[13px] leading-5 whitespace-pre-line text-body">{item.reply.body}</blockquote>}
            {hasReplyBox && <FeedbackReply threadId={context.threadId} item={item} canSendAsPerson={context.canSendAsPerson && item.reply?.needsGitHub !== true} connectGitHubUrl={context.connectGitHubUrl} onSend={(body) => actions.reply(item, body)} />}
            {choice !== null && (
                <div className="text-[13px] leading-5 text-body" data-testid={`feedback-yak-choice-${item.key}`}>
                    <p className="m-0">Yak chose “{choice.label}”. <span className="text-muted">{choice.reason}</span></p>
                    {canAct && <div className="mt-2 flex flex-wrap gap-2">{choice.options.map(({ label }) => <Button key={label} variant="secondary" className="h-auto min-h-8 max-sm:min-h-11" onClick={() => void actions.press(item, 'option', label)}>Use “{label}” instead</Button>)}</div>}
                </div>
            )}
            {actions.refusals[item.key] !== undefined && <ErrorLine testId={`feedback-refusal-${item.key}`}>{actions.refusals[item.key]}</ErrorLine>}
            {buttons.length > 0 && (
                <div className="flex flex-wrap items-center gap-2">
                    {buttons.map((button) => <Button key={button.action} variant={button.isMain === true && !hasReplyBox ? 'primary' : 'secondary'} className="max-sm:h-11" onClick={() => press(button)} data-testid={`feedback-${button.action}-${item.key}`}>{button.label}</Button>)}
                </div>
            )}
            <div className="flex flex-wrap items-center gap-x-4">
                {item.file !== null && <a href={`${context.reviewUrl}?${new URLSearchParams({ file: item.file, ...(item.line === null ? {} : { line: String(item.line) }) })}`} className={LINK} data-testid={`feedback-open-line-${item.key}`}>Open this line in the review <ChevronRight size={12} aria-hidden /></a>}
                {item.url !== null && <a href={item.url} target="_blank" rel="noreferrer" className={LINK}>Open on GitHub</a>}
            </div>
        </div>
    );
}

/** One comment of a person. A press opens it in place. */
export function FeedbackItemRow({ item, isOpen, onToggle, context }: { item: FeedbackItem; isOpen: boolean; onToggle: () => void; context: FeedbackItemContext }) {
    const id = useId();
    const { mark, tone, word } = itemStateView(item.state);
    const place = item.file === null ? null : `${item.file.split('/').pop()}${item.line === null ? '' : `:${item.line}`}`;

    return (
        <li className={cn('scroll-mt-2 rounded-card border', isOpen ? 'border-hair-strong bg-panel' : 'border-transparent')} data-testid={`feedback-item-${item.key}`} data-state={item.state} data-is-open={isOpen}>
            <button type="button" onClick={onToggle} aria-expanded={isOpen} aria-controls={isOpen ? id : undefined} className="grid w-full cursor-pointer grid-cols-[16px_minmax(0,1fr)_auto] items-start gap-x-2 rounded-card px-2 py-[7px] text-left text-body hover:bg-panel-2 focus-visible:outline-2 focus-visible:outline-accent max-sm:min-h-11" data-testid={`feedback-open-${item.key}`}>
                <span className={cn('grid h-5 place-items-center', TONE[tone])}><StatusMark mark={mark} /></span>
                <span className="min-w-0">
                    <span className={cn('block text-[13.5px] leading-5 [overflow-wrap:anywhere]', !isOpen && 'line-clamp-2')}><Sentence text={item.sentence} /></span>
                    {item.kind !== 'review' && <span className="block truncate text-[11.5px] leading-4 text-muted">{place === null ? 'On the pull request, not on a line' : <span className="font-mono text-[11px]" title={item.file ?? undefined}>{place}</span>}</span>}
                </span>
                <span className={cn('text-[12px] leading-5 whitespace-nowrap', tone === 'you' || tone === 'bad' ? cn('font-medium', TONE[tone]) : 'text-muted')} data-testid={`feedback-word-${item.key}`}>{word}</span>
            </button>
            {isOpen && <div id={id}><Detail key={item.state} item={item} context={context} /></div>}
        </li>
    );
}
