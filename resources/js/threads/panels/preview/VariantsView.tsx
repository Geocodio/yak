import { cn } from '@geocodio/console-ui';
import { Columns2, Loader2, ThumbsUp } from 'lucide-react';
import { useCallback, useEffect, useMemo, useRef, useState, type ReactNode } from 'react';
import { PersonChip } from '@/components/threads/people/PersonChip';
import { PreferenceChip, VariantTag } from '@/components/threads/conversation/DecisionCard';
import { preferVariant, refusalOf } from '@/threads/decisions/decisionsApi';
import { variantPerson, variantTitle } from '@/threads/decisions/decisionWords';
import type { ThreadNotesHandle } from '@/threads/notes/useThreadNotes';
import { OutputStage } from '@/threads/output/OutputStage';
import { currentVersion } from '@/threads/output/outputTargets';
import { useNoteModeKeys } from '@/threads/output/useNoteModeKeys';
import { ReportSpot } from '@/threads/presence/ReportSpot';
import { useMultiplayer } from '@/threads/presence/threadPresence';
import { raw } from '@/routes/shared-files';
import { isSharedFileNote, type SharedFileNote } from '@/types/thread-notes';
import type { ThreadDecision, VariantKey } from '@/types/thread-decisions';
import type { SharedFile, ThreadData } from '@/types/threads';
import { NoteModeToggle } from './NoteModeToggle';

type Segment = 'both' | VariantKey;

const SEGMENTS: { key: Segment; label: string }[] = [
    { key: 'both', label: 'Side by side' },
    { key: 'a', label: 'A' },
    { key: 'b', label: 'B' },
];

type Props = {
    thread: ThreadData;
    decision: ThreadDecision;
    files: { a: SharedFile | null; b: SharedFile | null };
    notes: ThreadNotesHandle;
    isLayerOn: boolean;
    /** True while a turn runs, which is when a missing variant is still being built. */
    isWorking: boolean;
    /** The target picker of the Preview bar. */
    picker: ReactNode;
};

/** The two variants of a shared file next to each other, each with who asked for it, who prefers it, and notes. */
export function VariantsView({ thread, decision, files, notes, isLayerOn, isWorking, picker }: Props) {
    const { myId } = useMultiplayer(thread);
    const [segment, setSegment] = useState<Segment>('both');
    const [isNoteMode, setIsNoteMode] = useState(false);
    const [answered, setAnswered] = useState<ThreadDecision | null>(null);
    const [error, setError] = useState<string | null>(null);
    const shown = answered ?? decision;
    const isNoteModeRef = useRef(isNoteMode);
    isNoteModeRef.current = isNoteMode;

    // The decision's own update, which arrives with the event feed, replaces what the last answer returned.
    useEffect(() => setAnswered(null), [decision]);

    const handleKey = useCallback((key: 'n' | 'Escape') => setIsNoteMode(key === 'Escape' ? false : !isNoteModeRef.current), []);
    useNoteModeKeys(handleKey);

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
    const visible: VariantKey[] = segment === 'both' ? ['a', 'b'] : [segment];
    const reported = files[visible[0]];

    return (
        <div className="flex min-h-0 flex-1 flex-col gap-2.5 px-3.5 pt-3 pb-3.5" data-testid="variants-view" data-decision-id={decision.id}>
            {reported !== null && <ReportSpot spot={{ target: `file:${reported.id}`, path: null }} />}
            <div className="flex flex-wrap items-center gap-2 text-[12.5px] text-muted">
                {picker}
                <Columns2 size={14} aria-hidden />
                <span>
                    <b className="font-medium text-body">2 variants</b> of {decision.file?.fileName}
                </span>
                <span className="ml-auto" />
                <div className="inline-flex items-center gap-0.5 rounded-control bg-panel-2 p-0.5" role="group" aria-label="Variants shown" data-testid="variants-segment">
                    {SEGMENTS.map((option) => (
                        <button
                            key={option.key}
                            type="button"
                            aria-pressed={segment === option.key}
                            onClick={() => setSegment(option.key)}
                            className={cn('h-6 cursor-pointer rounded-control px-2.5 text-[12px]', segment === option.key ? 'bg-panel font-medium text-body shadow-sm' : 'text-muted')}
                            data-testid={`variants-segment-${option.key}`}
                        >
                            {option.label}
                        </button>
                    ))}
                </div>
                <NoteModeToggle isNoteMode={isNoteMode} onChange={setIsNoteMode} />
            </div>
            {error !== null && (
                <p className="text-[12px] text-fail" role="alert" data-testid="variants-prefer-error">
                    {error}
                </p>
            )}
            <div className={cn('grid min-h-0 flex-1 gap-3', segment === 'both' ? 'grid-cols-2' : 'grid-cols-1')}>
                {visible.map((variant) => (
                    <Pane
                        key={variant}
                        variant={variant}
                        decision={shown}
                        file={files[variant]}
                        notes={notes}
                        isLayerOn={isLayerOn}
                        isNoteMode={isNoteMode}
                        isWorking={isWorking}
                        isMine={mine === variant}
                        thread={thread}
                        isSpotReported={variant === visible[0]}
                        onPrefer={() => prefer(variant)}
                        onNoteSaved={() => setIsNoteMode(false)}
                        onKey={handleKey}
                    />
                ))}
            </div>
        </div>
    );
}

function Pane({ variant, decision, file, notes, isLayerOn, isNoteMode, isWorking, isMine, thread, isSpotReported, onPrefer, onNoteSaved, onKey }: { variant: VariantKey; decision: ThreadDecision; file: SharedFile | null; notes: ThreadNotesHandle; isLayerOn: boolean; isNoteMode: boolean; isWorking: boolean; isMine: boolean; thread: ThreadData; isSpotReported: boolean; onPrefer: () => void; onNoteSaved: () => void; onKey: (key: 'n' | 'Escape') => void }) {
    const person = variantPerson(decision, variant);
    const version = file === null ? 0 : currentVersion(file);
    const shownNotes = useMemo(() => (file === null ? [] : notes.notes.filter((note): note is SharedFileNote => isSharedFileNote(note) && note.anchor.artifactId === file.id)), [notes.notes, file]);

    return (
        <section className="flex min-w-0 flex-col overflow-hidden rounded-card border border-hair bg-panel shadow-card" data-testid={`variants-pane-${variant}`}>
            <header className="flex min-h-[46px] flex-wrap items-center gap-2 border-b border-hair py-2 pr-2.5 pl-3">
                <VariantTag variant={variant} person={person} large />
                <div className="flex min-w-0 flex-1 flex-col gap-0.5">
                    <b className="truncate text-[13px] font-semibold text-body">{variantTitle(decision, variant)}</b>
                    <span className="self-start">
                        <PersonChip person={person} label="asked by" />
                    </span>
                </div>
                <span className="inline-flex items-center gap-1" data-testid={`variants-pane-prefs-${variant}`}>
                    {decision.preferences
                        .filter((preference) => preference.variant === variant)
                        .map((preference) => (
                            <PreferenceChip key={preference.person.id ?? preference.person.name} person={preference.person} variant={variant} where="pane" />
                        ))}
                </span>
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
            </header>
            <div className="relative flex min-h-0 flex-1 flex-col">
                {file === null ? (
                    <p className="m-auto inline-flex items-center gap-2 rounded-card border border-hair bg-panel px-3 py-2 text-[12.5px] text-muted shadow-card" data-testid={`variants-building-${variant}`}>
                        {isWorking ? (
                            <>
                                <Loader2 size={13} className="animate-spin" aria-hidden />
                                <span>
                                    Claude is building this for <b className="font-medium text-body">{person.firstName}</b>
                                </span>
                            </>
                        ) : (
                            'Claude did not build this variant.'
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
                        spot={isSpotReported ? { target: `file:${file.id}`, path: null } : null}
                    />
                )}
            </div>
        </section>
    );
}
