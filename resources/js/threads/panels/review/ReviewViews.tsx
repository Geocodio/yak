import { cn } from '@geocodio/console-ui';
import { ChevronRight, CircleCheck, Clock, ExternalLink, GitCompareArrows } from 'lucide-react';
import { useState, type ReactNode } from 'react';
import { RichTooltip, TipHint, TipTitle } from '@/components/RichTooltip';
import { SEVERITY_DOT, clockTime } from '@/components/threads/reviews/reviewWords';
import type { ReviewFindingDetail, ReviewTabItem, ReviewTabRound } from '@/types/reviews';
import { ChangeDiff } from './FindingParts';
import { Sentence, StatusMark } from './ReviewParts';
import { commitsBetween, readyChecks, roundSentence, statusOf, type ReviewView } from './reviewTab';

function dotOf(item: ReviewTabItem): string {
    return item.source === 'teammate' ? 'bg-info' : item.isQuestion ? 'border-[1.5px] border-info' : item.severity === null ? 'bg-faint' : SEVERITY_DOT[item.severity];
}

function ItemRow({ item, meta, onSelect, testId }: { item: ReviewTabItem; meta?: ReactNode; onSelect: (key: string) => void; testId: string }) {
    return (
        <button type="button" onClick={() => onSelect(item.key)} className="grid w-full cursor-pointer grid-cols-[16px_1fr] items-start gap-x-2 rounded-card p-2 text-left text-body hover:bg-panel-2" data-testid={testId}>
            <span className="grid h-[18px] place-items-center">
                <span aria-hidden className={cn('size-2 rounded-pill', dotOf(item))} />
            </span>
            <span className="min-w-0">
                <span className="block truncate text-[12.5px] leading-[18px]">
                    <Sentence text={item.sentence} />
                </span>
                <span className="block truncate text-[11.5px] text-muted">{meta ?? <span className="font-mono">{item.file === null ? item.key : `${item.file.split('/').pop()}${item.line === null ? '' : `:${item.line}`}`}</span>}</span>
            </span>
        </button>
    );
}

function Section({ title, count, children, testId }: { title: string; count?: number; children: ReactNode; testId: string }) {
    return (
        <section className="mt-5" data-testid={testId}>
            <h4 className="m-0 mb-1 flex items-center gap-2 text-[12.5px] font-semibold text-body">
                {title}
                {count !== undefined && <span className="tnum font-medium text-muted">{count}</span>}
            </h4>
            {children}
        </section>
    );
}

function roundTitle(round: ReviewTabRound): string {
    return round.kind === 'deep' ? 'Deep review' : `Round ${round.number} · ${round.number === 1 ? 'Fast review' : 'Follow-up'}`;
}

/** What one round did: when, at which commit, what it found, and its items. */
export function RoundView({ view, roundKey, back, onSelect }: { view: ReviewView; roundKey: string; back: ReactNode; onSelect: (select: string) => void }) {
    const rounds = view.tab.rounds;
    const index = rounds.findIndex((round) => round.key === roundKey);
    const round = rounds[index];

    if (round === undefined) {
        return null;
    }

    const items = view.tab.items.filter((item) => (round.kind === 'deep' ? item.foundIn.kind === 'deep' && item.foundIn.round === round.number : item.foundIn.kind === 'round' && item.foundIn.round === round.number));
    const before = rounds[index - 1];
    const canCompare = before !== undefined && round.kind === 'round' && commitsBetween(view.tab.commits, before, round).length > 0;

    return (
        <div className="flex-1 overflow-y-auto px-5 pt-4 pb-6" data-testid={`review-round-${round.key}`}>
            {back}
            <p className="m-0 text-[11.5px] font-semibold tracking-[0.04em] text-muted uppercase">What this round did</p>
            <h3 className="m-0 mt-1 mb-1 text-[15px] leading-[22px] font-semibold text-body">{roundTitle(round)}</h3>
            <p className="m-0 text-[12.5px] text-muted">{[clockTime(round.at), round.sha === null ? null : `at ${round.sha}`, round.verdict].filter(Boolean).join(' · ')}</p>
            <p className="m-0 mt-4 text-[13.5px] leading-5 text-body" data-testid="review-round-sentence">{roundSentence(round)}</p>
            {round.summary !== '' && <p className="m-0 mt-1 text-[12.5px] leading-[18px] text-muted">{round.summary}</p>}
            {items.length > 0 && (
                <Section title="Items in this round" count={items.length} testId="review-round-items">
                    {items.map((item) => <ItemRow key={item.key} item={item} onSelect={onSelect} testId={`review-round-item-${item.key}`} />)}
                </Section>
            )}
            <div className="mt-4 flex flex-wrap gap-2">
                {canCompare && (
                    <button type="button" onClick={() => onSelect(`compare:${before.key}:${round.key}`)} className="inline-flex h-8 cursor-pointer items-center gap-1.5 rounded-control border border-hair-strong bg-panel px-3 text-[12.5px] text-body hover:bg-panel-2" data-testid="review-round-compare">
                        <GitCompareArrows size={12} aria-hidden />
                        Compare with the round before
                    </button>
                )}
                {round.githubUrl !== null && (
                    <a href={round.githubUrl} target="_blank" rel="noreferrer" className="inline-flex h-8 items-center gap-1.5 rounded-control px-3 text-[12.5px] text-muted hover:bg-panel-2 hover:text-body" data-testid="review-round-github">
                        Review on GitHub
                        <ExternalLink size={12} aria-hidden />
                    </a>
                )}
            </div>
        </div>
    );
}

/** The pairs of rounds Compare can show: each round with commits pushed since the one before. */
export function comparePairs(view: ReviewView): { from: ReviewTabRound; to: ReviewTabRound }[] {
    return view.tab.rounds.flatMap((round, index) => {
        const before = view.tab.rounds[index - 1];

        return before !== undefined && round.kind === 'round' && commitsBetween(view.tab.commits, before, round).length > 0 ? [{ from: before, to: round }] : [];
    });
}

/** Each commit Yak pushed between two rounds, with the items it settled; then what the later round found new. */
export function CompareView({ view, from, to, back, findings, onSelect }: { view: ReviewView; from: string; to: string; back: ReactNode; findings: ReviewFindingDetail[] | null; onSelect: (select: string) => void }) {
    const pairs = comparePairs(view);
    const fromRound = view.tab.rounds.find((round) => round.key === from);
    const toRound = view.tab.rounds.find((round) => round.key === to);
    const [openSha, setOpenSha] = useState<string | null | undefined>(undefined);

    if (fromRound === undefined || toRound === undefined) {
        return null;
    }

    const commits = commitsBetween(view.tab.commits, fromRound, toRound);
    const itemOf = (key: string) => view.tab.items.find((item) => item.key === key);
    const resolved = commits.flatMap((commit) => commit.itemKeys).map(itemOf).filter((item): item is ReviewTabItem => item !== undefined);
    const fresh = view.tab.items.filter((item) => item.foundIn.kind === 'round' && item.foundIn.round === toRound.number && toRound.number > 1);
    const stillOpen = resolved.filter((item) => item.state !== 'confirmed').length;
    const settledWithoutCode = view.tab.items.filter((item) => ['left', 'withdrawn', 'decided', 'wont_fix'].includes(item.state));
    const shown = openSha === undefined ? (commits[0]?.sha ?? null) : openSha;

    return (
        <div className="flex-1 overflow-y-auto px-5 pt-4 pb-6" data-testid="review-compare">
            {back}
            <div className="flex flex-wrap items-center gap-2">
                <h3 className="m-0 text-[15px] leading-[22px] font-semibold text-body">What changed between rounds</h3>
                <span className="grow" />
                {pairs.length > 1 && (
                    <div className="inline-flex rounded-control border border-hair-strong p-0.5" role="group" aria-label="Rounds to compare" data-testid="review-compare-range">
                        {pairs.map((pair) => (
                            <button key={pair.to.key} type="button" aria-pressed={pair.to.key === to} onClick={() => onSelect(`compare:${pair.from.key}:${pair.to.key}`)} className={cn('h-6 cursor-pointer rounded-[5px] px-2 text-[12px]', pair.to.key === to ? 'bg-panel-2 font-medium text-body' : 'text-muted hover:text-body')}>
                                Round {pair.to.number - 1} → {pair.to.number}
                            </button>
                        ))}
                    </div>
                )}
            </div>
            <p className="m-0 mt-3 flex flex-wrap gap-x-4 gap-y-1 text-[12.5px] text-muted" data-testid="review-compare-summary">
                <span>
                    <b className="tnum font-semibold text-body">{resolved.length - stillOpen}</b> fixed and confirmed
                </span>
                <span>
                    <b className="tnum font-semibold text-body">{fresh.length}</b> new
                </span>
                <span>
                    <b className="tnum font-semibold text-body">{stillOpen}</b> still open
                </span>
                <span>
                    {commits.length} {commits.length === 1 ? 'commit' : 'commits'}
                </span>
            </p>
            <div className="mt-4 flex flex-col gap-2">
                {commits.map((commit) => {
                    const items = commit.itemKeys.map(itemOf).filter((item): item is ReviewTabItem => item !== undefined);
                    const isOpen = shown === commit.sha;

                    return (
                        <div key={commit.sha} className="overflow-hidden rounded-card border border-hair" data-testid={`review-compare-commit-${commit.sha}`}>
                            <div className={cn('flex h-10 items-center gap-2 pr-3 hover:bg-panel-2', isOpen && 'border-b border-hair')}>
                                <button type="button" aria-expanded={isOpen} onClick={() => setOpenSha(isOpen ? null : commit.sha)} className="flex h-full min-w-0 flex-1 cursor-pointer items-center gap-2 pl-3 text-left text-[13px] text-body">
                                    <ChevronRight size={12} aria-hidden className={cn('shrink-0 text-muted transition-transform motion-reduce:transition-none', isOpen && 'rotate-90')} />
                                    <span className="min-w-0 flex-1 truncate">{items[0]?.sentence === undefined ? 'Fix' : <Sentence text={items[0].sentence} />}</span>
                                </button>
                                <RichTooltip
                                    content={
                                        <>
                                            <TipTitle>
                                                <span className="font-mono">{commit.sha}</span>
                                            </TipTitle>
                                            Settles {items.length} {items.length === 1 ? 'item' : 'items'} · {clockTime(commit.at)}
                                            <TipHint>Opens the commit on GitHub</TipHint>
                                        </>
                                    }
                                >
                                    <a href={commit.url} target="_blank" rel="noreferrer" className="shrink-0 font-mono text-[11.5px] text-muted hover:text-body hover:underline">
                                        {commit.sha}
                                    </a>
                                </RichTooltip>
                            </div>
                            {isOpen && (
                                <div className="flex flex-col gap-2 p-3">
                                    <div className="flex flex-wrap items-center gap-1.5 text-[12px] text-muted">
                                        Resolves
                                        {items.map((item) => (
                                            <button key={item.key} type="button" onClick={() => onSelect(item.key)} className="inline-flex max-w-full cursor-pointer items-center gap-1.5 rounded-pill border border-hair px-2 py-0.5 text-body hover:bg-panel-2" data-testid={`review-compare-resolves-${item.key}`}>
                                                <span aria-hidden className={cn('size-2 shrink-0 rounded-pill', dotOf(item))} />
                                                <span className="truncate">
                                                    <Sentence text={item.sentence.length > 56 ? `${item.sentence.slice(0, 54)}…` : item.sentence} />
                                                </span>
                                            </button>
                                        ))}
                                    </div>
                                    {items.map((item) => {
                                        const change = findings?.find((finding) => finding.id === item.findingId)?.change ?? null;

                                        return change === null ? null : <ChangeDiff key={item.key} change={change} />;
                                    })}
                                </div>
                            )}
                        </div>
                    );
                })}
            </div>
            <Section title={`New in round ${toRound.number}`} count={fresh.length} testId="review-compare-new">
                {fresh.length === 0 ? (
                    <p className="m-0 flex items-center gap-2 text-[12.5px] text-muted">
                        <CircleCheck size={12} aria-hidden className="text-ok" />
                        Nothing new.
                    </p>
                ) : (
                    fresh.map((item) => <ItemRow key={item.key} item={item} onSelect={onSelect} testId={`review-compare-new-${item.key}`} />)
                )}
            </Section>
            {settledWithoutCode.length > 0 && (
                <Section title="Settled without code" count={settledWithoutCode.length} testId="review-compare-settled">
                    {settledWithoutCode.map((item) => <ItemRow key={item.key} item={item} onSelect={onSelect} meta={statusOf(item).words} testId={`review-compare-settled-${item.key}`} />)}
                </Section>
            )}
        </div>
    );
}

/** The ready-to-merge list: the LGTM card and four lines, each settled or waiting. */
export function ReadyView({ view, back, onSelect }: { view: ReviewView; back: ReactNode; onSelect: (select: string) => void }) {
    const checks = readyChecks(view);
    const latest = [...view.tab.rounds].reverse().find((round) => round.kind === 'round');
    const pairs = comparePairs(view);
    const number = view.review.pullRequest.number;

    return (
        <div className="flex-1 overflow-y-auto px-5 pt-4 pb-6" data-testid="review-ready">
            {back}
            <div className="relative mt-10 flex min-h-14 items-center gap-3 rounded-card border border-hair bg-panel py-3 pr-3 pl-[104px]" data-testid="review-ready-lgtm">
                <img src="/mascot-lgtm.webp" alt="" width={70} height={91} className="lgtm-mascot pointer-events-none absolute -top-10 left-4 h-[91px] w-auto select-none" draggable={false} />
                <div className="min-w-0 flex-1">
                    <p className="m-0 text-[13.5px]">
                        <strong className="font-semibold text-body">Yak reviewed #{number}</strong>
                        <span className="font-semibold text-ok"> · {view.review.verdict ?? 'Looks good'}</span>
                    </p>
                    {latest !== undefined && <p className="tnum m-0 mt-0.5 text-[12.5px] text-muted">{[`Round ${latest.number}`, latest.sha].filter(Boolean).join(' · ')}</p>}
                </div>
                <span aria-hidden className="lgtm-stamp">
                    <span className="lgtm-stamp-ring">Yak</span>
                    <span className="lgtm-stamp-word">LGTM</span>
                    <span className="lgtm-stamp-ring">#{number}</span>
                </span>
            </div>
            <ul className="m-0 mt-6 flex list-none flex-col p-0" data-testid="review-ready-checklist">
                {checks.map((check) => (
                    <li key={check.key} className="flex items-center gap-2 border-b border-hair py-2 text-[13px] last:border-b-0" data-testid={`review-ready-check-${check.key}`} data-done={check.isDone}>
                        {check.isDone ? <StatusMark mark="check" /> : <Clock size={12} aria-hidden className="mx-0.5 text-muted" />}
                        <span className="text-body">{check.text}</span>
                        <span className="tnum ml-auto text-[12px] text-muted">{check.aux}</span>
                    </li>
                ))}
            </ul>
            {pairs.length > 0 && (
                <button type="button" onClick={() => onSelect(`compare:${pairs[0].from.key}:${pairs[0].to.key}`)} className="mt-4 inline-flex h-8 cursor-pointer items-center gap-1.5 rounded-control border border-hair-strong bg-panel px-3 text-[12.5px] text-body hover:bg-panel-2" data-testid="review-ready-see-changes">
                    <GitCompareArrows size={12} aria-hidden />
                    See every fix
                </button>
            )}
        </div>
    );
}
