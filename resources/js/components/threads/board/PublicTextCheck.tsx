import { Button, Textarea } from '@geocodio/console-ui';
import { useEffect, useId, useRef, useState } from 'react';
import { leaveOut, send } from '@/routes/threads/public-text';
import type { PublicTextCheck as Check } from '@/types/redesign';
import { checkLabel, checkWords, publicTextProblem } from './boardWords';
import { forgetCheckView, rememberCheckView, rememberedCheckView, type CheckView } from './publicTextViews';
import { useBoardAction } from './useBoardAction';

type Props = {
    checks: Check[];
    rootId: string;
    canDrive: boolean;
    /** Who decides when the viewer cannot. */
    decider: string | null;
    /** Called after a decision went through, so focus and the announcement have somewhere to go when the card is gone. */
    onDecided: (what: 'sent' | 'left out') => void;
};

/** Text for a public repo, waiting for a person: read it, change it, send it or leave it out. Oldest first. */
export function PublicTextChecks({ checks, rootId, canDrive, decider, onDecided }: Props) {
    return (
        <div className="grid gap-2.5" data-testid="public-text-checks">
            {checks.map((check, index) => (
                <CheckCard key={check.id} check={check} label={checkLabel(check, index, checks.length)} rootId={rootId} canDrive={canDrive} decider={decider} onDecided={onDecided} />
            ))}
        </div>
    );
}

type CardProps = { check: Check; label: string; rootId: string; canDrive: boolean; decider: string | null; onDecided: (what: 'sent' | 'left out') => void };

function CheckCard({ check, label, rootId, canDrive, decider, onDecided }: CardProps) {
    const action = useBoardAction();
    const section = useRef<HTMLElement>(null);
    const pressed = useRef<'send' | 'leave-out' | null>(null);
    const labelId = useId();
    const problemId = useId();
    const words = checkWords(check);
    /** The text and revision the person first read, and what they typed over it. A newer text from the server never replaces what they see. */
    const [view, setView] = useState<CheckView>(() => rememberedCheckView(check.id) ?? { revision: check.revision, text: check.text, typed: null });
    const text = view.typed ?? view.text;
    const hasChanged = check.revision !== view.revision;
    const problem = hasChanged ? 'Read the new text first.' : publicTextProblem(text);
    const target = { thread: rootId, check: check.id };
    const isBusy = action.pending !== null;

    useEffect(() => rememberCheckView(check.id, view), [check.id, view]);

    // A newer revision that holds the words already in the box changes nothing for the person, so it is taken over quietly.
    useEffect(() => {
        if (hasChanged && check.text.trim() === text.trim()) {
            setView((current) => ({ ...current, revision: check.revision }));
        }
    }, [hasChanged, check.revision, check.text, text]);

    // A refusal leaves the buttons as they were, and the focus on the one that was pressed.
    useEffect(() => {
        if (action.pending === null && action.error !== null && pressed.current !== null) {
            // A refusal because the text changed turns Send off, so the focus goes to the way on.
            const target = hasChanged ? 'show-new' : pressed.current;
            section.current?.querySelector<HTMLButtonElement>(`[data-testid="public-text-${target}"]`)?.focus();
            pressed.current = null;
        }
    }, [action.pending, action.error, hasChanged]);

    const decide = (name: 'send' | 'leave-out') => {
        pressed.current = name;
        const done = () => {
            forgetCheckView(check.id);
            onDecided(name === 'send' ? 'sent' : 'left out');
        };

        if (name === 'send') {
            action.run('send', 'post', send.url(target), { text: text.trim(), revision: view.revision }, done);
        } else {
            action.run('leave-out', 'post', leaveOut.url(target), {}, done);
        }
    };

    return (
        <section ref={section} aria-label={label} className="grid gap-2 rounded-card bg-public-soft p-3.5 text-[13px] leading-5 text-body" data-testid="public-text-check" data-kind={check.kind} data-revision={view.revision}>
            <h4 id={labelId} className="m-0 text-[13px] font-semibold text-public">
                {words.title}
            </h4>
            <p className="m-0">{words.intro}</p>
            {check.reason !== null && (
                <p className="m-0 font-medium" data-testid="public-text-reason">
                    {check.reason}
                </p>
            )}
            {canDrive ? (
                <>
                    {hasChanged && (
                        <div className="flex flex-wrap items-center gap-2 rounded-control border border-hair-strong bg-panel px-3 py-2" data-testid="public-text-changed">
                            <p className="m-0 mr-auto font-medium">Yak changed this text.</p>
                            <Button variant="secondary" className="h-7 px-2.5 text-[12.5px] max-sm:h-9" onClick={() => setView({ revision: check.revision, text: check.text, typed: null })} data-testid="public-text-show-new">
                                Show the new text
                            </Button>
                            {view.typed !== null && (
                                <Button variant="secondary" className="h-7 px-2.5 text-[12.5px] max-sm:h-9" onClick={() => setView({ ...view, revision: check.revision })} data-testid="public-text-keep-mine">
                                    Keep mine
                                </Button>
                            )}
                        </div>
                    )}
                    <Textarea
                        rows={4}
                        value={text}
                        disabled={isBusy}
                        onChange={(event) => setView({ ...view, typed: event.target.value })}
                        aria-label={label}
                        aria-invalid={problem !== null && !hasChanged}
                        aria-describedby={problem === null ? undefined : problemId}
                        className="max-h-64 resize-y overflow-y-auto"
                        data-testid="public-text-input"
                    />
                    {problem !== null && (
                        <p id={problemId} className="m-0 text-[12.5px] text-body" data-testid="public-text-problem">
                            {problem}
                        </p>
                    )}
                    <div className="flex flex-wrap items-center gap-2">
                        <Button variant="primary" className="h-8.5 max-sm:h-10" pending={action.pending === 'send'} disabled={isBusy || problem !== null} aria-describedby={problem === null ? undefined : problemId} onClick={() => decide('send')} data-testid="public-text-send">
                            {words.send}
                        </Button>
                        <Button variant="secondary" className="h-8.5 max-sm:h-10" pending={action.pending === 'leave-out'} disabled={isBusy} onClick={() => decide('leave-out')} data-testid="public-text-leave-out">
                            Leave it out
                        </Button>
                        <span className="text-[12.5px] text-muted">{words.consequence}</span>
                    </div>
                    {action.error !== null && (
                        <p className="m-0 text-[12.5px] text-fail" role="alert" data-testid="public-text-error">
                            {action.error}
                        </p>
                    )}
                </>
            ) : (
                <>
                    <p className="m-0 max-h-64 overflow-y-auto rounded-control border border-hair-strong bg-panel px-3 py-2 whitespace-pre-line wrap-break-word" data-testid="public-text-readonly">
                        {check.text}
                    </p>
                    <p className="m-0 text-[12.5px] text-muted" data-testid="public-text-decider">
                        {decider === null ? 'A person who can drive this thread decides.' : `${decider} decides whether this is sent.`}
                    </p>
                </>
            )}
        </section>
    );
}
