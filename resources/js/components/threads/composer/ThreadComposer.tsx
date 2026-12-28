import { router, useForm, usePage } from '@inertiajs/react';
import { Button, Menu, Tooltip, cn, toast } from '@geocodio/console-ui';
import { ChevronUp, Layers, Plus } from 'lucide-react';
import { useMediaQuery } from '@/lib/useMediaQuery';
import { useEffect, useMemo, useRef, useState, type KeyboardEvent, type ReactNode } from 'react';
import { focusAfterPaletteCloses } from '@/commandPalette/focusAfterPaletteCloses';
import { THREAD_GROUP, composerActions } from '@/commandPalette/threadPageActions';
import { useCommandPaletteActions } from '@/commandPalette/useCommandPaletteActions';
import { canContinueTurn } from '@/components/threads/conversation/GuardStopCard';
import { QueuedMessages, STEERING_MODES, latestEditable, type QueuedRow } from '@/components/shared/QueuedMessages';
import { AttachButton, AttachmentDropOverlay, DraftAttachments } from '@/components/attachments/Attachments';
import { AttachmentTextarea, type AttachmentTextareaHandle } from '@/components/attachments/AttachmentTextarea';
import { useAttachmentDraft } from '@/components/attachments/useAttachmentDraft';
import { useServerDraft, type DraftSaveStatus } from './useServerDraft';
import { TypingLine } from './TypingLine';
import { useTypingSignal } from '@/threads/presence/useTypingSignal';
import { useMultiplayer } from '@/threads/presence/threadPresence';
import { raiseDecision, refusalOf } from '@/threads/decisions/decisionsApi';
import { insertMention, matchPeople, mentionQuery } from '@/threads/comments/mentions';
import { useMentionPeople } from '@/threads/comments/useMentionPeople';
import { composerModeState, isSeenByOthers } from '@/threads/comments/composerMode';
import { stopHint } from '@/threads/presence/stopHint';
import { outbox } from '@/threads/outbox/useOutbox';
import { stop } from '@/routes/threads';
import { order as orderQueue, resume as resumeQueue } from '@/routes/threads/queue';
import { destroy as destroyQueued, update as updateQueued } from '@/routes/threads/queued-messages';
import type { PersonRef } from '@/types/people';
import type { SteeringMode } from '@/types/tasks';
import type { TeleportData, ThreadComposer as ThreadComposerData, ThreadData, ThreadNotice, ThreadPageData, ThreadQueue, ThreadRequest } from '@/types/threads';
import { channelHint, composerCopy } from './composerCopy';
import { ModelPicker } from '@/components/accounts/ModelPicker';
import { AgentsBar } from './AgentsBar';
import { SavingBar } from './SavingBar';
import { WorkingBar } from './WorkingBar';
import { composerBar } from './composerBar';
import { ConnectionsLine } from '../conversation/ConnectionsLine';
import { ConflictBar } from './ConflictBar';
import { MENTION_MENU_ID, MentionMenu, mentionOptionId } from './MentionMenu';
import { ComposerModeSwitch, type ComposerMode } from './ComposerModeSwitch';
import { ContextRing } from './ContextRing';
import { Elapsed } from '@/components/activity/Elapsed';
import { TerrainMark } from '@/components/terrain/TerrainWait';
import { SLASH_MENU_ID, SlashMenu, slashOptionId } from './SlashMenu';
import { filterCommands, groupCommands, menuOrder, slashQuery, startsWithCommand, type SlashCommand, type SlashCommandsData } from './slashCommands';

const DISABLED_COPY: Partial<Record<ThreadComposerData['state'], string>> = {
    disabled_closed: 'This thread is closed.',
    disabled_blocked: 'Sending is paused until the problem above is fixed.',
    readonly: 'You can read this thread but not send messages.',
};

const MAX_MESSAGE_LENGTH = 20000;
const COMMENT_PLACEHOLDER = 'Comment for the team. Yak reads it but does not act on it.';
const COMMENT_WITH_FILES = 'A comment cannot carry files. Remove them or switch to Ask Yak.';
const NO_SLASH_COMMANDS: SlashCommandsData = { commands: [], capturedAt: null };

export function ThreadComposer({ queued = [], queue = null, thread, composer, notice, teleportState, isOffline = false, restoredDraft = null, request = null, onAddSubThread, isWaitingForRepository = false, slashCommands = NO_SLASH_COMMANDS, liveSteps = 0, stopRequester = null, joinChip = null, isSlim = false, onFocusChange, onBeforeFocus }: { /** Runs before a command puts the focus here, so the page can bring a hidden thread back. */ onBeforeFocus?: () => void; /** One line until the person uses it, also on a desktop screen: a card above needs the height. */ isSlim?: boolean; onFocusChange?: (isFocused: boolean) => void; joinChip?: ReactNode; queue?: ThreadQueue | null; stopRequester?: PersonRef | null; liveSteps?: number; slashCommands?: SlashCommandsData; isWaitingForRepository?: boolean; queued?: QueuedRow[]; request?: ThreadRequest | null; thread: ThreadData; composer: ThreadComposerData; notice: ThreadNotice | null; teleportState: TeleportData['state']; isOffline?: boolean; restoredDraft?: { text: string } | null; onAddSubThread?: () => void }) {
    const form = useForm<{ message: string; model: string | null; effort: string | null; attachments: File[]; attachment_refs: string[] }>({
        message: composer.draft,
        model: composer.model,
        effort: composer.effort,
        attachments: [],
        attachment_refs: [],
    });
    const { holds = [], idea } = usePage<Partial<ThreadPageData> & Record<string, unknown>>().props;
    const typing = useTypingSignal(thread);
    const multiplayer = useMultiplayer(thread);
    const stopLines = stopHint({ requester: stopRequester, others: multiplayer.others, myId: multiplayer.myId, isLayerOn: multiplayer.isLayerOn });
    const [mode, setMode] = useState<ComposerMode>('ask');
    const [steeringMode, setSteeringMode] = useState<SteeringMode>('steer');
    const isPhone = useMediaQuery('(max-width: 899px)');
    // Below desktop width, and beside an open question (`isSlim`), the composer rests as one slim bar. Focusing the field opens it with Send, the attach button,
    // the model picker and the hint. It stays open while a picker's popup takes the focus, and folds again after a send
    // or a tap outside it with nothing typed.
    const [isOpen, setIsOpen] = useState(false);
    const rootRef = useRef<HTMLDivElement>(null);
    const [editingQueuedId, setEditingQueuedId] = useState<number | null>(null);
    const [highlightedCommand, setHighlightedCommand] = useState<string | null>(null);
    const [isMenuDismissed, setIsMenuDismissed] = useState(false);
    const [caret, setCaret] = useState(0);
    const [highlightedPersonId, setHighlightedPersonId] = useState<number | null>(null);
    const [isMentionDismissed, setIsMentionDismissed] = useState(false);
    const pendingCaret = useRef<number | null>(null);
    const editorRef = useRef<AttachmentTextareaHandle>(null);
    const inputRef = useRef<HTMLTextAreaElement>(null);
    const disabled = composer.state === 'disabled_closed' || composer.state === 'disabled_computer' || composer.state === 'disabled_blocked' || composer.state === 'readonly';
    const working = composer.state === 'working';
    const bar = composerBar(composer, queued.length > 0, notice?.kind);
    const { hasModeSwitch, isComment } = composerModeState({ isLayerOn: multiplayer.isLayerOn, isSeenByOthers: isSeenByOthers(thread), mode, disabled });

    // A thread starts on Ask Yak; a sent comment switches back too.
    useEffect(() => {
        setMode('ask');
    }, [thread.id]);
    const isOwnerless = thread.canClaim === true && thread.parentThreadId === null && request?.starter.key === 'yak';
    const copy = composerCopy(notice, composer.state, teleportState, isOwnerless, idea !== undefined);
    const hint = DISABLED_COPY[composer.state] ?? (copy.isDefaultHint && request !== null ? channelHint(request.source, isOwnerless) : null) ?? copy.hint;
    const waitsForRepository = isWaitingForRepository && !thread.hasRepository && !disabled;
    const waitingPlaceholder = 'Add details for Yak. They are sent when work starts.';
    // On a phone the one-line field cannot hold the whole sentence, so the field shows its start and the accessible name carries all of it.
    const placeholder = isComment ? (isPhone ? 'Comment for the team' : COMMENT_PLACEHOLDER) : waitsForRepository ? (isPhone ? 'Add details for Yak' : waitingPlaceholder) : isOwnerless && copy.placeholder === 'Message Yak' ? (isPhone ? 'Message Yak to take over' : 'Message Yak to take over this thread') : copy.placeholder;
    const draftStatus = useServerDraft(thread.id, composer.draft, form.data.message, (message) => form.setData('message', message), !disabled);
    const draft = useAttachmentDraft({
        enabled: !disabled,
        firstNumber: composer.nextAttachmentNumber,
        onAdd: (added) => editorRef.current?.insertTokens(added),
    });
    const canContinue = notice !== null && canContinueTurn(notice, composer.state === 'readonly');
    const actions = useMemo(
        () =>
            composerActions({
                threadId: thread.id,
                isWorking: working,
                canStop: !disabled,
                canContinue,
                canFocus: !disabled,
                focusComposer: () => {
                    onBeforeFocus?.();
                    focusAfterPaletteCloses(inputRef.current);
                },
            }),
        [thread.id, working, disabled, canContinue, onBeforeFocus],
    );
    useCommandPaletteActions(THREAD_GROUP, actions);
    const errors = form.errors as Record<string, string | undefined>;
    const empty = form.data.message.trim() === '';

    const commandQuery = isComment ? null : slashQuery(form.data.message);
    const slashSections = useMemo(() => (commandQuery === null ? [] : groupCommands(filterCommands(slashCommands.commands, commandQuery))), [commandQuery, slashCommands.commands]);
    const slashOrder = useMemo(() => menuOrder(slashSections), [slashSections]);
    const isMenuOpen = !disabled && commandQuery !== null && !isMenuDismissed && (slashOrder.length > 0 || commandQuery !== '');
    const activeCommand = isMenuOpen ? (slashOrder.find((command) => command.name === highlightedCommand) ?? slashOrder[0] ?? null) : null;
    const messageCommand = isComment ? null : startsWithCommand(form.data.message, slashCommands.commands);
    // A Claude command runs as its own turn, so while Claude works it waits for the next one instead of steering.
    const isQueuedCommand = working && messageCommand !== null && messageCommand.kind !== 'yak';
    // While Yak works, the person picks whether the message steers the turn or waits as the next one.
    const canPickDelivery = working && !isComment && !isQueuedCommand;
    const steeringOption = STEERING_MODES.find((option) => option.mode === steeringMode) ?? STEERING_MODES[1];

    const completeCommand = (command: SlashCommand) => {
        form.setData('message', `/${command.name} `);
        setHighlightedCommand(null);
        inputRef.current?.focus();
    };

    const mention = isComment ? mentionQuery(form.data.message, caret) : null;
    const mentionPeople = useMentionPeople(thread.id, isComment);
    // oxlint-disable-next-line react-hooks/exhaustive-deps -- keyed on the query string; mention is a new object every render
    const mentionMatches = useMemo(() => (mention === null || mentionPeople.people === null ? [] : matchPeople(mentionPeople.people, mention.query)), [mention?.query, mentionPeople.people]);
    const isMentionMenuOpen = mention !== null && !isMentionDismissed && (mentionPeople.failed || mentionPeople.people !== null);
    const activePerson = isMentionMenuOpen ? (mentionMatches.find((person) => person.id === highlightedPersonId) ?? mentionMatches[0] ?? null) : null;

    const pickMention = (person: PersonRef) => {
        if (mention === null) {
            return;
        }

        const inserted = insertMention(form.data.message, mention.start, caret, person);
        form.setData('message', inserted.text);
        pendingCaret.current = inserted.caret;
        setCaret(inserted.caret);
        inputRef.current?.focus();
    };

    // The caret moves to the end of an inserted name once the field shows it.
    useEffect(() => {
        if (pendingCaret.current !== null) {
            inputRef.current?.setSelectionRange(pendingCaret.current, pendingCaret.current);
            pendingCaret.current = null;
        }
    }, [form.data.message]);

    useEffect(() => {
        setHighlightedPersonId(null);
        setIsMentionDismissed(false);
    }, [mention?.query, mention?.start]);

    // A new query starts the highlight over at the first row, and a closed menu opens again when the text changes.
    useEffect(() => {
        setHighlightedCommand(null);
        setIsMenuDismissed(false);
    }, [form.data.message]);

    // A message taken back from the conversation returns to the box, ahead of anything typed since.
    useEffect(() => {
        if (restoredDraft !== null) {
            form.setData('message', [restoredDraft.text, form.data.message].filter((part) => part.trim() !== '').join('\n\n'));
            inputRef.current?.focus();
        }
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [restoredDraft]);

    // A message Yak took in or someone removed no longer has its editor to close.
    useEffect(() => {
        if (editingQueuedId !== null && !queued.some((message) => message.id === editingQueuedId)) {
            setEditingQueuedId(null);
        }
    }, [queued, editingQueuedId]);
    const moveUp = (message: QueuedRow) => {
        const ids = queued.filter((row) => row.mode === 'queue' && row.position != null).sort((a, b) => (a.position ?? 0) - (b.position ?? 0)).map((row) => row.id);
        const index = ids.indexOf(message.id);

        if (index < 1) {
            return;
        }

        [ids[index - 1], ids[index]] = [ids[index], ids[index - 1]];
        router.put(orderQueue.url(thread.id), { ids }, { preserveScroll: true, onError: (errors) => toast.error(Object.values(errors)[0] ?? 'The queue changed. Try again.') });
    };
    const canManageQueued = composer.state !== 'readonly' && composer.state !== 'disabled_closed' && composer.state !== 'legacy';

    const rests = isPhone || isSlim;
    const isCollapsed = rests && !isOpen && !disabled && empty && draft.files.length === 0;
    const showTools = !isCollapsed;

    useEffect(() => {
        if (!rests || !isOpen || !empty || draft.files.length > 0) {
            return;
        }

        const foldOnOutsideTap = (event: PointerEvent) => {
            const target = event.target;
            // Popups such as the model picker render outside the app root; a tap in them keeps the composer open.
            if (!(target instanceof Node) || rootRef.current?.contains(target) || document.getElementById('app')?.contains(target) !== true) {
                return;
            }

            setIsOpen(false);
            inputRef.current?.blur();
        };
        document.addEventListener('pointerdown', foldOnOutsideTap);

        return () => document.removeEventListener('pointerdown', foldOnOutsideTap);
    }, [rests, isOpen, empty, draft.files.length]);

    // A desktop field keeps "open" from an earlier focus; when the card comes up, only a field in use stays open.
    useEffect(() => {
        if (isSlim && document.activeElement !== inputRef.current) {
            setIsOpen(false);
        }
    }, [isSlim]);

    // A reply answers the held steps on screen, never one that opened after it was sent.
    const openHoldIds = (): string[] | undefined => {
        const ids = holds.filter((hold) => hold.answer === null).map((hold) => hold.id);

        return ids.length === 0 ? undefined : ids;
    };

    const submit = () => {
        if (disabled || form.processing || empty) {
            return;
        }

        if (isComment && draft.files.length > 0) {
            form.setError('message', COMMENT_WITH_FILES);

            return;
        }

        typing.stop();

        // Every message goes through the send queue: it shows at once, with its images, and survives a bad link.
        if (form.data.message.length > MAX_MESSAGE_LENGTH) {
            form.setError('message', 'The message must not be longer than 20,000 characters.');

            return;
        }

        if (isComment) {
            outbox.enqueue(thread.id, form.data.message, null, null, [], [], 'comment');
            setMode('ask');
        } else {
            outbox.enqueue(thread.id, form.data.message, form.data.model, form.data.effort, draft.files, draft.refs, 'ask', canPickDelivery ? (steeringMode === 'queue' ? 'after_turn' : 'steer') : undefined, openHoldIds());
        }

        form.clearErrors();
        form.setData('message', '');
        draft.clear();

        if (rests) {
            setIsOpen(false);
            inputRef.current?.blur();
        }
    };

    const onKeyDown = (event: KeyboardEvent<HTMLTextAreaElement>) => {
        if (isMentionMenuOpen && !event.nativeEvent.isComposing) {
            if (event.key === 'Escape') {
                event.preventDefault();
                setIsMentionDismissed(true);

                return;
            }

            if (activePerson !== null) {
                const index = mentionMatches.indexOf(activePerson);

                if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
                    event.preventDefault();
                    setHighlightedPersonId(mentionMatches[(index + (event.key === 'ArrowDown' ? 1 : mentionMatches.length - 1)) % mentionMatches.length].id);

                    return;
                }

                if ((event.key === 'Tab' && !event.shiftKey) || (event.key === 'Enter' && !event.shiftKey)) {
                    event.preventDefault();
                    pickMention(activePerson);

                    return;
                }
            }
        }

        if (isMenuOpen && !event.nativeEvent.isComposing) {
            if (event.key === 'Escape') {
                event.preventDefault();
                setIsMenuDismissed(true);

                return;
            }

            if (activeCommand !== null) {
                const index = slashOrder.indexOf(activeCommand);

                if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
                    event.preventDefault();
                    setHighlightedCommand(slashOrder[(index + (event.key === 'ArrowDown' ? 1 : slashOrder.length - 1)) % slashOrder.length].name);

                    return;
                }

                if (event.key === 'Tab' && !event.shiftKey) {
                    event.preventDefault();
                    completeCommand(activeCommand);

                    return;
                }

                // Enter completes the highlighted row, and sends once the text already names a command.
                if (event.key === 'Enter' && !event.shiftKey && !slashOrder.some((command) => form.data.message === `/${command.name}`)) {
                    event.preventDefault();
                    completeCommand(activeCommand);

                    return;
                }
            }
        }

        // Up in an empty box edits the newest waiting message, as it does in the task composer.
        if (event.key === 'ArrowUp' && !event.shiftKey && !event.altKey && !event.metaKey && !event.ctrlKey && !event.nativeEvent.isComposing && form.data.message === '' && draft.files.length === 0 && draft.refs.length === 0 && canManageQueued) {
            const latest = latestEditable(queued);

            if (latest !== undefined) {
                event.preventDefault();
                setEditingQueuedId(latest.id);

                return;
            }
        }

        if (event.key === 'Enter' && !event.shiftKey && !event.nativeEvent.isComposing) {
            event.preventDefault();
            submit();
        }
    };

    const sendControls = (
            <div className="flex shrink-0 gap-2 max-lg:p-1 in-data-[slim=true]:pr-2">
                {working && (() => {
                    const stopButton = (
                        <Button variant="secondary" className="h-7 max-lg:h-11" onClick={() => router.post(stop.url(thread.id), {}, { preserveScroll: true })} data-testid="thread-stop">
                            Stop
                        </Button>
                    );

                    return stopLines === null ? stopButton : <Tooltip label={stopLines.join('\n')} className="whitespace-pre-line" data-testid="thread-stop-hint">{stopButton}</Tooltip>;
                })()}
                <div className={cn('flex shrink-0', isCollapsed && 'hidden')}>
                    <Button
                        variant="primary"
                        className={cn('h-7 max-lg:h-11', canPickDelivery && 'rounded-r-none')}
                        onClick={submit}
                        pending={form.processing}
                        disabled={disabled || empty}
                        data-testid="thread-send"
                    >
                        {isComment ? 'Comment' : waitsForRepository ? 'Queue' : canPickDelivery ? steeringOption.label : 'Send'}
                    </Button>
                    {canPickDelivery && (
                        <Menu
                            trigger={<ChevronUp size={13} aria-hidden />}
                            aria-label="When Yak reads it"
                            className="h-7 justify-center rounded-r-control border-l border-accent-ink/20 bg-accent px-1.5 text-accent-ink shadow-card hover:opacity-90 max-lg:h-11"
                            // Menu rows are a fixed single line; let these grow to fit the hint under each label.
                            popupClassName="[&_[role^=menuitem]]:h-auto [&_[role^=menuitem]]:py-1.5"
                            align="end"
                            items={STEERING_MODES.map(({ mode: option, label, hint, icon: Icon }) => ({
                                key: option,
                                // Menu types labels as strings but renders whatever it is given.
                                label: (
                                    <span className="flex flex-col">
                                        <span>{label}</span>
                                        <span className="text-[11.5px] text-muted">{hint}</span>
                                    </span>
                                ) as unknown as string,
                                icon: <Icon size={13} />,
                                checked: steeringMode === option,
                                onSelect: () => setSteeringMode(option),
                                testId: `composer-mode-${option}`,
                            }))}
                            data-testid="composer-mode"
                        />
                    )}
                </div>
            </div>
    );

    const isTypingShown = typing.typists.length > 0 || typing.commentTypists.length > 0;
    // The chip floats above the composer; the margin makes room for it, so it never covers the end of the conversation.
    const chipRoom = joinChip === null ? '' : isTypingShown ? 'mt-[84px]' : 'mt-12';

    return (
        <div ref={rootRef} data-collapsed={isCollapsed ? 'true' : 'false'} className={`shrink-0 bg-app px-4 pt-1 pb-4 max-lg:border-t max-lg:border-hair max-lg:px-3.5 max-lg:pt-2.5 max-lg:pb-[max(1rem,env(safe-area-inset-bottom))] lg:px-8 ${chipRoom}`} data-testid="thread-composer">
            <div className="mx-auto max-w-[820px]">
                <div className="@container relative rounded-card border border-hair bg-panel shadow-card focus-within:border-accent max-lg:flex max-lg:flex-wrap max-lg:items-center data-[slim=true]:flex data-[slim=true]:flex-wrap data-[slim=true]:items-center" data-slim={isCollapsed} {...draft.dropzoneProps}>
                    {joinChip !== null && (
                        <div className={`absolute right-0 left-0 z-[6] mx-auto flex w-max justify-center ${isTypingShown ? 'top-[-82px]' : 'top-[-48px]'}`}>{joinChip}</div>
                    )}
                    <TypingLine people={typing.typists.length > 0 ? typing.typists : typing.commentTypists} mode={typing.typists.length > 0 ? 'ask' : 'comment'} />
                    <AttachmentDropOverlay draft={draft} />
                    {isMentionMenuOpen && <MentionMenu people={mentionMatches} activeId={activePerson?.id ?? null} onPick={pickMention} failed={mentionPeople.failed} />}
                    {isMenuOpen && commandQuery !== null && <SlashMenu sections={slashSections} query={commandQuery} activeName={activeCommand?.name ?? null} onPick={completeCommand} />}
                    {/* Only the top row follows the round corners of the message box. */}
                    <div className="min-w-0 rounded-t-[inherit] empty:hidden max-lg:basis-full *:first:rounded-t-[inherit] in-data-[slim=true]:basis-full">
                        <ConnectionsLine threadId={thread.id} />
                        {bar?.kind === 'working' && !isCollapsed && <WorkingBar label={bar.label} since={bar.since} next={bar.next} />}
                        {bar?.kind === 'saving' && <SavingBar since={bar.since} isCollapsed={isCollapsed} />}
                        {bar?.kind === 'conflicts' && <ConflictBar threadId={thread.id} rowId={bar.rowId} label={bar.label} />}
                    </div>
                    <AgentsBar />
                    <QueuedMessages
                        messages={queued}
                        updateUrl={(message) => updateQueued.url({ thread: thread.id, message: message.id })}
                        removeUrl={(message) => destroyQueued.url({ thread: thread.id, message: message.id })}
                        canEdit={canManageQueued}
                        canSteerNow={working}
                        // The waiting card already says what the queue waits for.
                        queue={queue?.pause?.reason === 'blocked' && notice !== null ? { ...queue, pause: null } : queue}
                        onResume={(onFinish) => router.post(resumeQueue.url(thread.id), {}, { preserveScroll: true, onError: (errors) => toast.error(Object.values(errors)[0] ?? 'Could not resume the queue.'), onFinish })}
                        onMoveUp={moveUp}
                        canRaiseDecision={multiplayer.isShared && queue?.pause?.reason !== 'decision'}
                        onRaiseDecision={async (requestId, reason) => refusalOf(await raiseDecision(thread.id, requestId, reason))}
                        onEdit={(message) => setEditingQueuedId(message.id)}
                        inlineEditingId={editingQueuedId}
                        onInlineEditEnd={() => setEditingQueuedId(null)}
                        testId="thread-queued-messages"
                        className="max-h-40 overflow-y-auto max-lg:basis-full in-data-[slim=true]:basis-full"
                    />
                    {bar?.kind === 'working' && isCollapsed && (
                        <span className="flex shrink-0 items-center gap-1.5 pl-3 text-[13px] text-muted" data-testid="thread-composer-working">
                            <TerrainMark size={14} />
                            <span className="sr-only">{bar.label}</span>
                            {bar.since !== null && <Elapsed since={bar.since} className="tnum" />}
                        </span>
                    )}
                    <AttachmentTextarea
                        ref={editorRef}
                        inputRef={inputRef}
                        draft={draft}
                        rows={rests ? 1 : 2}
                        wrapperClassName="in-data-[slim=true]:min-w-32 in-data-[slim=true]:flex-1 in-data-[slim=true]:self-center max-lg:min-w-32 max-lg:flex-1 max-lg:self-center"
                        placeholder={isOffline && !disabled ? 'Sends when back online' : placeholder}
                        value={form.data.message}
                        onValueChange={(value) => {
                            form.setData('message', value);
                            setCaret(inputRef.current?.selectionStart ?? value.length);
                            typing.notify(value, isComment ? 'comment' : 'ask');
                        }}
                        onKeyDown={onKeyDown}
                        onKeyUp={() => isComment && setCaret(inputRef.current?.selectionStart ?? 0)}
                        onClick={() => isComment && setCaret(inputRef.current?.selectionStart ?? 0)}
                        onPaste={draft.onPaste}
                        // Only the field opens the row: a button that takes the focus must not move under the finger that presses it.
                        onFocus={() => { setIsOpen(true); onFocusChange?.(true); }}
                        onBlur={() => onFocusChange?.(false)}
                        disabled={disabled}
                        aria-label={isComment ? COMMENT_PLACEHOLDER : waitsForRepository ? waitingPlaceholder : undefined}
                        aria-invalid={errors.message ? true : undefined}
                        role="combobox"
                        aria-autocomplete="list"
                        aria-haspopup="listbox"
                        aria-expanded={(isMenuOpen && slashOrder.length > 0) || (isMentionMenuOpen && mentionMatches.length > 0)}
                        aria-controls={isMentionMenuOpen && mentionMatches.length > 0 ? MENTION_MENU_ID : isMenuOpen && slashOrder.length > 0 ? SLASH_MENU_ID : undefined}
                        aria-activedescendant={activePerson !== null ? mentionOptionId(activePerson) : activeCommand === null ? undefined : slashOptionId(activeCommand)}
                        className="w-full resize-none border-0 shadow-none focus:ring-0 max-lg:min-h-11 in-data-[slim=true]:min-h-11 in-data-[slim=true]:py-3"
                        data-testid="thread-composer-input"
                    />
                    {(isPhone || isCollapsed) && sendControls}
                    <div className="max-lg:basis-full in-data-[slim=true]:basis-full">
                        <DraftAttachments draft={draft} errors={errors} progress={null} />
                    </div>
                    {(errors.message || errors.model) && (
                        <p role="alert" data-testid="thread-composer-error" className="px-3 pb-2 text-[12px] max-lg:basis-full text-fail">
                            {errors.message ?? errors.model}
                        </p>
                    )}
                    <div className={cn('flex items-center justify-between gap-3 border-t border-hair px-3 py-2 max-lg:basis-full', !showTools && 'hidden')} data-testid="thread-composer-tools-row">
                        {/* A tool without room wraps out of sight: first the hint, then the ring. */}
                        <div className={cn('flex min-w-0 items-center gap-3 @max-md:gap-x-2 max-lg:flex-1 max-lg:flex-wrap max-lg:gap-x-1 max-lg:[&_button]:min-h-11 max-lg:[&_button]:min-w-11', hasModeSwitch ? 'flex-wrap gap-y-1' : draftStatus === 'idle' && 'lg:h-7 lg:flex-wrap lg:content-start lg:gap-y-2 lg:overflow-clip lg:[overflow-clip-margin:4px]')} data-testid="thread-composer-tools">
                            {hasModeSwitch && <ComposerModeSwitch mode={mode} onChange={setMode} />}
                            {!disabled && onAddSubThread !== undefined && (
                                <Menu
                                    trigger={<Plus size={14} aria-hidden />}
                                    aria-label="Add"
                                    items={[{ key: 'sub-thread', label: 'Add a sub-thread', icon: <Layers size={14} />, onSelect: onAddSubThread, testId: 'composer-add-sub-thread' }]}
                                    className="size-7 justify-center rounded-[6px] p-0 text-muted hover:bg-panel-2 hover:text-body"
                                    data-testid="composer-plus-menu"
                                />
                            )}
                            {!disabled && !isComment && <AttachButton draft={draft} disabled={form.processing} />}
                            {!isComment && <ModelPicker variant="inline" models={composer.models} value={form.data.model} onChange={(model) => form.setData('model', model)} effort={form.data.effort} onEffortChange={(effort) => form.setData('effort', effort)} disabled={disabled} testId="composer-model" />}
                            {!isComment && <ContextRing liveSteps={liveSteps} composer={composer} model={form.data.model} threadId={thread.id} />}
                            {draftStatus === 'idle' ? (
                                <span className={cn('text-[11px] text-faint lg:truncate max-lg:basis-full', hint.startsWith('Enter to send') && 'max-lg:hidden @max-md:hidden')} data-testid="thread-composer-hint">
                                    {isQueuedCommand ? 'Sent as the next turn while Yak is working' : hint}
                                </span>
                            ) : (
                                <DraftStatusLine status={draftStatus} />
                            )}
                        </div>
                        {!isPhone && !isCollapsed && sendControls}
                    </div>
                </div>
            </div>
        </div>
    );
}

const DRAFT_STATUS_COPY: Record<Exclude<DraftSaveStatus, 'idle'>, string> = {
    offline: 'Offline. Your draft is kept on this device and saves when you reconnect.',
    retrying: 'Draft not saved yet. Retrying…',
    saved: 'Draft saved',
};

/** Replaces the hint while saving the draft is in trouble, and for a moment once it recovers. */
function DraftStatusLine({ status }: { status: Exclude<DraftSaveStatus, 'idle'> }) {
    return (
        <span role="status" className="inline-flex items-center gap-1.5 text-[11px] text-muted max-lg:basis-full" data-testid="thread-composer-draft-status" data-status={status}>
            <span aria-hidden className={cn('size-[7px] shrink-0 rounded-pill', status === 'saved' ? 'bg-ok' : 'bg-warn motion-safe:animate-pulse')} />
            {DRAFT_STATUS_COPY[status]}
        </span>
    );
}
