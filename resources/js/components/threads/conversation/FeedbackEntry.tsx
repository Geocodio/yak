import { Badge, Button, cn } from '@geocodio/console-ui';
import { Eye, Wrench } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import { Prose } from '@/components/Prose';
import { PersonAvatar } from '@/components/threads/environment/PersonAvatar';
import { STATUS_TEXT } from '@/threads/panels/review/ReviewStatusParts';
import { Sentence, StatusMark } from '@/threads/panels/review/ReviewParts';
import { itemStateView, lineOf, verbOf, waitingWords, waitsForPerson } from '@/threads/panels/review/feedback/feedbackWords';
import { useReviewCodeActions } from '@/threads/panels/review/reviewFocus';
import type { FeedbackEvent } from '@/types/feedback';
import type { ReviewTab } from '@/types/reviews';
import { HistoryRow } from './ReviewEventLine';
import { Timestamp } from './Timestamp';

/** What somebody said about the pull request, as one entry of the conversation: a message of that person, however many comments it has. */
export function FeedbackEntry({ event, tab }: { event: FeedbackEvent; tab: ReviewTab }) {
    const actions = useReviewCodeActions();
    const pullRequest = { number: tab.number, repo: tab.repo };
    const { author } = event;

    if (event.kind !== 'reviewed') {
        return event.kind === 'asked_again' ? (
            <HistoryRow icon={<Eye size={13} aria-hidden className="text-faint" />} title={lineOf(event)} testId="feedback-asked-again" pullRequest={pullRequest} />
        ) : (
            <HistoryRow icon={<Wrench size={13} aria-hidden className="text-faint" />} title={lineOf(event)} sub={event.commitUrl === null ? event.sha : <a href={event.commitUrl} target="_blank" rel="noreferrer" className="font-mono text-[11.5px] hover:underline">{event.sha}</a>} testId="feedback-fixed" pullRequest={pullRequest} select={event.itemKeys[0]} />
        );
    }

    const items = tab.feedback?.items ?? [];
    const keys = tab.feedback?.people.flatMap(({ reviews }) => reviews).find(({ key }) => `feedback-${key}` === event.key)?.itemKeys ?? event.itemKeys;
    const mine = items.filter(({ key }) => keys.includes(key));
    const waiting = mine.filter(waitsForPerson);
    const shown = event.itemKeys.flatMap((key) => items.find((item) => item.key === key) ?? []);
    const name = author.isViewer ? 'You' : author.name;

    return (
        <article aria-label={`${name} ${verbOf(event)}`} className="flex gap-3" data-testid={event.key}>
            <span className="mt-0.5 shrink-0"><PersonAvatar name={author.name} avatarUrl={author.avatarUrl} size={24} /></span>
            <div className="min-w-0 flex-1">
                <div className="flex flex-wrap items-baseline gap-x-2 text-[12px]">
                    <span className="font-medium text-body">{name}</span>
                    <span className="text-muted">{verbOf(event)}{event.url === null ? null : <> <a href={event.url} target="_blank" rel="noreferrer" className="hover:underline">on GitHub</a></>}</span>
                    {event.isOutside && <Badge>From outside</Badge>}
                    <Timestamp at={event.at} />
                </div>
                {event.html !== '' && <Prose html={event.html} className="mt-1" />}
                {shown.length > 0 && (
                    <div className="mt-2 rounded-card border border-hair bg-panel">
                        <ul className="m-0 list-none p-0">
                            {shown.map((item) => {
                                const { mark, tone, word } = itemStateView(item.state);
                                // The text of the review stands above already.
                                const says = item.kind === 'line' ? <><Sentence text={item.sentence} />{item.file !== null && <span className="block truncate font-mono text-[11px] text-muted">{item.file.split('/').pop()}{item.line === null ? '' : `:${item.line}`}</span>}</> : null;

                                return (
                                    <li key={item.key} className="flex items-start gap-2 border-b border-hair px-3 py-2 text-[13px] leading-5 last:border-b-0">
                                        <span className={cn('grid h-5 place-items-center', tone === 'bad' ? 'text-fail' : STATUS_TEXT[tone])}><StatusMark mark={mark} /></span>
                                        {says !== null && <span className="min-w-0 flex-1 [overflow-wrap:anywhere] text-body">{says}</span>}
                                        <span className="text-[12px] whitespace-nowrap text-muted">{word}</span>
                                    </li>
                                );
                            })}
                        </ul>
                        {(event.more > 0 || waiting.length > 0 || actions !== null) && (
                            <div className="flex min-h-10 flex-wrap items-center gap-2 border-t border-hair px-3 py-1.5 text-[12.5px] text-muted">
                                <span className={cn(waiting.length > 0 && 'font-medium text-accent-text')}>{[waiting.length > 0 ? waitingWords(waiting.length) : null, event.more > 0 ? `${event.more} more` : null].filter(Boolean).join(', ')}</span>
                                {actions !== null && <Button variant="secondary" className="ml-auto max-sm:h-11" onClick={() => actions.openReview(pullRequest, waiting[0]?.key ?? event.itemKeys[0] ?? null)} data-testid={`${event.key}-open`}>Open</Button>}
                            </div>
                        )}
                    </div>
                )}
            </div>
        </article>
    );
}

/** Says to a screen reader what somebody said while the page was open. */
export function FeedbackAnnouncer({ events }: { events: FeedbackEvent[] }) {
    const known = useRef<Set<string> | null>(null);
    const [text, setText] = useState('');
    const keys = events.map(({ key }) => key).join();

    useEffect(() => {
        const fresh = known.current === null ? undefined : events.filter(({ key, author }) => !known.current?.has(key) && !author.isViewer).at(-1);
        known.current = new Set(events.map(({ key }) => key));
        if (fresh !== undefined) {
            setText(fresh.kind === 'reviewed' ? `${fresh.author.name} ${verbOf(fresh)}` : lineOf(fresh));
        }
    // oxlint-disable-next-line react-hooks/exhaustive-deps -- keyed on the joined keys, the list is new every render
    }, [keys]);

    return <span role="status" className="sr-only" data-testid="feedback-announcer">{text}</span>;
}
