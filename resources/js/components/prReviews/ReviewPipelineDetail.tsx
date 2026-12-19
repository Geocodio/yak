import { Badge } from '@geocodio/console-ui';
import type { ReactNode } from 'react';
import type { PrReviewPipeline, PrReviewPipelineRun, PrReviewPipelineSpecialist } from '@/types/prReviews';
import {
    DECISION_LABEL,
    EVENT,
    SEVERITY,
    STATE_LABEL,
    STATE_TONE,
    StatusIcon,
    candidateOutcome,
    clock,
    duration,
    hasDeepReview,
    runNodeId,
    span,
    specialistNodeId,
    type IconKind,
} from './pipelineParts';

type Pair = [string, ReactNode] | null | false;

function KeyValues({ pairs }: { pairs: Pair[] }) {
    return (
        <dl className="mb-2.5 grid grid-cols-[repeat(auto-fill,minmax(170px,1fr))] gap-x-5 gap-y-2.5">
            {pairs.filter((pair): pair is [string, ReactNode] => Boolean(pair)).map(([key, value]) => (
                <div key={key}>
                    <dt className="text-[11px] font-medium uppercase tracking-[0.04em] text-faint">{key}</dt>
                    <dd className="mt-px text-[12.5px] text-body">{value}</dd>
                </div>
            ))}
        </dl>
    );
}

const Muted = ({ children, className = '' }: { children: ReactNode; className?: string }) => <p className={`text-[12.5px] text-muted ${className}`}>{children}</p>;
const Text = ({ children }: { children: ReactNode }) => <p className="text-[12.5px] text-body">{children}</p>;
const StateBadge = ({ state }: { state: keyof typeof STATE_TONE }) => <Badge tone={STATE_TONE[state]}>{STATE_LABEL[state]}</Badge>;
const Tnum = ({ children }: { children: ReactNode }) => <span className="tabular-nums">{children}</span>;

function EventBadge({ event }: { event: string | null }) {
    if (event === null) {
        return null;
    }

    const known = EVENT[event] ?? { tone: 'neutral' as const, label: event };

    return <Badge tone={known.tone}>{known.label}</Badge>;
}

function Reasons({ reasons, icon }: { reasons: string[]; icon: IconKind }) {
    return (
        <ul className="mt-1.5 grid gap-1 text-[12.5px] text-body">
            {reasons.map((reason, index) => (
                <li key={index} className="flex items-center gap-2">
                    <StatusIcon kind={icon} />
                    <span className="min-w-0 wrap-anywhere">{reason}</span>
                </li>
            ))}
        </ul>
    );
}

function CandidateTable({ pipeline, highlighted }: { pipeline: PrReviewPipeline; highlighted: number | null }) {
    const cell = 'border-b border-hair py-[7px] pr-3 align-top';

    return (
        <table className="w-full border-collapse text-[12px]">
            <thead>
                <tr>
                    {['#', 'Severity', 'File', 'Claim', 'Outcome'].map((heading) => (
                        <th key={heading} className="border-b border-hair py-1.5 pr-3 text-left text-[11px] font-medium uppercase tracking-[0.04em] text-faint">
                            {heading}
                        </th>
                    ))}
                </tr>
            </thead>
            <tbody className="[&>tr:last-child>td]:border-b-0">
                {pipeline.prove.candidates.map((candidate, index) => {
                    const severity = SEVERITY[candidate.severity] ?? { tone: 'neutral' as const, label: candidate.severity };
                    const outcome = candidateOutcome(candidate);

                    return (
                        <tr key={index} className={highlighted === index ? '[&>td]:bg-accent-soft' : undefined} data-testid={`pipeline-candidate-row-${index}`}>
                            <td className={`${cell} tabular-nums text-muted`}>{candidate.n}</td>
                            <td className={cell}>
                                <Badge tone={severity.tone}>{severity.label}</Badge>
                            </td>
                            <td className={`${cell} break-all font-mono text-muted`}>
                                {candidate.file}
                                {candidate.line !== null && `:${candidate.line}`}
                            </td>
                            <td className={`${cell} break-words text-body wrap-anywhere`}>{candidate.claim}</td>
                            <td className={cell}>
                                <span className="inline-flex items-center gap-1.5 text-body">
                                    <StatusIcon kind={outcome.icon} />
                                    {outcome.label}
                                </span>
                            </td>
                        </tr>
                    );
                })}
            </tbody>
        </table>
    );
}

function RunBody({ run, now }: { run: PrReviewPipelineRun; now: number | null }) {
    return (
        <KeyValues
            pairs={[
                ['State', <StateBadge key="s" state={run.state} />],
                run.startedAt !== null && ['Time', <Tnum key="t">{span(run.startedAt, run.finishedAt, run.state === 'running' ? now : null) ?? '–'}</Tnum>],
                ['Steps', <Tnum key="n">{run.steps === null ? `limit ${run.stepLimit}` : `${run.steps} of ${run.stepLimit}`}</Tnum>],
                ['Candidates', run.candidates !== null ? run.candidates : run.state === 'running' ? 'Not reported yet' : 'Counted when the review is stored'],
            ]}
        />
    );
}

/** What Yak knows about the selected node, using only the fields of the `pipeline` prop. */
export function ReviewPipelineDetail({ pipeline, selected, model, now }: { pipeline: PrReviewPipeline; selected: string; model: (id: string | null) => string | null; now: number | null }) {
    const { first, decision, postFirst, lead, merge, prove, postDeep, check } = pipeline;
    const isDeep = hasDeepReview(pipeline);
    const modelBadge = (id: string | null) => (model(id) === null ? null : <Badge tone="neutral">{model(id)}</Badge>);
    let head: [IconKind, string, ReactNode?];
    let body: ReactNode;

    const owner = pipeline.specialists.flatMap((specialist) => specialist.runs.map((run) => ({ specialist, run }))).find(({ run, specialist }) => runNodeId(specialist.name, run.run) === selected);
    const specialist: PrReviewPipelineSpecialist | undefined = pipeline.specialists.find((entry) => specialistNodeId(entry) === selected);
    const single = owner ?? (specialist?.runs.length === 1 ? { specialist, run: specialist.runs[0] } : undefined);

    if (selected === 'first') {
        head = [first.state, 'First review', modelBadge(first.model)];
        body = (
            <>
                <KeyValues
                    pairs={[
                        first.startedAt !== null && ['Time', <Tnum key="t">{span(first.startedAt, first.finishedAt, first.state === 'running' ? now : null)}</Tnum>],
                        first.steps !== null && ['Steps', first.steps],
                        first.costUsd !== null && ['Cost', `$${first.costUsd.toFixed(2)}`],
                    ]}
                />
                <Muted>One agent reads the whole change and writes the first review. It runs on every pull request.</Muted>
            </>
        );
    } else if (selected === 'decision') {
        head = [decision.state, 'Deep review?', decision.result !== null && <Badge tone={decision.result === 'yes' ? 'info' : 'neutral'}>{DECISION_LABEL[decision.result]}</Badge>];
        body =
            decision.result === 'yes' ? (
                <>
                    <Text>A deep review runs because:</Text>
                    <Reasons reasons={decision.reasons} icon="done" />
                </>
            ) : decision.result === 'not_needed' ? (
                <>
                    <Text>The deep review is on for this repository, but nothing asked for it:</Text>
                    <Reasons reasons={decision.reasons} icon="skipped" />
                </>
            ) : decision.result !== null ? (
                <Text>{decision.reasons[0] ?? (decision.result === 'off' ? 'This repository has the deep review off.' : 'Yak could not plan a deep review, so the first review stands alone.')}</Text>
            ) : (
                <Muted>Yak decides after the first review whether a deep review follows.</Muted>
            );
    } else if (selected === 'post-first') {
        head = [postFirst.state, 'Post first review'];
        body =
            postFirst.state === 'done' ? (
                <>
                    <KeyValues pairs={[postFirst.at !== null && ['Posted at', clock(postFirst.at)], postFirst.event !== null && ['GitHub review', <EventBadge key="e" event={postFirst.event} />]]} />
                    <Muted>{isDeep ? 'Yak posts the first review right away and does not wait for the deep review.' : 'The first review is the only review on this pull request.'}</Muted>
                </>
            ) : (
                <Muted>Yak posts the first review as soon as it is written.</Muted>
            );
    } else if (single !== undefined) {
        const { specialist: owned, run } = single;
        head = [run.state, owned.runs.length > 1 ? `${owned.name}, run ${run.run} of ${owned.runs.length}` : owned.name, modelBadge(owned.model)];
        body = <RunBody run={run} now={now} />;
    } else if (specialist !== undefined) {
        head = [specialist.state, specialist.name, modelBadge(specialist.model)];
        body = <Text>{specialist.reason ?? 'Did not run.'}</Text>;
    } else if (selected === 'specialists') {
        head = [isDeep ? 'waiting' : 'skipped', 'Specialists'];
        body = <Text>{isDeep ? 'The lead agent picks and starts the specialists.' : decision.result === 'off' ? 'This repository has the deep review off.' : 'No deep review ran, so no specialist ran.'}</Text>;
    } else if (selected === 'lead') {
        head = [lead.state, 'Lead agent', modelBadge(lead.model)];
        body = !isDeep ? (
            <Text>The lead agent did not run.</Text>
        ) : lead.state === 'waiting' ? (
            <Text>
                {lead.held !== null
                    ? `Waits for the 5-hour limit of the ${lead.held.percent === null ? lead.held.account : `${lead.held.account} account (${lead.held.percent}%)`}. Starts after ${clock(lead.held.until)}.`
                    : 'The lead agent starts once the Claude account and a sandbox are free.'}
            </Text>
        ) : (
            <>
                <KeyValues
                    pairs={[
                        ['State', <StateBadge key="s" state={lead.state} />],
                        lead.startedAt !== null && ['Started', clock(lead.startedAt)],
                        lead.startedAt !== null && ['Elapsed', duration(lead.startedAt, lead.finishedAt, lead.state === 'running' ? now : null)],
                        ['Steps', <Tnum key="n">{lead.steps === null ? `limit ${lead.stepLimit}` : `${lead.steps} of ${lead.stepLimit}`}</Tnum>],
                        lead.costUsd !== null && ['Cost', `$${lead.costUsd.toFixed(2)}${lead.state === 'running' ? ' so far' : ''}`],
                    ]}
                />
                {lead.failure !== null && <Text>{lead.failure}</Text>}
            </>
        );
    } else if (selected === 'merge') {
        const reports = pipeline.specialists.flatMap((entry) => entry.runs).filter((run) => run.state === 'done').length;
        head = [merge.state, 'Merge'];
        body = !isDeep || merge.state === 'skipped' ? (
            <Text>Did not run.</Text>
        ) : merge.state === 'waiting' ? (
            <Text>The lead agent merges the reports once every specialist run has reported.</Text>
        ) : merge.state === 'running' ? (
            <Text>The lead agent is merging the reports.</Text>
        ) : (
            <KeyValues pairs={[['Reports', reports], merge.candidates !== null && ['Left to prove', merge.candidates]]} />
        );
    } else if (selected === 'prove' || selected.startsWith('candidate-')) {
        const highlighted = selected.startsWith('candidate-') ? Number(selected.slice(10)) : null;
        const refuted = prove.candidates.filter((candidate) => candidate.outcome === 'refuted').length;
        head = [prove.state, 'Prove', <span key="h" className="text-[12px] text-muted">one candidate at a time, in the sandbox</span>];
        body = !isDeep || (prove.state === 'skipped' && prove.candidates.length === 0) ? (
            <Text>Did not run.</Text>
        ) : prove.state === 'waiting' ? (
            <Text>Starts after the merge. The lead agent proves each candidate by running code in the sandbox, one at a time.</Text>
        ) : (
            <>
                <KeyValues pairs={[prove.total !== null && ['Candidates', prove.total], ['Proven', prove.done]]} />
                {prove.candidates.length > 0 ? <CandidateTable pipeline={pipeline} highlighted={highlighted} /> : <Muted>The lead agent has not listed the candidates yet.</Muted>}
                {prove.state === 'failed' && <Muted className="mt-2.5">The deep review stopped while proving. Nothing from the deep review was posted.</Muted>}
                {prove.state === 'done' && refuted > 0 && <Muted className="mt-2.5">Refuted candidates are left out of the review.</Muted>}
            </>
        );
    } else if (selected === 'post-deep') {
        head = [postDeep.state, 'Post deep review'];
        body =
            postDeep.state === 'done' ? (
                <KeyValues pairs={[postDeep.at !== null && ['Posted at', clock(postDeep.at)], postDeep.event !== null && ['GitHub review', <EventBadge key="e" event={postDeep.event} />]]} />
            ) : postDeep.state === 'waiting' ? (
                <Text>Yak posts a second GitHub review when proving ends.</Text>
            ) : postDeep.state === 'running' ? (
                <Text>Yak is posting the deep review.</Text>
            ) : lead.state === 'failed' ? (
                <Text>Skipped because the deep review did not finish. Nothing from the deep review was posted. The first review stands alone.</Text>
            ) : (
                <Text>Skipped: no deep review ran.</Text>
            );
    } else {
        head = [check.state, '"Yak review" check'];
        body =
            check.state === 'skipped' ? (
                <Text>Yak did not add a check to this commit.</Text>
            ) : (
                <>
                    <KeyValues
                        pairs={[
                            ['Conclusion', check.state === 'running' ? <Badge tone="info">In progress</Badge> : check.state === 'failed' ? <Badge tone="fail">Did not finish</Badge> : <Badge tone={check.conclusion === 'success' ? 'ok' : 'neutral'}>{conclusionLabel(check.conclusion)}</Badge>],
                            check.title !== null && ['Title', check.title],
                        ]}
                    />
                    <Muted>A GitHub check on the commit. It finishes when every review Yak runs on this commit has ended.</Muted>
                </>
            );
    }

    const [icon, title, extra] = head;

    return (
        <div className="px-4 pb-4 pt-3.5" data-testid="pipeline-detail">
            {/* Announces a newly selected node by its name only; the ticking times stay out of the live region. */}
            <span className="sr-only" aria-live="polite">
                {title}
            </span>
            <div className="mb-2.5 flex flex-wrap items-center gap-x-2 gap-y-1.5">
                <StatusIcon kind={icon} />
                <h3 className="text-[13px] font-semibold text-body">{title}</h3>
                {extra}
                <span className="ml-auto text-[11.5px] text-faint">Pick any box in the graph to see what Yak knows about it.</span>
            </div>
            <div className="max-w-full space-y-1.5 [&>p]:max-w-[760px]">{body}</div>
        </div>
    );
}

export function conclusionLabel(conclusion: string | null): string {
    if (conclusion === null) {
        return 'Done';
    }

    const words = conclusion.replace(/_/g, ' ');

    return words.charAt(0).toUpperCase() + words.slice(1);
}
