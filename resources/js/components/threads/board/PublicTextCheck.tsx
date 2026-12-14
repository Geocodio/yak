import { Button, Textarea } from '@geocodio/console-ui';
import { useId, useState } from 'react';
import { leaveOut, send } from '@/routes/threads/public-text';
import type { PublicTextCheck as Check } from '@/types/redesign';
import { checkWords, publicTextProblem } from './boardWords';
import { useBoardAction } from './useBoardAction';

type Props = {
    checks: Check[];
    rootId: string;
    canDrive: boolean;
    /** Who decides when the viewer cannot. */
    decider: string | null;
    /** Called after a decision went through, so focus has somewhere to go when the card is gone. */
    onDecided: () => void;
};

/** Text for a public repo, waiting for a person: read it, change it, send it or leave it out. Oldest first. */
export function PublicTextChecks({ checks, rootId, canDrive, decider, onDecided }: Props) {
    return (
        <div className="grid gap-2.5" data-testid="public-text-checks">
            {checks.map((check) => (
                <CheckCard key={check.id} check={check} rootId={rootId} canDrive={canDrive} decider={decider} onDecided={onDecided} />
            ))}
        </div>
    );
}

function CheckCard({ check, rootId, canDrive, decider, onDecided }: { check: Check; rootId: string; canDrive: boolean; decider: string | null; onDecided: () => void }) {
    const action = useBoardAction();
    const labelId = useId();
    const problemId = useId();
    const words = checkWords(check);
    /** What the person typed; null until they type, so a newer text from the server shows until then. */
    const [typed, setTyped] = useState<string | null>(null);
    const text = typed ?? check.text;
    const problem = publicTextProblem(text);
    const target = { thread: rootId, check: check.id };
    const isBusy = action.pending !== null;

    return (
        <section aria-labelledby={labelId} className="grid gap-2 rounded-card bg-public-soft p-3.5 text-[13px] leading-5 text-body" data-testid="public-text-check" data-kind={check.kind}>
            <h3 id={labelId} className="m-0 flex flex-wrap items-center gap-2 text-[13px] font-semibold text-public">
                {words.title}
            </h3>
            <p className="m-0">{words.intro}</p>
            {check.reason !== null && (
                <p className="m-0 font-medium" data-testid="public-text-reason">
                    {check.reason}
                </p>
            )}
            {canDrive ? (
                <>
                    <Textarea
                        rows={4}
                        value={text}
                        disabled={isBusy}
                        onChange={(event) => setTyped(event.target.value)}
                        aria-label={`Text for ${check.repo}`}
                        aria-invalid={problem !== null}
                        aria-describedby={problem === null ? undefined : problemId}
                        className="max-h-64 resize-y overflow-y-auto"
                        data-testid="public-text-input"
                    />
                    {problem !== null && (
                        <p id={problemId} className="m-0 text-[12.5px] text-fail" data-testid="public-text-problem">
                            {problem}
                        </p>
                    )}
                    <div className="flex flex-wrap items-center gap-2">
                        <Button variant="primary" className="h-8.5 max-sm:h-10" pending={action.pending === 'send'} disabled={isBusy || problem !== null} onClick={() => action.run('send', 'post', send.url(target), { text: text.trim() }, onDecided)} data-testid="public-text-send">
                            {words.send}
                        </Button>
                        <Button variant="secondary" className="h-8.5 max-sm:h-10" pending={action.pending === 'leave-out'} disabled={isBusy} onClick={() => action.run('leave-out', 'post', leaveOut.url(target), {}, onDecided)} data-testid="public-text-leave-out">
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
