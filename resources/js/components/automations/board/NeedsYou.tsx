import { Button } from '@geocodio/console-ui';
import { Link, router } from '@inertiajs/react';
import { CircleHelp, GitPullRequest, Lightbulb } from 'lucide-react';
import { useState } from 'react';
import { formatAgo } from '@/lib/format';
import { skip as skipDraft, start as startDraft } from '@/routes/automations/drafts';
import { accept as acceptSuggestion, dismiss as dismissSuggestion } from '@/routes/automations/suggestions';
import { show as showThread } from '@/routes/threads';
import type { AutomationBoardProps, BoardDraft, BoardSuggestion } from '@/types/automationBoard';
import { type NeedsYou } from './boardModel.ts';
import { suggestionLine } from './cardEdit.ts';
import { Chip } from './parts';
import { runHeadline } from './runs.ts';

type Props = { automation: AutomationBoardProps['automation']; needs: NeedsYou; runs: AutomationBoardProps['runs'] };

/** What waits for a person: a question to answer, drafts to start or skip, and suggestions to accept or dismiss. */
export function NeedsYouStrip({ automation, needs, runs }: Props) {
    if (needs.total === 0) {
        return null;
    }

    return (
        <section id="needs-you" aria-labelledby="needs-you-heading" className="ab-rise scroll-mt-16 border-b border-hair bg-accent-soft/40 px-4 py-3" data-testid="needs-you">
            <h2 id="needs-you-heading" className="mb-2 flex items-baseline gap-2 text-[13px] font-semibold">
                Needs you
                <span className="font-normal text-faint" data-testid="needs-you-summary">{needs.summary}</span>
            </h2>
            <div className="divide-y divide-hair">
                {needs.questions.map((run) => (
                    <div key={run.id} className="flex flex-wrap items-center gap-x-3 gap-y-2 py-2.5 first:pt-0 last:pb-0" data-testid="need-question">
                        <CircleHelp size={15} aria-hidden className="shrink-0 text-accent-text" />
                        <div className="min-w-0 flex-1 basis-64">
                            <div className="text-[13px] font-semibold">It asked you something</div>
                            <div className="text-[12.5px] text-muted">{runHeadline(run)} <span className="text-faint">Waiting since {formatAgo(run.at)}.</span></div>
                        </div>
                        {run.threadId !== null && <Link href={showThread.url(run.threadId)} className="inline-flex h-8 items-center rounded-control bg-accent px-3 text-[13px] font-medium text-accent-ink hover:opacity-90">Answer</Link>}
                    </div>
                ))}
                {needs.drafts.map((draft) => <DraftNeed key={draft.id} automationId={automation.id} draft={draft} canAct={automation.canEdit} />)}
                {needs.suggestions.map((suggestion) => <SuggestionNeed key={suggestion.id} automationId={automation.id} suggestion={suggestion} canAct={automation.canEdit} runs={runs} />)}
            </div>
        </section>
    );
}

/** Start and Skip, both one click; Skip first asks, once, for a reason that goes into memory. */
function DraftNeed({ automationId, draft, canAct }: { automationId: string; draft: BoardDraft; canAct: boolean }) {
    const [isAsking, setIsAsking] = useState(false);
    const [reason, setReason] = useState('');
    const [pending, setPending] = useState<'start' | 'skip' | null>(null);
    const done = { preserveScroll: true, onFinish: () => setPending(null) };

    return (
        <div className="py-2.5 first:pt-0 last:pb-0" data-testid="need-draft">
            <div className="flex flex-wrap items-center gap-x-3 gap-y-2">
                <GitPullRequest size={15} aria-hidden className="shrink-0 text-accent-text" />
                <div className="min-w-0 flex-1 basis-64">
                    <div className="flex flex-wrap items-center gap-2 text-[13px] font-semibold"><Chip tone="brand">{draft.kind === 'research' ? 'Draft research' : 'Draft fix'}</Chip>{draft.title}</div>
                    {draft.why !== null && <div className="mt-0.5 text-[12.5px] text-muted">{draft.why}</div>}
                    <div className="text-[11.5px] text-faint">Waits until {new Date(draft.expiresAt).toLocaleDateString('en-US', { month: 'short', day: 'numeric' })}, then it is dropped.</div>
                </div>
                {canAct && (
                    <span className="flex gap-1.5">
                        <Button variant="primary" pending={pending === 'start'} disabled={pending !== null} onClick={() => { setPending('start'); router.post(startDraft.url({ automation: automationId, draft: draft.id }), {}, done); }} data-testid="draft-start">Start</Button>
                        <Button variant="tertiary" disabled={pending !== null} aria-expanded={isAsking} onClick={() => setIsAsking((open) => !open)} data-testid="draft-skip">Skip</Button>
                    </span>
                )}
            </div>
            <div className="ab-disclosure" data-open={isAsking} inert={!isAsking}>
                <div>
                    <form className="flex flex-wrap items-center gap-2 pb-0.5 pl-[27px] pt-2.5" onSubmit={(event) => { event.preventDefault(); setPending('skip'); router.post(skipDraft.url({ automation: automationId, draft: draft.id }), reason.trim() === '' ? {} : { reason: reason.trim() }, done); }}>
                        <input aria-label="Why skip it? It goes into memory." placeholder="Why? (optional)" value={reason} maxLength={300} onChange={(event) => setReason(event.target.value)} className="h-8 min-w-0 flex-1 basis-56 rounded-control border border-hair-strong bg-panel px-2.5 text-[13px] focus:border-accent focus:outline-none focus:ring-3 focus:ring-accent-soft" />
                        <Button type="submit" pending={pending === 'skip'}>Skip it</Button>
                        <p className="basis-full text-[12px] text-muted">The reason goes into memory, so it does not suggest the same again.</p>
                    </form>
                </div>
            </div>
        </div>
    );
}

function SuggestionNeed({ automationId, suggestion, canAct, runs }: { automationId: string; suggestion: BoardSuggestion; canAct: boolean; runs: AutomationBoardProps['runs'] }) {
    const [isAsking, setIsAsking] = useState(false);
    const [reason, setReason] = useState('');
    const [pending, setPending] = useState<'accept' | 'dismiss' | null>(null);
    const done = { preserveScroll: true, onFinish: () => setPending(null) };
    const run = runs.find((one) => one.id === suggestion.runId);

    return (
        <div className="py-2.5 first:pt-0 last:pb-0" data-testid="need-suggestion">
            <div className="flex flex-wrap items-center gap-x-3 gap-y-2">
                <Lightbulb size={15} aria-hidden className="shrink-0 text-accent-text" />
                <div className="min-w-0 flex-1 basis-64">
                    <div className="flex flex-wrap items-center gap-2 text-[13px] font-semibold"><Chip tone="ok">Suggestion</Chip>{suggestionLine(suggestion.setting, suggestion.from, suggestion.to)}</div>
                    <div className="mt-0.5 text-[12.5px] text-muted">{suggestion.why}</div>
                    {suggestion.evidence !== null && <div className="text-[11.5px] text-faint">{suggestion.evidence}</div>}
                    {run !== undefined && <div className="text-[11.5px] text-faint">Suggested by the run of {new Date(run.at).toLocaleDateString('en-US', { month: 'short', day: 'numeric' })}. Accepting it saves a new version in your name.</div>}
                </div>
                {canAct && (
                    <span className="flex gap-1.5">
                        <Button variant="primary" pending={pending === 'accept'} disabled={pending !== null} onClick={() => { setPending('accept'); router.post(acceptSuggestion.url({ automation: automationId, suggestion: suggestion.id }), {}, done); }} data-testid="suggestion-accept">Accept</Button>
                        <Button variant="tertiary" disabled={pending !== null} aria-expanded={isAsking} onClick={() => setIsAsking((open) => !open)} data-testid="suggestion-dismiss">Dismiss</Button>
                    </span>
                )}
            </div>
            <div className="ab-disclosure" data-open={isAsking} inert={!isAsking}>
                <div>
                    <form className="flex flex-wrap items-center gap-2 pb-0.5 pl-[27px] pt-2.5" onSubmit={(event) => { event.preventDefault(); setPending('dismiss'); router.post(dismissSuggestion.url({ automation: automationId, suggestion: suggestion.id }), reason.trim() === '' ? {} : { reason: reason.trim() }, done); }}>
                        <input aria-label="Why dismiss it? It goes into memory." placeholder="Why? (optional)" value={reason} maxLength={300} onChange={(event) => setReason(event.target.value)} className="h-8 min-w-0 flex-1 basis-56 rounded-control border border-hair-strong bg-panel px-2.5 text-[13px] focus:border-accent focus:outline-none focus:ring-3 focus:ring-accent-soft" />
                        <Button type="submit" pending={pending === 'dismiss'}>Dismiss it</Button>
                        <p className="basis-full text-[12px] text-muted">It does not come back for 30 days. The reason goes into memory.</p>
                    </form>
                </div>
            </div>
        </div>
    );
}
