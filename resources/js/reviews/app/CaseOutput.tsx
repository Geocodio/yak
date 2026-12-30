import { cn } from '@geocodio/console-ui';
import type { CaseAnswer, ReviewCase, ShownCase } from './types';

const BLOCK = 'max-h-[60vh] overflow-auto rounded-chip border border-hair bg-panel-2 px-3 py-2.5 font-mono text-[12px] leading-5 break-words whitespace-pre-wrap text-body';

/** The commands of a case with what they printed. */
export function WhatYakRan({ commands }: { commands: ShownCase['ran'] }) {
    return (
        <div className={cn(BLOCK, 'max-h-56')} tabIndex={0} role="region" aria-label="What Yak ran" data-testid="review-case-ran">
            {commands.length === 0
                ? <span className="font-sans text-muted">This case needs no test data. Yak only opens the page.</span>
                : commands.map((line, index) => (
                    <div key={index} className={cn(index > 0 && 'mt-2')}>
                        <span>{line.command}</span>
                        {line.output !== '' && <span className="block text-muted">{line.output}</span>}
                        {!line.ok && <span className="block text-fail">This command failed.</span>}
                    </div>
                ))}
        </div>
    );
}

/** What the old and the new code answered to the same case: a request, a command, an email or a test run. */
export function CaseAnswers({ row, live }: { row: ReviewCase; live: CaseAnswer | null }) {
    const after = live ?? row.after;

    return (
        <section className="@container flex flex-col gap-2.5" data-testid="review-case-answers">
            {row.command !== null && <pre className="overflow-x-auto font-mono text-[12.5px] text-muted" tabIndex={0}>{row.kind === 'request' ? row.command : `$ ${row.command}`}</pre>}
            <div className={cn('grid gap-3', row.before !== null && '@min-[40rem]:grid-cols-2')}>
                {row.before !== null && <Answer title="Before" kind={row.kind} answer={row.before} />}
                <Answer title={row.before === null ? 'On this branch' : 'After'} kind={row.kind} answer={after} />
            </div>
            {row.before === null && <p className="text-[12.5px] text-muted">The old code gave no answer to this, so there is no "Before".</p>}
        </section>
    );
}

function Answer({ title, kind, answer }: { title: string; kind: ReviewCase['kind']; answer: CaseAnswer | null }) {
    const isEmpty = answer === null || answer.output.trim() === '';

    return (
        <div className="flex min-w-0 flex-col gap-1.5">
            <h3 className="flex items-center gap-1.5 text-[12.5px] font-medium text-muted">
                {kind === 'test' && answer !== null && <span className={cn('size-2 rounded-pill', answer.exitCode === 0 ? 'bg-ok' : 'bg-fail')} aria-hidden />}
                {title}
                {answer !== null && answer.exitCode !== null && answer.exitCode !== 0 && <span className="text-fail">{kind === 'request' ? 'server error' : kind === 'test' ? 'tests fail' : `exit code ${answer.exitCode}`}</span>}
                {kind === 'test' && answer?.exitCode === 0 && <span>tests pass</span>}
            </h3>
            {!isEmpty && kind === 'email' ? (
                // The mail was made by code of the branch: no scripts, no forms and no address of Yak.
                <iframe title={`${title}: the email`} srcDoc={answer.output} sandbox="" referrerPolicy="no-referrer" className="h-[60vh] w-full rounded-chip border border-hair bg-white" />
            ) : (
                <pre className={BLOCK} tabIndex={0}>{isEmpty ? <span className="font-sans text-muted">It printed nothing.</span> : answer.output}</pre>
            )}
        </div>
    );
}
