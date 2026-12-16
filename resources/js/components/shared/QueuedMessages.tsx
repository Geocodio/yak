import { router } from '@inertiajs/react';
import { Button, cn, IconButton, Textarea, toast, Tooltip } from '@geocodio/console-ui';
import { ArrowUp, Clock, Info, Navigation, Paperclip, Pause, Pencil, Sparkles, Split, X } from 'lucide-react';
import { Fragment, useEffect, useState, type KeyboardEvent } from 'react';
import { PersonAvatar } from '@/components/threads/environment/PersonAvatar';
import { pauseLine, previewLine, requestsWaiting } from '@/threads/queue/queueLabels';
import type { QueuedMessage, SteeringMode } from '@/types/tasks';
import type { ThreadQueue } from '@/types/threads';

/**
 * A waiting message. `canEditText` is false when its text cannot be edited here, and absent where every message can be;
 * `canSwitch` and `canRemove` default to the list's `canEdit`. `canRaise` is false for what cannot wait for a decision.
 */
export type QueuedRow = QueuedMessage & { canEditText?: boolean; canSwitch?: boolean; canRemove?: boolean; canRaise?: boolean };

export const STEERING_MODES: { mode: SteeringMode; label: string; waitingLabel: string; icon: typeof Clock; hint: string }[] = [
    { mode: 'queue', label: 'Queue', waitingLabel: 'Next', icon: Clock, hint: 'Give Yak a follow-up task after the current work is done.' },
    { mode: 'steer', label: 'Steer', waitingLabel: 'Steering', icon: Navigation, hint: 'Adjust the way Yak is doing its current task.' },
];

/** The most recently sent waiting message, which the up arrow pulls back to edit. */
export function latestQueued(messages: QueuedMessage[]): QueuedMessage | undefined {
    return messages.reduce<QueuedMessage | undefined>((newest, message) => (newest && newest.id > message.id ? newest : message), undefined);
}

const SOURCE_LABELS: Record<string, string> = { slack: 'Slack', linear: 'Linear', github_review: 'GitHub' };

const isEditable = (message: QueuedRow) => message.canEditText !== false;

/** The most recently sent waiting message whose text the person may edit, which the up arrow edits. */
export function latestEditable(messages: QueuedRow[]): QueuedRow | undefined {
    return latestQueued(messages.filter(isEditable));
}

/**
 * Messages waiting for a busy conversation, pinned above the composer's text box.
 * Each can switch between queued and steered, be edited, or be dropped. The routes
 * come in as props. Editing either hands the message to `onEdit` (the task composer
 * takes it back into its text box) or, when `inlineEditingId` names it, happens in the row.
 */
export function QueuedMessages({
    messages,
    updateUrl,
    removeUrl,
    canEdit,
    canSteerNow = true,
    editingId = null,
    onEdit,
    inlineEditingId = null,
    onInlineEditEnd,
    queue = null,
    onResume,
    onMoveUp,
    canRaiseDecision = false,
    onRaiseDecision,
    testId = 'queued-messages',
    className,
}: {
    messages: QueuedRow[];
    updateUrl: (message: QueuedRow) => string;
    removeUrl: (message: QueuedRow) => string;
    /** False for someone who cannot drive: the rows are read-only. */
    canEdit: boolean;
    /** Steering reaches only a running turn, so a waiting message cannot switch to it otherwise. */
    canSteerNow?: boolean;
    /** The message being pulled back into the composer, while that is in flight. */
    editingId?: number | null;
    onEdit: (message: QueuedRow) => void;
    /** The message whose text is open for editing in its row. */
    inlineEditingId?: number | null;
    onInlineEditEnd?: () => void;
    /** Who Claude works for, why the queue is paused and the account line; null while no request waits. */
    queue?: ThreadQueue | null;
    /** Resumes the queue and calls `onFinish` once the request ends, whatever its outcome. */
    onResume?: (onFinish: () => void) => void;
    onMoveUp?: (message: QueuedRow) => void;
    /** True where a request may be held on a decision card: a thread with shared work, never in the embed, none open yet. */
    canRaiseDecision?: boolean;
    /** Holds the request on a decision card; settles to the sentence that refused it, or null when it was raised. */
    onRaiseDecision?: (requestId: number, reason: string) => Promise<string | null>;
    testId?: string;
    className?: string;
}) {
    const [busyId, setBusyId] = useState<number | null>(null);
    const [draft, setDraft] = useState('');
    const [isResuming, setIsResuming] = useState(false);
    const [raisingId, setRaisingId] = useState<number | null>(null);
    const [raiseReason, setRaiseReason] = useState('');
    const [raiseError, setRaiseError] = useState<string | null>(null);
    const [isRaising, setIsRaising] = useState(false);

    // The draft starts from the message's text each time a row opens, whether its pencil or the up arrow opened it.
    useEffect(() => {
        setDraft(messages.find((message) => message.id === inlineEditingId)?.text ?? '');
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [inlineEditingId]);

    if (messages.length === 0 && queue === null) {
        return null;
    }

    const send = (message: QueuedRow, method: 'patch' | 'delete', data: { mode?: SteeringMode; text?: string } = {}, onDone?: () => void) => {
        if (busyId !== null) {
            return;
        }
        setBusyId(message.id);
        const options = {
            preserveScroll: true,
            preserveState: true,
            onSuccess: onDone,
            onError: (errors: Record<string, string>) => toast.error(Object.values(errors)[0] ?? 'Could not change that message.'),
            onFinish: () => setBusyId(null),
        };

        if (method === 'patch') {
            router.patch(updateUrl(message), data, options);
        } else {
            router.delete(removeUrl(message), options);
        }
    };

    const setMode = (message: QueuedRow, mode: SteeringMode) => send(message, 'patch', { mode });
    const remove = (message: QueuedRow) => send(message, 'delete');
    const save = (message: QueuedRow) => {
        const text = draft.trim();

        if (text === '' || text === message.text) {
            onInlineEditEnd?.();

            return;
        }
        send(message, 'patch', { text }, onInlineEditEnd);
    };
    const onEditorKeyDown = (event: KeyboardEvent<HTMLTextAreaElement>, message: QueuedRow) => {
        if (event.key === 'Escape') {
            event.preventDefault();
            onInlineEditEnd?.();
        } else if (event.key === 'Enter' && !event.shiftKey && !event.nativeEvent.isComposing) {
            event.preventDefault();
            save(message);
        }
    };

    // The up arrow edits the most recently sent message, wherever it sits.
    const latestId = latestEditable(messages)?.id;
    const waitingCount = messages.filter((message) => message.mode === 'queue').length;
    const isShared = messages.some((message) => message.author) || queue?.pause?.by != null;
    const working = queue?.pause ? null : queue?.workingFor?.person ? queue.workingFor : null;
    const closeRaise = () => {
        setRaisingId(null);
        setRaiseReason('');
        setRaiseError(null);
    };
    const raise = async (message: QueuedRow) => {
        if (onRaiseDecision === undefined || isRaising) {
            return;
        }

        setIsRaising(true);
        setRaiseError(null);
        const refusal = await onRaiseDecision(message.id, raiseReason.trim());
        setIsRaising(false);

        if (refusal === null) {
            closeRaise();
        } else {
            setRaiseError(refusal);
        }
    };
    const resume = () => {
        setIsResuming(true);
        onResume?.(() => setIsResuming(false));
    };

    return (
        <ul
            className={cn('flex flex-col divide-y divide-hair rounded-t-card border-b border-hair bg-panel-2', className, raisingId !== null && 'max-h-80')}
            aria-label="Waiting messages"
            data-testid={testId}
        >
            {queue?.pause && (
                <li className="flex min-h-[30px] min-w-0 items-center gap-2 py-1 pr-1.5 pl-2.5 text-[12.5px]" data-testid="thread-queue-paused">
                    <span className="inline-flex h-5 min-w-0 items-center gap-1 rounded-pill bg-panel px-2 text-[11px] font-medium text-body">
                        <Pause size={11} aria-hidden="true" className="shrink-0" />
                        <span className="truncate">{pauseLine(queue.pause, isShared)}</span>
                    </span>
                    <span className="flex-1 whitespace-nowrap text-muted">{requestsWaiting(waitingCount)}</span>
                    {queue.pause.canResume && onResume && (
                        <Button variant="secondary" className="h-6 shrink-0" onClick={resume} pending={isResuming} data-testid="thread-queue-resume">
                            Resume
                        </Button>
                    )}
                </li>
            )}
            {queue?.state === 'waiting' && queue.canResume && onResume && waitingCount > 0 && (
                <li className="flex min-h-[30px] min-w-0 items-center gap-2 py-1 pr-1.5 pl-2.5 text-[12.5px]" data-testid="thread-queue-waiting">
                    <span className="flex-1 whitespace-nowrap text-muted">{requestsWaiting(waitingCount)}</span>
                    <Button variant="secondary" className="h-6 shrink-0" onClick={resume} pending={isResuming} data-testid="thread-queue-resume">
                        Resume
                    </Button>
                </li>
            )}
            {working?.person && (
                <li className="flex min-h-[30px] min-w-0 items-center gap-2 py-1 pr-1.5 pl-2.5 text-[12.5px]" data-testid="thread-queue-working">
                    <span className="inline-flex h-5 shrink-0 items-center gap-1 rounded-pill bg-info-soft px-2 text-[11px] font-medium text-info">
                        <Sparkles size={11} aria-hidden="true" />
                        Working for
                    </span>
                    <PersonAvatar name={working.person.name} avatarUrl={working.person.avatarUrl} size={18} colour={working.person.colour} initials={working.person.initials} />
                    <span className="shrink-0 font-medium text-body">{working.person.firstName}</span>
                    <span className="min-w-0 flex-1 truncate text-body" title={working.text}>
                        {working.text.split('\n')[0]}
                        {queue?.hasAgentsRunning && <span className="text-faint"> · agents still running</span>}
                    </span>
                </li>
            )}
            {messages.map((message) => {
                const current = STEERING_MODES.find((option) => option.mode === message.mode) ?? STEERING_MODES[0];
                const other = STEERING_MODES.find((option) => option.mode !== message.mode) ?? STEERING_MODES[1];
                const Icon = current.icon;
                const source = SOURCE_LABELS[message.source];
                const isBusy = busyId === message.id;
                const isEditingInline = inlineEditingId === message.id;
                const canSwitch = (message.canSwitch ?? canEdit) && message.canSteer && (other.mode !== 'steer' || canSteerNow);

                return (
                    <Fragment key={message.id}>
                    <li
                        className={cn('flex min-w-0 gap-2 py-1 pr-1.5 pl-2.5 text-[12.5px]', isEditingInline ? 'flex-col items-stretch' : 'items-center', (editingId === message.id || isBusy) && 'opacity-50')}
                        data-testid={`queued-message-${message.id}`}
                    >
                        {isEditingInline ? (
                            <>
                                <Textarea
                                    autoFocus
                                    rows={2}
                                    value={draft}
                                    maxLength={20000}
                                    disabled={isBusy}
                                    onChange={(event) => setDraft(event.target.value)}
                                    onKeyDown={(event) => onEditorKeyDown(event, message)}
                                    aria-label="Edit message"
                                    data-testid={`queued-message-input-${message.id}`}
                                />
                                <div className="flex justify-end gap-2 pb-1">
                                    <Button variant="secondary" className="h-7" onClick={() => onInlineEditEnd?.()} disabled={isBusy} data-testid={`queued-message-cancel-${message.id}`}>
                                        Cancel
                                    </Button>
                                    <Button variant="primary" className="h-7" onClick={() => save(message)} pending={isBusy} disabled={draft.trim() === ''} data-testid={`queued-message-save-${message.id}`}>
                                        Save
                                    </Button>
                                </div>
                            </>
                        ) : (
                            <>
                                <Tooltip
                                    label={
                                        message.source === 'stack'
                                            ? 'Yak wrote this for the sub-threads. It starts after the current work.'
                                            : !message.canSteer
                                            ? `${current.hint} A GitHub review waits for the follow-up, so the reviewer is asked to look again.`
                                            : message.mode === 'queue'
                                              ? canSteerNow
                                                  ? 'Add to the current work'
                                                  : 'Waits for its own turn'
                                              : canSwitch
                                              ? `${current.hint} Click to ${other.label.toLowerCase()} instead.`
                                              : message.canSwitch ?? canEdit
                                                ? `${current.hint} Steering needs Yak to be working.`
                                                : current.hint
                                    }
                                >
                                    <button
                                        type="button"
                                        onClick={() => canSwitch && !isBusy && setMode(message, other.mode)}
                                        aria-disabled={!canSwitch || isBusy}
                                        className={cn(
                                            'inline-flex h-5 shrink-0 items-center gap-1 rounded-pill px-2 text-[11px] font-medium transition-colors',
                                            message.mode === 'steer' ? 'bg-accent-soft text-body' : 'bg-panel text-muted',
                                            canSwitch ? 'hover:text-body' : 'cursor-default',
                                        )}
                                        data-testid={`queued-message-mode-${message.id}`}
                                        data-mode={message.mode}
                                    >
                                        <Icon size={11} aria-hidden="true" />
                                        {current.waitingLabel}
                                    </button>
                                </Tooltip>
                                {message.author && (
                                    <span className="inline-flex shrink-0 items-center gap-1.5" data-testid={`queued-message-author-${message.id}`}>
                                        <PersonAvatar name={message.author.name} avatarUrl={message.author.avatarUrl} size={18} colour={message.author.colour} initials={message.author.initials} />
                                        <span className="font-medium text-body">{message.author.firstName}</span>
                                    </span>
                                )}
                                <span className="min-w-0 flex-1 truncate text-body" title={message.text}>
                                    {previewLine(message.text)}
                                </span>
                                {source && <span className="shrink-0 text-[11px] text-faint">via {source}</span>}
                                {message.attachments.length > 0 && (
                                    <span className="inline-flex shrink-0 items-center gap-0.5 text-[11px] text-faint" aria-label={`${message.attachments.length} attached`}>
                                        <Paperclip size={11} aria-hidden="true" />
                                        {message.attachments.length}
                                    </span>
                                )}
                                {canEdit && isEditable(message) && (
                                    <IconButton
                                        label={message.id === latestId ? 'Edit message (↑)' : 'Edit message'}
                                        onClick={() => onEdit(message)}
                                        disabled={editingId !== null || isBusy || inlineEditingId !== null}
                                        className="h-6 w-6 shrink-0 border-0 bg-transparent shadow-none"
                                        data-testid={`queued-message-edit-${message.id}`}
                                    >
                                        <Pencil size={12} />
                                    </IconButton>
                                )}
                                {onMoveUp && canEdit && message.position != null && message.position > 1 && (
                                    <IconButton
                                        label="Move up"
                                        onClick={() => onMoveUp(message)}
                                        disabled={isBusy}
                                        className="h-6 w-6 shrink-0 border-0 bg-transparent shadow-none"
                                        data-testid={`queued-message-up-${message.id}`}
                                    >
                                        <ArrowUp size={12} />
                                    </IconButton>
                                )}
                                {canRaiseDecision && onRaiseDecision && canEdit && message.position != null && message.canRaise && (
                                    <IconButton
                                        label="Raise a decision"
                                        onClick={() => (raisingId === message.id ? closeRaise() : (setRaisingId(message.id), setRaiseReason(''), setRaiseError(null)))}
                                        disabled={isBusy}
                                        aria-expanded={raisingId === message.id}
                                        className="h-6 w-6 shrink-0 border-0 bg-transparent shadow-none"
                                        data-testid={`queued-message-raise-${message.id}`}
                                    >
                                        <Split size={12} />
                                    </IconButton>
                                )}
                                {(message.canRemove ?? canEdit) && (
                                    <IconButton
                                        label="Remove from queue"
                                        onClick={() => remove(message)}
                                        disabled={editingId === message.id || isBusy}
                                        className="h-6 w-6 shrink-0 border-0 bg-transparent shadow-none"
                                        data-testid={`queued-message-remove-${message.id}`}
                                    >
                                        <X size={13} />
                                    </IconButton>
                                )}
                            </>
                        )}
                    </li>
                    {raisingId === message.id && (
                        <li className="flex flex-col gap-2 py-2 pr-2.5 pl-2.5 text-[12.5px]" data-testid="raise-decision-form">
                            <label htmlFor={`raise-decision-reason-${message.id}`} className="font-medium text-body">
                                Why can&apos;t both be done?
                            </label>
                            <Textarea
                                id={`raise-decision-reason-${message.id}`}
                                autoFocus
                                rows={2}
                                value={raiseReason}
                                maxLength={300}
                                disabled={isRaising}
                                onChange={(event) => setRaiseReason(event.target.value)}
                                data-testid="raise-decision-reason"
                            />
                            {raiseError !== null && (
                                <p className="text-[12px] text-fail" role="alert" data-testid="raise-decision-error">
                                    {raiseError}
                                </p>
                            )}
                            <div className="flex justify-end gap-2">
                                <Button variant="secondary" className="h-7" onClick={closeRaise} disabled={isRaising} data-testid="raise-decision-cancel">
                                    Cancel
                                </Button>
                                <Button variant="primary" className="h-7" onClick={() => raise(message)} pending={isRaising} disabled={raiseReason.trim().length < 3} data-testid="raise-decision-submit">
                                    Raise
                                </Button>
                            </div>
                        </li>
                    )}
                    </Fragment>
                );
            })}
            {queue?.accountNote && (
                <li className="flex min-h-[26px] items-center gap-1.5 py-1 pr-2 pl-2.5 text-[11.5px] text-faint" data-testid="thread-queue-account">
                    <Info size={12} aria-hidden="true" className="shrink-0" />
                    <span>{queue.accountNote}</span>
                </li>
            )}
        </ul>
    );
}
