import { Button, cn } from '@geocodio/console-ui';
import { Columns2, Loader2, Maximize2, ThumbsUp } from 'lucide-react';
import { useCallback, useEffect, useMemo, useRef, useState, type ReactNode } from 'react';
import { PersonChip } from '@/components/threads/people/PersonChip';
import { PreferenceChip, VariantTag } from '@/components/threads/conversation/DecisionCard';
import { pickVariant, preferVariant, refusalOf } from '@/threads/decisions/decisionsApi';
import { variantPerson, variantsHead, variantTitle } from '@/threads/decisions/decisionWords';
import type { ThreadNotesHandle } from '@/threads/notes/useThreadNotes';
import { OutputStage } from '@/threads/output/OutputStage';
import { DESIGN_WIDTH, SIDE_BY_SIDE_QUERY } from '@/threads/output/pageScale';
import { usePageLoad } from '@/threads/output/usePageLoad';
import { currentVersion } from '@/threads/output/outputTargets';
import { useNoteModeKeys } from '@/threads/output/useNoteModeKeys';
import { ReportSpot } from '@/threads/presence/ReportSpot';
import { useMediaQuery } from '@/lib/useMediaQuery';
import { useMultiplayer } from '@/threads/presence/threadPresence';
import { raw } from '@/routes/shared-files';
import { isSharedFileNote, type SharedFileNote } from '@/types/thread-notes';
import type { ShownVariants, ThreadDecision, VariantKey, VariantSegment } from '@/types/thread-decisions';
import type { SharedFile, ThreadData } from '@/types/threads';
import { NoteModeToggle } from './NoteModeToggle';

type Props = {
    thread: ThreadData;
    decision: ThreadDecision;
    files: { a: SharedFile | null; b: SharedFile | null };
    /** The variant to start with, and the one to go to each time `openToken` changes. */
    openVariant?: VariantKey;
    openToken?: number;
    notes: ThreadNotesHandle;
    isLayerOn: boolean;
    /** True while a turn runs, which is when a missing variant is still being built. */
    isWorking: boolean;
    /** What stands first in the bar: the target picker of Preview, or the title of the window. */
    lead: ReactNode;
    /** What stands last in the bar, such as the button that closes the window. */
    trail?: ReactNode;
    /** The view fills the window, so both variants show next to each other where there is room. */
    isWindow?: boolean;
    onCompare?: () => void;
    onShownChange?: (shown: ShownVariants | null) => void;
    /** Escape while no note is being placed. */
    onEscape?: () => void;
};

const SEGMENT_BUTTON = 'inline-flex h-6 cursor-pointer items-center rounded-control px-2.5 text-[12px] whitespace-nowrap max-sm:h-9 max-sm:px-3.5';

function Switch<Value extends string>({ label, value, options, onChange, testId }: { label: string; value: Value; options: { key: Value; label: string; name?: string }[]; onChange: (value: Value) => void; testId: string }) {
    return (
        <div className="inline-flex shrink-0 items-center gap-0.5 rounded-control bg-panel-2 p-0.5" role="group" aria-label={label} data-testid={testId}>
            {options.map((option) => (
                <button
                    key={option.key}
                    type="button"
                    aria-pressed={value === option.key}
                    aria-label={option.name}
                    title={option.name}
                    onClick={() => onChange(option.key)}
                    className={cn(SEGMENT_BUTTON, value === option.key ? 'bg-panel font-medium text-body shadow-sm' : 'text-muted hover:text-body')}
                    data-testid={`${testId}-${option.key}`}
                >
                    {option.label}
                </button>
            ))}
        </div>
    );
}

/**
 * The two variants of a shared file, each laid out as on a desktop and scaled to the room it has, with who asked for it,
 * who prefers it, and notes. Preview shows one at a time. Both stay loaded, so a switch keeps the place on each page.
 */
export function VariantsView({ thread, decision, files, openVariant = 'a', openToken = 0, notes, isLayerOn, isWorking, lead, trail, isWindow = false, onCompare, onShownChange, onEscape }: Props) {
    const { myId } = useMultiplayer(thread);
    const hasRoomForBoth = useMediaQuery(SIDE_BY_SIDE_QUERY);
    const [chosen, setChosen] = useState<VariantSegment>(isWindow ? 'both' : openVariant);
    const [opened, setOpened] = useState({ openVariant, openToken });
    if (opened.openVariant !== openVariant || opened.openToken !== openToken) {
        setOpened({ openVariant, openToken });
        setChosen(openVariant);
    }
    const canShowBoth = isWindow && hasRoomForBoth;
    const segment: VariantSegment = chosen === 'both' && !canShowBoth ? openVariant : chosen;
    const [isFit, setIsFit] = useState(true);
    const [isNoteMode, setIsNoteMode] = useState(false);
    const [answered, setAnswered] = useState<ThreadDecision | null>(null);
    const [error, setError] = useState<string | null>(null);
    const shown = answered ?? decision;
    const isNoteModeRef = useRef(isNoteMode);
    isNoteModeRef.current = isNoteMode;
    const onEscapeRef = useRef(onEscape);
    onEscapeRef.current = onEscape;

    // The decision's own update, which arrives with the event feed, replaces what the last answer returned.
    useEffect(() => setAnswered(null), [decision]);

    useEffect(() => {
        onShownChange?.({ decisionId: decision.id, segment });

        return () => onShownChange?.(null);
    }, [decision.id, segment, onShownChange]);

    const handleKey = useCallback((key: 'n' | 'Escape') => {
        if (key === 'Escape' && !isNoteModeRef.current) {
            onEscapeRef.current?.();
        }
        setIsNoteMode(key === 'Escape' ? false : !isNoteModeRef.current);
    }, []);
    useNoteModeKeys(handleKey);

    // In the window the letters flip between the two, so a difference shows in the same place. The app's own shortcuts are off while a dialog is open, so N is heard here too.
    useEffect(() => {
        if (!isWindow) {
            return;
        }

        const onLetter = (event: KeyboardEvent): void => {
            const isWriting = event.target instanceof Element && event.target.closest('input, textarea, select, [contenteditable]') !== null;
            const key = event.key.toLowerCase();

            if (isWriting || event.metaKey || event.ctrlKey || event.altKey || event.repeat) {
                return;
            }
            if (key === 'a' || key === 'b') {
                setChosen(key);
            } else if (key === 'n') {
                handleKey('n');
            }
        };
        window.addEventListener('keydown', onLetter);

        return () => window.removeEventListener('keydown', onLetter);
    }, [isWindow, handleKey]);

    const mine = shown.preferences.find((preference) => preference.person.id === myId)?.variant ?? null;
    const prefer = async (variant: VariantKey) => {
        setError(null);
        const answer = await preferVariant(thread.id, decision.id, mine === variant ? null : variant);

        if ('decision' in answer) {
            setAnswered(answer.decision);
        } else {
            setError(refusalOf(answer));
        }
    };
    const [picking, setPicking] = useState<VariantKey | null>(null);
    const pick = async (variant: VariantKey) => {
        setPicking(variant);
        setError(null);
        const answer = await pickVariant(thread.id, decision.id, variant);

        if ('decision' in answer) {
            setAnswered(answer.decision);
        } else {
            setError(refusalOf(answer));
            setPicking(null);
        }
    };
    const reportedVariant: VariantKey = segment === 'both' ? 'a' : segment;
    const reported = files[reportedVariant];

    return (
        <div className="@container flex min-h-0 flex-1 flex-col gap-2.5 px-3 pt-3 pb-3" data-testid="variants-view" data-decision-id={decision.id} data-shown={segment}>
            {reported !== null && <ReportSpot spot={{ target: `file:${reported.id}`, path: null }} />}
            <div className="flex flex-wrap items-center gap-2 text-[12.5px] text-muted">
                {lead}
                <Switch
                    label="Variants shown"
                    testId="variants-segment"
                    value={segment}
                    onChange={setChosen}
                    options={[...(canShowBoth ? [{ key: 'both' as const, label: 'Side by side' }] : []), ...(['a', 'b'] as const).map((variant) => ({ key: variant, label: variant.toUpperCase(), name: `${variant.toUpperCase()}: ${variantTitle(decision, variant)}` }))]}
                />
                {!isWindow && decision.kind !== 'choice' && <span className="min-w-0 truncate">{variantsHead(decision)}</span>}
                <span className={cn('min-w-0 flex-1', isWindow && 'sm:hidden')} />
                <Switch label="Page size" testId="variants-zoom" value={isFit ? 'fit' : 'real'} onChange={(value) => setIsFit(value === 'fit')} options={[{ key: 'fit', label: 'Fit', name: 'Fit the whole width' }, { key: 'real', label: '100%', name: 'Real size' }]} />
                <NoteModeToggle isNoteMode={isNoteMode} onChange={setIsNoteMode} />
                {onCompare !== undefined && files.a !== null && files.b !== null && (
                    <button type="button" onClick={onCompare} className="inline-flex h-7 shrink-0 cursor-pointer items-center gap-1.5 rounded-control border border-hair bg-panel px-2.5 text-[12.5px] whitespace-nowrap text-body hover:bg-panel-2 max-sm:h-9" data-testid="variants-compare">
                        {hasRoomForBoth ? <Columns2 size={13} className="text-muted" aria-hidden /> : <Maximize2 size={13} className="text-muted" aria-hidden />}
                        {hasRoomForBoth ? 'Side by side' : 'Full window'}
                    </button>
                )}
                {trail}
            </div>
            {error !== null && (
                <p className="text-[12px] text-fail" role="alert" data-testid="variants-prefer-error">
                    {error}
                </p>
            )}
            <div className="relative min-h-0 flex-1">
                {(['a', 'b'] as const).map((variant) => (
                    <Pane
                        key={variant}
                        variant={variant}
                        segment={segment}
                        decision={shown}
                        file={files[variant]}
                        notes={notes}
                        isLayerOn={isLayerOn}
                        isNoteMode={isNoteMode}
                        isFit={isFit}
                        isWorking={isWorking}
                        isMine={mine === variant}
                        thread={thread}
                        isSpotReported={variant === reportedVariant}
                        onPrefer={decision.kind === 'choice' && !isLayerOn ? undefined : () => prefer(variant)}
                        onPick={decision.kind === 'choice' && shown.state === 'variants' ? () => pick(variant) : undefined}
                        isPicking={picking}
                        onNoteSaved={() => setIsNoteMode(false)}
                        onKey={handleKey}
                    />
                ))}
            </div>
        </div>
    );
}

function Pane({ variant, segment, isFit, decision, file, notes, isLayerOn, isNoteMode, isWorking, isMine, thread, isSpotReported, onPrefer, onPick, isPicking, onNoteSaved, onKey }: { variant: VariantKey; segment: VariantSegment; isFit: boolean; decision: ThreadDecision; file: SharedFile | null; notes: ThreadNotesHandle; isLayerOn: boolean; isNoteMode: boolean; isWorking: boolean; isMine: boolean; thread: ThreadData; isSpotReported: boolean; onPrefer?: () => void; onPick?: () => void; isPicking: VariantKey | null; onNoteSaved: () => void; onKey: (key: 'n' | 'Escape') => void }) {
    const isChoice = decision.kind === 'choice';
    const person = variantPerson(decision, variant);
    const isShown = segment === 'both' || segment === variant;
    const { state, loadCount, markReady, checkLoad, retry } = usePageLoad();
    const version = file === null ? 0 : currentVersion(file);
    const shownNotes = useMemo(() => (file === null ? [] : notes.notes.filter((note): note is SharedFileNote => isSharedFileNote(note) && note.anchor.artifactId === file.id)), [notes.notes, file]);

    return (
        <section
            aria-label={`${variant.toUpperCase()}: ${variantTitle(decision, variant)}`}
            inert={!isShown}
            className={cn(
                // A hidden variant keeps its size, so its page stays where the person left it.
                'absolute inset-y-0 flex min-w-0 flex-col overflow-hidden rounded-card border border-hair bg-panel shadow-card transition-[left,width,opacity,visibility] duration-300 ease-(--ease-out-quart) motion-reduce:transition-none',
                segment === 'both' ? 'w-[calc(50%-6px)]' : 'w-full',
                segment === 'both' && variant === 'b' ? 'left-[calc(50%+6px)]' : 'left-0',
                isShown ? 'z-[1]' : 'invisible opacity-0',
            )}
            data-testid={`variants-pane-${variant}`}
        >
            <header className="flex min-h-[46px] flex-wrap items-center gap-2 border-b border-hair py-2 pr-2.5 pl-3">
                <VariantTag variant={variant} person={isChoice ? null : person} large />
                <div className="flex min-w-0 flex-1 flex-col gap-0.5">
                    <b className="truncate text-[13px] font-semibold text-body">{variantTitle(decision, variant)}</b>
                    {!isChoice && (
                        <span className="self-start">
                            <PersonChip person={person} label="asked by" />
                        </span>
                    )}
                </div>
                <span className="inline-flex items-center gap-1" data-testid={`variants-pane-prefs-${variant}`}>
                    {decision.preferences
                        .filter((preference) => preference.variant === variant)
                        .map((preference) => (
                            <PreferenceChip key={preference.person.id ?? preference.person.name} person={preference.person} variant={variant} where="pane" />
                        ))}
                </span>
                {onPrefer !== undefined && (
                    <button
                        type="button"
                        aria-pressed={isMine}
                        onClick={onPrefer}
                        className={cn('inline-flex h-7 cursor-pointer items-center gap-1.5 rounded-control border px-2.5 text-[12px]', isMine ? 'border-[var(--text)] bg-[var(--text)] text-[var(--panel)]' : 'border-hair bg-panel text-body hover:bg-panel-2')}
                        data-testid={`variants-prefer-${variant}`}
                    >
                        <ThumbsUp size={12} aria-hidden />
                        Prefer
                    </button>
                )}
                {onPick !== undefined && (
                    <Button variant="secondary" className="h-7 px-2.5 text-[12px]" onClick={onPick} pending={isPicking === variant} disabled={isPicking !== null || file === null} aria-label={`Pick ${variant.toUpperCase()}: ${variantTitle(decision, variant)}`} data-testid={`variants-view-pick-${variant}`}>
                        Pick {variant.toUpperCase()}
                    </Button>
                )}
            </header>
            <div className="relative flex min-h-0 flex-1 flex-col">
                {file === null ? (
                    <p className="m-auto inline-flex items-center gap-2 rounded-card border border-hair bg-panel px-3 py-2 text-[12.5px] text-muted shadow-card" data-testid={`variants-building-${variant}`}>
                        {isWorking ? (
                            <>
                                <Loader2 size={13} className="animate-spin" aria-hidden />
                                <span>
                                    Yak is building this for <b className="font-medium text-body">{person.firstName}</b>
                                </span>
                            </>
                        ) : (
                            'Yak did not build this variant.'
                        )}
                    </p>
                ) : (
                    <OutputStage
                        src={raw.url({ publicId: file.id }, { query: { notes: 1, version } })}
                        title={`${file.name}, version ${version}`}
                        target={{ kind: 'shared_file', artifactId: file.id, version }}
                        isNoteMode={isNoteMode}
                        notes={notes}
                        shownNotes={shownNotes}
                        isLayerOn={isLayerOn}
                        onKey={onKey}
                        onNoteSaved={onNoteSaved}
                        thread={thread}
                        pageWidth={DESIGN_WIDTH}
                        isFit={isFit}
                        loadCount={loadCount}
                        onReadyChange={markReady}
                        onFrameLoad={checkLoad}
                        spot={isSpotReported ? { target: `file:${file.id}`, path: null } : null}
                    />
                )}
                {file !== null && state !== 'ready' && (
                    <div className="absolute inset-0 z-[1] flex flex-wrap items-center justify-center gap-2.5 bg-panel-2 p-4 text-[12.5px] text-muted" role="status" data-testid={`variants-page-${state}-${variant}`}>
                        {state === 'loading' ? (
                            <>
                                <Loader2 size={14} className="animate-spin" aria-hidden />
                                Loading {variant.toUpperCase()}
                            </>
                        ) : (
                            <>
                                This page did not load.
                                <Button variant="secondary" className="h-7 px-2.5 text-[12px]" onClick={retry}>Try again</Button>
                            </>
                        )}
                    </div>
                )}
            </div>
        </section>
    );
}
