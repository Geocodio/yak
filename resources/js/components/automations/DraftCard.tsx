import { Button, Checkbox, cn } from '@geocodio/console-ui';
import { Link, usePage } from '@inertiajs/react';
import { ChevronRight } from 'lucide-react';
import { useEffect, useState } from 'react';
import { DESKTOP_SESSION_NOTICE } from '@/lib/desktopSession';
import type { AutomationCard } from '@/types/redesign';
import { dismissProposal, turnOnFromCard } from './automationActions';
import { evidenceRef, proposalRows, wantedWrites, type ProposalItem } from './proposalRows';
import { TriggerTile } from './TriggerTile';
import { WhoIsItFor } from './WhoIsItFor';
import { WritePicker } from './WritePicker';
import { Fold } from '@/components/Fold';

type Draft = Extract<AutomationCard, { revision: string }>;

function Item({ item }: { item: ProposalItem }) {
    return (
        <div className={cn('min-w-0', item.isAsk && '-mx-2 rounded-lg bg-warn-soft px-2 py-1')} data-testid={item.isAsk ? 'draft-ask' : undefined}>
            <p className="m-0 text-body wrap-anywhere whitespace-pre-line">
                {item.text}
                {item.tag !== null && <span className={cn('ml-2 inline-block rounded-full px-1.5 py-px align-[1px] text-[11px] font-medium', item.isAsk ? 'bg-panel text-body shadow-[inset_0_0_0_1px_var(--border-strong)]' : 'bg-panel-2 text-muted')}>{item.tag}{item.isAsk && ', needs your yes'}</span>}
            </p>
            {item.reason !== null && <p className="m-0 mt-0.5 text-[12.5px] leading-snug text-muted wrap-anywhere" data-testid="draft-reason">{item.reason}</p>}
            {item.preview !== null && <pre className="mt-1.5 max-h-[110px] overflow-hidden whitespace-pre-wrap rounded-md bg-panel-2 px-2.5 py-1.5 font-mono text-[12px] leading-snug text-muted">{item.preview}</pre>}
        </div>
    );
}

/**
 * The automation that a setup run proposed, as a card to check. Every field has the reason the run gave, the evidence it read sits
 * under a fold, and the tools it wants to change things with are unticked: only a person allows one. A draft from before the
 * reasons existed shows as it always did.
 */
export function DraftCard({ card, onAskForChanges, onFailedChange, onCallUrl }: { card: Draft; onAskForChanges: (() => void) | null; onFailedChange: (hasFailed: boolean) => void; onCallUrl: (url: string) => void }) {
    const { isDesktopSession } = usePage<{ isDesktopSession?: boolean }>().props;
    const proposal = card.proposal;
    const wanted = wantedWrites(proposal, card.writeTools);
    const [allowed, setAllowed] = useState<string[]>(() => card.writeTools.filter((tool) => tool.isAllowed).map((tool) => tool.name));
    const [isTurningOn, setIsTurningOn] = useState(false);
    const [isDismissing, setIsDismissing] = useState(false);
    const isBusy = isTurningOn || isDismissing;
    const [failure, setFailure] = useState<string | null>(null);
    const [dismissFailure, setDismissFailure] = useState<string | null>(null);
    const shownFailure = failure ?? dismissFailure;
    const [isPrivate, setIsPrivate] = useState(card.isPrivate);
    const [isEvidenceOpen, setIsEvidenceOpen] = useState(false);
    const evidence = proposal?.evidence?.value ?? [];
    const rows = proposalRows(card);
    // The secret address of a call automation would keep working after the Mac is removed.
    const isRefusedHere = isDesktopSession === true && card.trigger === 'call';

    const turnOn = () => {
        // Yak can draw the draft again without a tool that was ticked: only what the card shows is allowed.
        const shownWrites = (proposal === null ? card.writeTools : wanted).map((tool) => tool.name);
        setIsTurningOn(true);
        setFailure(null);
        setDismissFailure(null);
        turnOnFromCard(
            { id: card.id, hasProposal: proposal !== null },
            { revision: card.revision, allowedWrites: allowed.filter((name) => shownWrites.includes(name)), ...(proposal !== null || card.isDraft ? { isPrivate } : {}) },
            { onDone: () => setIsTurningOn(false), onFailed: setFailure, onCallUrl },
        );
    };

    const dismiss = () => {
        setIsDismissing(true);
        setFailure(null);
        setDismissFailure(null);
        dismissProposal(card.id, card.revision, { onDone: () => setIsDismissing(false), onFailed: setDismissFailure });
    };

    // The reason was about the draft before. One that arrives together with a new draft is set after this, so it stays.
    // The revision leaves out what the setup run proposed. Text, because every reload makes new objects of the same draft.
    const draftText = JSON.stringify([card.revision, proposal]);
    useEffect(() => {
        setFailure(null);
        setDismissFailure(null);
    }, [draftText]);

    const hasFailed = failure !== null;
    useEffect(() => onFailedChange(hasFailed), [hasFailed, onFailedChange]);

    return (
        <section aria-label={`Proposed automation: ${card.name}`} tabIndex={-1} className="row-enter outline-none overflow-hidden rounded-card border border-hair bg-panel shadow-card" data-testid="thread-automation-card">
            <div className="flex items-start gap-2.5 px-3.5 pt-3.5">
                <TriggerTile trigger={card.trigger} />
                <div className="min-w-0 flex-1">
                    <h3 className="text-[14px] font-semibold text-body wrap-anywhere">{card.name}</h3>
                    <p className="text-[12.5px] text-muted">{proposal === null ? 'Proposed in this thread' : 'Drawn from what Yak read, with its reasons'}</p>
                </div>
                <span className="shrink-0 rounded-full bg-panel-2 px-2.5 py-px text-[11.5px] font-medium text-muted">Not on yet</span>
            </div>

            <dl className="mx-0 mt-3 grid gap-x-3 px-3.5 text-[13.5px] sm:grid-cols-[76px_minmax(0,1fr)] sm:gap-y-2.5 [&>dd]:max-sm:mb-2.5 [&>dt]:max-sm:text-[12.5px]" data-testid="draft-rows">
                {rows.map((row) => (
                    <div key={row.key} className="contents" data-testid={`draft-row-${row.key}`}>
                        <dt className="text-muted">{row.label}</dt>
                        <dd className="m-0 grid min-w-0 gap-1.5">{row.items.map((item, index) => <Item key={`${row.key}-${index}`} item={item} />)}</dd>
                    </div>
                ))}
            </dl>

            {evidence.length > 0 && (
                <div className="mx-3.5 mt-3 border-t border-hair pt-2.5" data-testid="draft-evidence">
                    <button type="button" aria-expanded={isEvidenceOpen} aria-controls={`evidence-${card.id}`} onClick={() => setIsEvidenceOpen((open) => !open)} className="inline-flex cursor-pointer items-center gap-1.5 rounded-md text-[12.5px] font-medium text-muted hover:text-body focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-[var(--accent-edge)]">
                        <ChevronRight size={13} className={cn('transition-transform duration-150 motion-reduce:transition-none', isEvidenceOpen && 'rotate-90')} aria-hidden="true" />
                        What it read ({evidence.length})
                    </button>
                    <Fold isOpen={isEvidenceOpen}>
                        <ul id={`evidence-${card.id}`} className="mt-2 grid gap-1.5">
                            {evidence.map((entry, index) => (
                                <li key={`${entry.ref}-${index}`} className="min-w-0 text-[12.5px] leading-snug">
                                    <code className="font-mono text-[12px] text-body wrap-anywhere">{evidenceRef(entry.ref)}</code>
                                    {entry.line !== '' && <span className="text-muted"> {entry.line}</span>}
                                </li>
                            ))}
                        </ul>
                    </Fold>
                </div>
            )}

            {wanted.length > 0 && (
                <div className="mx-3.5 mt-3 border-t border-hair pt-2.5" data-testid="draft-wanted-writes">
                    <p className="mb-1.5 text-[12.5px] font-semibold text-body">It asks to change things</p>
                    <ul className="grid gap-2">
                        {wanted.map((tool) => (
                            <li key={tool.name} className="min-w-0">
                                <Checkbox
                                    label={`${tool.label} in ${tool.connection}`}
                                    checked={allowed.includes(tool.name)}
                                    disabled={isBusy}
                                    onCheckedChange={(isOn) => setAllowed((current) => (isOn ? [...current, tool.name] : current.filter((name) => name !== tool.name)))}
                                    className="text-[13px]"
                                />
                                {tool.reason !== null && <p className="m-0 ml-6 mt-0.5 text-[12.5px] leading-snug text-muted wrap-anywhere">{tool.reason}</p>}
                            </li>
                        ))}
                    </ul>
                    <p className="mt-1.5 text-[12px] text-faint">Nothing is allowed until you tick it. Reading is always allowed.</p>
                </div>
            )}

            {proposal === null && card.writeTools.length > 0 && (
                <div className="mx-3.5 mt-3 min-w-0">
                    <p className="mb-1 text-[12.5px] font-semibold text-body">What it may change without asking</p>
                    <WritePicker tools={card.writeTools} allowed={allowed} onChange={setAllowed} disabled={isBusy} />
                </div>
            )}

            {card.isDraft && (
                <div className="mx-3.5 mt-3" data-testid="thread-automation-who">
                    <p className="mb-1 text-[12.5px] font-semibold text-body">Who is it for?</p>
                    <div className="flex min-w-0 flex-wrap items-center gap-x-3 gap-y-1.5">
                        <WhoIsItFor isPrivate={isPrivate} onChange={setIsPrivate} canBeTeam={card.hasTeamAccount} disabled={isBusy} />
                    </div>
                    {card.tellsOthers.length > 0 && <p className="mt-1 text-[12.5px] text-muted">{isPrivate ? `Only you get its messages. Pick Team to tell ${card.tellsOthers.join(', ')} too.` : `It also tells ${card.tellsOthers.join(', ')}.`}</p>}
                </div>
            )}

            {shownFailure !== null && <p role="alert" className="mt-3.5 -mb-3.5 border-t border-hair bg-fail-soft px-3.5 py-2 text-[12.5px] text-fail" data-testid="thread-automation-error">{shownFailure}</p>}

            <div className="mt-3.5 flex flex-wrap items-center gap-2 border-t border-hair bg-panel-2/40 px-3.5 py-2.5">
                {isRefusedHere ? (
                    <p className="text-[12.5px] text-muted" data-testid="desktop-notice">{DESKTOP_SESSION_NOTICE}</p>
                ) : (
                    <Button variant="primary" pending={isTurningOn} pendingLabel="Turning on" disabled={isBusy} onClick={turnOn} data-testid="thread-automation-turn-on">Turn on</Button>
                )}
                {/* A draft has no page yet: it belongs to nobody until it is on. Yak draws it again when asked in the thread. */}
                {!card.isDraft && <Link href={card.url} className="text-[13px] text-muted hover:text-body hover:underline">Change it first</Link>}
                {card.isDraft && onAskForChanges !== null && <Button variant="tertiary" disabled={isBusy} onClick={onAskForChanges} data-testid="thread-automation-ask">Ask for changes</Button>}
                {card.isDraft && <Button variant="tertiary" className="ml-auto" pending={isDismissing} pendingLabel="Dismissing" disabled={isBusy} onClick={dismiss} data-testid="thread-automation-dismiss">Dismiss</Button>}
            </div>
        </section>
    );
}
