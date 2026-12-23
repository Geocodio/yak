import { router } from '@inertiajs/react';
import { Button, Combobox } from '@geocodio/console-ui';
import { Check, TriangleAlert } from 'lucide-react';
import { useState, type ReactNode } from 'react';
import { cardDraftKey, useCardDraft } from '@/components/threads/cards/useCardDraft';
import type { ActionRun } from '@/types/async';
import type { EarlyWarningCandidate, EarlyWarningData, EarlyWarningError } from '@/types/coOwner';

function joinNames(items: string[]): string {
    return items.length < 2 ? items.join('') : `${items.slice(0, -1).join(', ')} and ${items[items.length - 1]}`;
}

function readError(value: unknown): EarlyWarningError | null {
    const candidate = Array.isArray(value) ? value[0] : value;
    return candidate !== null && typeof candidate === 'object' && 'reason' in candidate ? (candidate as EarlyWarningError) : null;
}

export type EarlyWarningRoutes = { tag: string; decline: string };

/** What the picker renders for the people the requester can tag: a combobox, or its loading and error states. */
export type RenderCandidates = (props: { disabled: boolean; onPick: (candidate: EarlyWarningCandidate) => void }) => ReactNode;

type NoticeProps = {
    /** Identifies the thread so the pick and its error survive the card being moved on screen. */
    draftThreadId?: string;
    warning: EarlyWarningData;
    routes: EarlyWarningRoutes;
    renderCandidates: RenderCandidates;
    /** `card` is the card above the thread composer; `notice` is the bubble the thread page shows after the request. */
    variant?: 'notice' | 'card';
    /** Set on the thread page, where the answer is saved in the background: the latest run of each answer. */
    runs?: { tag: ActionRun | null; decline: ActionRun | null };
};

/** The early warning, with the requester's co-owner picker. */
export function EarlyWarningNotice({ warning, routes, renderCandidates, variant = 'notice', draftThreadId, runs }: NoticeProps) {
    const areas = joinNames(warning.areas.map((area) => `${area.name} (${area.risk} risk)`));
    const isCard = variant === 'card';
    const content = (
        <>
            <p>
                {!isCard && <b>On it. </b>}Heads up: {warning.areas.length === 0
                    ? <>you can read {warning.repoName} on GitHub but not write to it, so any change will need a co-owner before I open a PR.</>
                    : <>this will likely touch <b>{areas}</b>, so it&apos;ll need a co-owner before I open a PR.</>} Want to tag someone now?
                Anyone with write access to {warning.repoName} can do it.
            </p>
            {warning.canPick && <Picker warning={warning} routes={routes} renderCandidates={renderCandidates} draftThreadId={draftThreadId} runs={runs} />}
            {warning.state === 'tagged' && warning.taggedName !== null && (
                <Outcome>
                    {warning.taggedName} will be asked if the change is held. This is a guess based on the request, so it may not be needed.
                </Outcome>
            )}
            {warning.state === 'declined' && <Outcome>Yak will ask {warning.fallbackName ?? 'a co-owner'} if the change is held.</Outcome>}
        </>
    );

    if (isCard) {
        return (
            <section className="rounded-card bg-warn-soft px-4 py-4 text-[13px] leading-relaxed" aria-labelledby="early-warning-title" data-testid="card-early-warning">
                <h2 id="early-warning-title" className="mb-1 text-[15px] font-semibold">This change may need a co-owner</h2>
                {content}
            </section>
        );
    }

    return (
        <div className="flex items-start gap-3" data-testid="early-warning">
            <img src="/mascot-avatar.png" alt="" className="mt-0.5 h-6 w-6 shrink-0 rounded-pill" />
            <div className="min-w-0 flex-1 text-[13px] leading-relaxed">{content}</div>
        </div>
    );
}

function Outcome({ children }: { children: ReactNode }) {
    return (
        <p className="mt-2 flex items-start gap-1.5 text-muted" data-testid="early-warning-outcome">
            <Check className="mt-0.5 size-3.5 shrink-0 text-ok" aria-hidden />
            <span>{children}</span>
        </p>
    );
}

function Picker({ warning, routes, renderCandidates, draftThreadId, runs }: { warning: EarlyWarningData; routes: EarlyWarningRoutes; renderCandidates: RenderCandidates; draftThreadId?: string; runs?: NoticeProps['runs'] }) {
    const draftKey = (field: string) => (draftThreadId === undefined ? undefined : cardDraftKey(draftThreadId, 'early_warning', field));
    const [picked, setPicked] = useCardDraft<EarlyWarningCandidate | null>(draftKey('picked'), null);
    const [clickedAction, setLastAction] = useCardDraft<'pick' | 'decline' | null>(draftKey('lastAction'), null);
    const [isSendingRequest, setIsSendingRequest] = useState(false);
    const [requestError, setError] = useCardDraft<EarlyWarningError | null>(draftKey('error'), null);
    const runPending = runs?.tag?.status === 'pending' || runs?.decline?.status === 'pending';
    const isSaving = isSendingRequest || runPending;
    const failedRun = [runs?.tag, runs?.decline].filter((run): run is ActionRun => run != null && run.status === 'failed').sort((first, second) => second.id - first.id)[0];
    // A background answer that failed shows the reason from its run, in the same box a refused request used.
    const error: EarlyWarningError | null = requestError ?? (failedRun === undefined || runPending ? null : { reason: 'job', message: failedRun.message ?? 'Yak could not save your answer.' });
    const lastAction = requestError === null && failedRun !== undefined ? (failedRun.kind === 'early-warning.tag' ? 'pick' : 'decline') : clickedAction;

    const send = (action: 'pick' | 'decline', url: string, data: Record<string, number>) => {
        setLastAction(action);
        setIsSendingRequest(true);
        router.post(url, data, {
            preserveScroll: true,
            onStart: () => setError(null),
            onError: (errors) => setError(readError(errors.earlyWarning)),
            onFinish: () => setIsSendingRequest(false),
        });
    };
    const save = (candidate: EarlyWarningCandidate) => {
        setPicked(candidate);
        send('pick', routes.tag, { user_id: candidate.id });
    };
    const skip = () => send('decline', routes.decline, {});

    return (
        <div className="mt-3 flex flex-col gap-2">
            <div className="flex flex-wrap items-center gap-2">
                {renderCandidates({ disabled: isSaving, onPick: save })}
                <Button variant="tertiary" pending={isSaving && (runPending ? runs?.decline?.status === 'pending' : lastAction === 'decline')} disabled={isSaving} onClick={skip} aria-describedby={error !== null ? 'early-warning-error' : undefined} data-testid="early-warning-decline">
                    {warning.fallbackName === null ? 'Ask later' : `Ask ${warning.fallbackName} later`}
                </Button>
            </div>
            {error !== null && !isSaving && lastAction !== null && (
                <div role="alert" id="early-warning-error" className="flex items-start gap-2 rounded-card bg-warn/10 p-3" data-testid="early-warning-error">
                    <TriangleAlert className="mt-0.5 size-4 shrink-0" aria-hidden />
                    <div className="flex flex-col gap-1">
                        {lastAction === 'pick' && picked !== null ? (
                            <>
                                <b>Could not save your pick.</b>
                                <span>{picked.name} was not added, and Yak will ask the default co-owner if the change is held. Try again.</span>
                            </>
                        ) : (
                            <>
                                <b>Could not save your answer.</b>
                                <span>{error.message}</span>
                            </>
                        )}
                        <div>
                            <Button variant="secondary" onClick={() => (lastAction === 'pick' && picked !== null ? save(picked) : skip())} data-testid="early-warning-retry">Try again</Button>
                        </div>
                    </div>
                </div>
            )}
            <p className="text-[12.5px] text-muted">
                Only people with write access to {warning.repoName} can be asked. If someone is missing, they need to link GitHub on their profile first.
            </p>
            <p className="text-[12px] text-faint">Showing people with write access only</p>
        </div>
    );
}

/** The people with write access, as a combobox. */
export function CandidateCombobox({ candidates, disabled, onPick }: { candidates: EarlyWarningCandidate[]; disabled: boolean; onPick: (candidate: EarlyWarningCandidate) => void }) {
    const [value, setValue] = useState<string | null>(null);

    return (
        <div className="w-64" data-testid="early-warning-picker">
            <Combobox
                options={candidates.map((candidate) => ({ value: String(candidate.id), label: `${candidate.name}, write access` }))}
                value={value}
                disabled={disabled}
                aria-label="Co-owner"
                placeholder="Pick a co-owner"
                onChange={(next) => {
                    setValue(next);
                    const candidate = candidates.find((item) => String(item.id) === next);
                    if (candidate !== undefined) {
                        onPick(candidate);
                    }
                }}
            />
        </div>
    );
}
