import { router } from '@inertiajs/react';
import { Button, cn, IconButton, Menu, Spinner, Textarea, toast, type MenuItemSpec } from '@geocodio/console-ui';
import { ArrowUp, Clock, Ellipsis, ListStart, Paperclip, Pause, Pencil, Split, X } from 'lucide-react';
import { useEffect, useState, type KeyboardEvent } from 'react';
import { PersonAvatar } from '@/components/threads/environment/PersonAvatar';
import { useMediaQuery } from '@/lib/useMediaQuery';
import { order as orderQueue, resume as resumeQueue } from '@/routes/threads/queue';
import { destroy as destroyQueued, update as updateQueued } from '@/routes/threads/queued-messages';
import { raiseDecision, refusalOf } from '@/threads/decisions/decisionsApi';
import type { UnsentMessage } from '@/threads/outbox/outbox';
import { foldQueued, groupQueued, isWrittenByYak, speakerOf, type QueuedGroup } from '@/threads/queue/queuedGroups';
import { pauseLine, previewLine, requestsWaiting } from '@/threads/queue/queueLabels';
import type { ThreadQueue, ThreadQueuedMessage } from '@/types/threads';

const STILL_QUEUED = 'Could not send it now. It is still queued.';

/**
 * The messages Yak has not read, at the end of the conversation. Their text fades to grey and back until Yak gets them.
 * A click on the text sends that message into the running turn. `arriving` are the person's own messages on their way to
 * the queue, so a new one takes its place before the server answers.
 */
export function QueuedMessages({ threadId, messages, arriving, viewer, queue, isWorking, isOnComputer, canManage, canRaiseDecision, editingId, onEditingChange }: {
    threadId: string;
    messages: ThreadQueuedMessage[];
    arriving: UnsentMessage[];
    viewer: { name: string };
    /** Why the queue is paused and whether it can resume; null while no request waits. */
    queue: ThreadQueue | null;
    /** Only a running turn can take a message right away. */
    isWorking: boolean;
    isOnComputer: boolean;
    canManage: boolean;
    canRaiseDecision: boolean;
    /** The message whose text is open; the up arrow in the composer sets it too. */
    editingId: number | null;
    onEditingChange: (id: number | null) => void;
}) {
    const isTouch = useMediaQuery('(hover: none)');
    const [busy, setBusy] = useState<Record<number, 'sending' | 'changing'>>({});
    const [failedId, setFailedId] = useState<number | null>(null);
    const [showsAll, setShowsAll] = useState(false);
    const [isResuming, setIsResuming] = useState(false);
    const [raisingId, setRaisingId] = useState<number | null>(null);

    // A message Yak took in or someone removed no longer has its editor to close.
    useEffect(() => {
        if (editingId !== null && !messages.some((message) => message.id === editingId)) {
            onEditingChange(null);
        }
    }, [messages, editingId, onEditingChange]);

    // A failed send belongs to the turn it was meant for; the next turn starts without it.
    const canTakeMessages = isWorking && !isOnComputer;
    useEffect(() => {
        if (!canTakeMessages) {
            setFailedId(null);
        }
    }, [canTakeMessages, failedId]);

    if (messages.length === 0 && arriving.length === 0) {
        return null;
    }

    const optionsFor = (id: number, kind: 'sending' | 'changing') => {
        setBusy((previous) => ({ ...previous, [id]: kind }));
        setFailedId(null);

        return {
            preserveScroll: true,
            preserveState: true,
            // A second message can be sent while the first is on its way.
            async: true,
            onError: (errors: Record<string, string>) => toast.error(Object.values(errors)[0] ?? 'Could not change that message.'),
            onFinish: () => setBusy(({ [id]: _done, ...rest }) => rest),
        };
    };
    const url = (message: ThreadQueuedMessage) => ({ thread: threadId, message: message.id });
    const sendNow = (message: ThreadQueuedMessage) => {
        if (busy[message.id] !== undefined) {
            return;
        }

        const fail = () => setFailedId(message.id);
        router.patch(updateQueued.url(url(message)), { mode: 'steer' }, {
            ...optionsFor(message.id, 'sending'),
            // The server keeps a message queued when the turn could not take it.
            onSuccess: (page) => (page.props.queuedMessages as ThreadQueuedMessage[] | undefined)?.some((row) => row.id === message.id && row.mode === 'queue') && fail(),
            onError: fail,
            onHttpException: fail,
            onNetworkError: fail,
        });
    };
    const remove = (message: ThreadQueuedMessage) => router.delete(destroyQueued.url(url(message)), optionsFor(message.id, 'changing'));
    const save = (message: ThreadQueuedMessage, text: string) => {
        if (text === '' || text === message.text) {
            onEditingChange(null);

            return;
        }

        router.patch(updateQueued.url(url(message)), { text }, { ...optionsFor(message.id, 'changing'), onSuccess: () => onEditingChange(null) });
    };
    const moveUp = (message: ThreadQueuedMessage) => {
        const ids = messages.filter((row) => row.mode === 'queue' && row.position !== null).sort((a, b) => (a.position ?? 0) - (b.position ?? 0)).map((row) => row.id);
        const index = ids.indexOf(message.id);

        if (index > 0) {
            [ids[index - 1], ids[index]] = [ids[index], ids[index - 1]];
            router.put(orderQueue.url(threadId), { ids }, { preserveScroll: true, onError: (errors) => toast.error(Object.values(errors)[0] ?? 'The queue changed. Try again.') });
        }
    };
    const resume = () => {
        setIsResuming(true);
        router.post(resumeQueue.url(threadId), {}, { preserveScroll: true, onError: (errors) => toast.error(Object.values(errors)[0] ?? 'Could not resume the queue.'), onFinish: () => setIsResuming(false) });
    };

    // A negative id marks a message that the server has not stored: it shows without actions.
    const arrivingRows = arriving.map((message, index): ThreadQueuedMessage => ({
        id: -1 - index, text: message.text, mode: 'queue', source: 'thread', sourceLabel: null, authorName: viewer.name, sentAt: message.createdAt, canSteer: false, canSwitch: false, canRemove: false, canEditText: false, canRaise: false, attachments: [], position: null,
        author: messages.find((row) => row.author?.name === viewer.name)?.author ?? null,
    }));
    const rows = [...messages, ...arrivingRows];
    const { first: head, folded, newest } = foldQueued(rows, showsAll ? rows.length : Math.max(1, arriving.length), [editingId, raisingId, failedId]);
    const waitingCount = messages.filter((message) => message.mode === 'queue').length;
    const isShared = messages.some((message) => message.author !== null) || queue?.pause?.by != null;
    const pause = queue?.pause ?? null;
    const canResume = pause === null ? queue?.state === 'waiting' && queue.canResume && waitingCount > 0 : pause.canResume;
    const canSend = (message: ThreadQueuedMessage) => canTakeMessages && message.mode === 'queue' && message.canSwitch && message.canSteer;

    const labelOf = ({ messages: [first, ...others] }: QueuedGroup): string => {
        if (first.mode === 'steer') {
            return 'Yak reads it at its next step';
        }

        const count = others.length + 1;

        return [
            `${count === 1 ? 'Queued' : `${count} queued`}${first.sourceLabel === null ? '' : ` via ${first.sourceLabel}`}`,
            isOnComputer ? 'waits until the thread is back' : [first, ...others].some(canSend) ? (isTouch ? 'tap to send now' : 'click to send now') : isWrittenByYak(first) ? 'starts after the current work' : first.source === 'github_review' ? 'gets its own turn' : null,
        ].filter((part) => part !== null).join(' · ');
    };

    // One flat list with a key per message: a row that moves to another group keeps its open editor or form, and the focus.
    const renderGroup = (group: QueuedGroup) => group.messages.map((message, index) => (
        <li key={message.id} className={cn('flex gap-3', index === 0 && 'mt-3 first:mt-0')}>
            <span className="mt-0.5 w-6 shrink-0 opacity-70">{index === 0 && <SpeakerAvatar message={message} />}</span>
            <div className="min-w-0 flex-1">
                {index === 0 && (
                    <div className="flex flex-wrap items-baseline gap-x-2 text-[12px]">
                        <span className="font-medium text-body">{speakerOf(message).name}</span>
                        <span className="inline-flex items-baseline gap-1 text-faint" data-testid="queued-messages-label">
                            <Clock className="size-3 shrink-0 self-center" aria-hidden />
                            {labelOf(group)}
                        </span>
                    </div>
                )}
                {editingId === message.id ? (
                    <QueuedEditor message={message} isBusy={busy[message.id] !== undefined} onSave={(text) => save(message, text)} onCancel={() => onEditingChange(null)} />
                ) : (
                    <QueuedRow
                        message={message}
                        busy={busy[message.id]}
                        isTouch={isTouch}
                        onSend={canSend(message) ? () => sendNow(message) : undefined}
                        onEdit={canManage && message.canEditText ? () => onEditingChange(message.id) : undefined}
                        onMoveUp={canManage && message.position !== null && message.position > 1 ? () => moveUp(message) : undefined}
                        onRaise={canManage && canRaiseDecision && message.canRaise && message.position !== null ? () => setRaisingId(raisingId === message.id ? null : message.id) : undefined}
                        onRemove={message.canRemove ? () => remove(message) : undefined}
                    />
                )}
                {failedId === message.id && canSend(message) && <p role="alert" className="pb-1.5 text-[12px] text-fail" data-testid={`queued-message-error-${message.id}`}>{STILL_QUEUED}</p>}
                {raisingId === message.id && <RaiseForm threadId={threadId} message={message} onClose={() => setRaisingId(null)} />}
            </div>
        </li>
    ));

    return (
        <section className="queued-fade flex flex-col gap-3" aria-label="Queued messages" data-testid="thread-queued-messages">
            {(pause !== null || canResume) && (
                <div className="flex min-h-7 items-center gap-2 pl-9 text-[12px] text-muted" data-testid={pause === null ? 'thread-queue-waiting' : 'thread-queue-paused'}>
                    {pause !== null && <Pause size={12} aria-hidden className="shrink-0" />}
                    <span className="min-w-0">{[pause === null ? null : pauseLine(pause, isShared), requestsWaiting(waitingCount)].filter((part) => part !== null).join(' · ')}</span>
                    {canResume && (
                        <Button variant="secondary" className="ml-auto h-7 shrink-0 max-lg:h-11" onClick={resume} pending={isResuming} data-testid="thread-queue-resume">
                            Resume
                        </Button>
                    )}
                </div>
            )}
            <ul className="flex flex-col">
                {[
                    ...groupQueued(head).flatMap(renderGroup),
                    folded.length > 0 && (
                        <li key="fold" className="mt-2 -mb-1 ml-9">
                            <button type="button" onClick={() => setShowsAll(true)} className="inline-flex h-8 w-fit cursor-pointer items-center text-[12.5px] font-medium text-accent-text hover:underline max-lg:h-11" data-testid="queued-messages-more">
                                Show {folded.length} more
                            </button>
                        </li>
                    ),
                    ...groupQueued(newest).flatMap(renderGroup),
                ]}
            </ul>
        </section>
    );
}

function SpeakerAvatar({ message }: { message: ThreadQueuedMessage }) {
    const { name, person } = speakerOf(message);

    return <PersonAvatar name={name} avatarUrl={person?.avatarUrl ?? null} size={24} colour={person?.colour ?? null} initials={person?.initials} />;
}

function QueuedRow({ message, busy, isTouch, onSend, onEdit, onMoveUp, onRaise, onRemove }: { message: ThreadQueuedMessage; busy?: 'sending' | 'changing'; isTouch: boolean; onSend?: () => void; onEdit?: () => void; onMoveUp?: () => void; onRaise?: () => void; onRemove?: () => void }) {
    const isArriving = message.id < 0;
    const isSending = busy === 'sending';
    const isSolid = isSending || message.mode === 'steer';
    const text = message.text.split('\n').map(previewLine).join('\n').trim();
    const actions = [
        { key: 'send', label: 'Send now', icon: ArrowUp, onSelect: onSend },
        { key: 'edit', label: 'Edit message', icon: Pencil, onSelect: onEdit },
        { key: 'up', label: 'Move up', icon: ListStart, onSelect: onMoveUp },
        { key: 'raise', label: 'Raise a decision', icon: Split, onSelect: onRaise },
        { key: 'remove', label: 'Remove from queue', icon: X, onSelect: onRemove },
    ].filter((action) => action.onSelect !== undefined);
    const words = (
        <>
            <span className="line-clamp-3 min-w-0 whitespace-pre-wrap [overflow-wrap:anywhere]">{text}</span>
            {message.attachments.length > 0 && (
                <span className="inline-flex shrink-0 items-center gap-0.5 text-[11px] text-faint" role="img" aria-label={`${message.attachments.length} attached`}>
                    <Paperclip size={11} aria-hidden />
                    {message.attachments.length}
                </span>
            )}
        </>
    );
    const wordsClass = cn(
        'flex min-w-0 flex-1 items-baseline gap-2 rounded-[5px] pt-0.5 pb-1.5 text-left text-[14px] leading-6 transition-colors duration-200 max-lg:pb-3',
        isSolid && 'text-body',
        onSend !== undefined && 'cursor-pointer group-focus-within/queued:text-body group-hover/queued:text-body focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-accent',
    );

    return (
        <div className={cn('group/queued relative flex min-w-0 items-start gap-2', isTouch && 'min-h-11', isArriving && 'row-enter', busy === 'changing' && 'opacity-50')} title={message.text} data-testid={isArriving ? 'queued-message-arriving' : `queued-message-${message.id}`} data-state={isSolid ? 'sending' : 'queued'}>
            {onSend === undefined || busy !== undefined ? <div className={wordsClass}>{words}</div> : <button type="button" onClick={onSend} aria-label={`Send now: ${text}`} className={wordsClass} data-testid={`queued-message-send-${message.id}`}>{words}</button>}
            {isSending && (
                <span role="status" className="inline-flex h-7 shrink-0 items-center gap-1.5 text-[12px] text-accent-text">
                    <Spinner size="sm" />
                    Sending now
                </span>
            )}
            {busy === undefined && actions.length > 0 && (isTouch ? (
                <Menu
                    trigger={<Ellipsis size={16} aria-hidden />}
                    aria-label="Message actions"
                    align="end"
                    className="-mt-2 -mr-2.5 size-11 shrink-0 justify-center rounded-[8px] p-0 text-faint"
                    popupClassName="[&_[role=menuitem]]:h-11"
                    items={actions.map(({ key, label, icon: Icon, onSelect }): MenuItemSpec => ({ key, label, icon: <Icon size={14} />, onSelect, testId: `queued-message-${key}-${message.id}` }))}
                    data-testid={`queued-message-menu-${message.id}`}
                />
            ) : (
                <div className="pointer-events-none absolute top-0 right-0 flex h-7 items-center bg-linear-to-r from-transparent to-app to-[24px] pl-7 opacity-0 transition-opacity duration-150 group-focus-within/queued:opacity-100 group-hover/queued:opacity-100">
                    {actions.filter(({ key }) => key !== 'send').map(({ key, label, icon: Icon, onSelect }) => (
                        <IconButton key={key} label={label} onClick={onSelect} className="pointer-events-auto h-7 w-7 shrink-0 border-0 bg-transparent shadow-none" data-testid={`queued-message-${key}-${message.id}`}>
                            <Icon size={13} />
                        </IconButton>
                    ))}
                    {/* The text under it is the button; a click here falls through to it. */}
                    {onSend !== undefined && (
                        <span className="inline-flex items-center gap-1 px-1 text-[12px] font-medium whitespace-nowrap text-accent-text" aria-hidden>
                            <ArrowUp size={13} />
                            Send now
                        </span>
                    )}
                </div>
            ))}
        </div>
    );
}

function QueuedEditor({ message, isBusy, onSave, onCancel }: { message: ThreadQueuedMessage; isBusy: boolean; onSave: (text: string) => void; onCancel: () => void }) {
    const [draft, setDraft] = useState(message.text);
    const onKeyDown = (event: KeyboardEvent<HTMLTextAreaElement>) => {
        if (event.key === 'Escape') {
            event.preventDefault();
            onCancel();
        } else if (event.key === 'Enter' && !event.shiftKey && !event.nativeEvent.isComposing) {
            event.preventDefault();
            onSave(draft.trim());
        }
    };

    return (
        <div className="flex flex-col gap-2 py-1.5" data-testid={`queued-message-${message.id}`}>
            <Textarea autoFocus rows={2} value={draft} maxLength={20000} disabled={isBusy} onChange={(event) => setDraft(event.target.value)} onKeyDown={onKeyDown} aria-label="Edit message" data-testid={`queued-message-input-${message.id}`} />
            <div className="flex justify-end gap-2">
                <Button variant="secondary" className="h-7 max-lg:h-11" onClick={onCancel} disabled={isBusy} data-testid={`queued-message-cancel-${message.id}`}>
                    Cancel
                </Button>
                <Button variant="primary" className="h-7 max-lg:h-11" onClick={() => onSave(draft.trim())} pending={isBusy} disabled={draft.trim() === ''} data-testid={`queued-message-save-${message.id}`}>
                    Save
                </Button>
            </div>
        </div>
    );
}

/** Holds a request on a decision card, with the reason the team reads there. */
function RaiseForm({ threadId, message, onClose }: { threadId: string; message: ThreadQueuedMessage; onClose: () => void }) {
    const [reason, setReason] = useState('');
    const [error, setError] = useState<string | null>(null);
    const [isRaising, setIsRaising] = useState(false);
    const raise = async () => {
        setIsRaising(true);
        setError(null);
        const refusal = refusalOf(await raiseDecision(threadId, message.id, reason.trim()));
        setIsRaising(false);

        if (refusal === null) {
            onClose();
        } else {
            setError(refusal);
        }
    };

    return (
        <div className="flex flex-col gap-2 py-2 text-[12.5px]" data-testid="raise-decision-form">
            <label htmlFor={`raise-decision-reason-${message.id}`} className="font-medium text-body">
                Why can&apos;t both be done?
            </label>
            <Textarea id={`raise-decision-reason-${message.id}`} autoFocus rows={2} value={reason} maxLength={300} disabled={isRaising} onChange={(event) => setReason(event.target.value)} data-testid="raise-decision-reason" />
            {error !== null && (
                <p className="text-[12px] text-fail" role="alert" data-testid="raise-decision-error">
                    {error}
                </p>
            )}
            <div className="flex justify-end gap-2">
                <Button variant="secondary" className="h-7 max-lg:h-11" onClick={onClose} disabled={isRaising} data-testid="raise-decision-cancel">
                    Cancel
                </Button>
                <Button variant="primary" className="h-7 max-lg:h-11" onClick={raise} pending={isRaising} disabled={reason.trim().length < 3} data-testid="raise-decision-submit">
                    Raise
                </Button>
            </div>
        </div>
    );
}
