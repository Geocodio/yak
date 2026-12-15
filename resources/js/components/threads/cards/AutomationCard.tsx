import { Button } from '@geocodio/console-ui';
import { Link } from '@inertiajs/react';
import { Check, Plus, Zap } from 'lucide-react';
import { useState } from 'react';
import { switchAutomation } from '@/components/automations/automationActions';
import { whenText } from '@/components/automations/schedule';
import { WhoIsItFor } from '@/components/automations/WhoIsItFor';
import type { AutomationCard as AutomationCardData } from '@/types/redesign';

/** An automation that this thread proposed. Nothing runs until a person turns it on here or on the Automations page; after that one line says that it is on. */
export function AutomationCard({ card }: { card: AutomationCardData }) {
    const [allowed, setAllowed] = useState<string[]>(() => ('writeTools' in card ? card.writeTools.filter((tool) => tool.isAllowed).map((tool) => tool.name) : []));
    const [isTurningOn, setIsTurningOn] = useState(false);
    const [isPrivate, setIsPrivate] = useState('isPrivate' in card ? card.isPrivate : true);

    if (card.isActive) {
        return (
            <p className="row-enter flex flex-wrap items-center gap-x-2 gap-y-0.5 text-[13px] text-muted" role="status" data-testid="thread-automation-on">
                <span className="inline-flex min-w-0 items-center gap-1.5"><Check size={14} className="shrink-0 text-ok" aria-hidden="true" /><span className="min-w-0 wrap-anywhere"><span className="font-medium text-body">{card.name}</span> is on.</span></span>
                <Link href={card.url} className="text-accent-text hover:underline">See it in Automations</Link>
            </p>
        );
    }

    // A call automation shows its secret address once, on the Automations page, so it is turned on there.
    const isCall = card.trigger === 'call';

    return (
        <section aria-label={`Proposed automation: ${card.name}`} className="rounded-card border border-hair bg-panel p-3.5 shadow-card" data-testid="thread-automation-card">
            <div className="flex items-start gap-2.5">
                <span className="grid size-[30px] shrink-0 place-items-center rounded-lg bg-panel-2 text-muted" aria-hidden="true"><Zap size={16} /></span>
                <div className="min-w-0 flex-1">
                    <h3 className="text-[14px] font-semibold text-body wrap-anywhere">{card.name}</h3>
                    <p className="text-[12.5px] text-muted wrap-anywhere">{whenText(card)}</p>
                </div>
                <span className="shrink-0 rounded-full bg-panel-2 px-2.5 py-px text-[11.5px] font-medium text-muted">Not on yet</span>
            </div>
            <p className="mt-2.5 line-clamp-4 whitespace-pre-line text-[13.5px] text-body wrap-anywhere">{card.what}</p>

            {!isCall && card.writeTools.length > 0 && (
                <fieldset className="m-0 mt-3 min-w-0 border-0 p-0">
                    <legend className="mb-1 text-[12.5px] font-semibold text-body">Pick what it may change without asking</legend>
                    <div className="flex flex-wrap gap-1.5">
                        {card.writeTools.map((tool) => {
                            const isAllowed = allowed.includes(tool.name);

                            return (
                                <button
                                    key={tool.name}
                                    type="button"
                                    aria-pressed={isAllowed}
                                    onClick={() => setAllowed((now) => (isAllowed ? now.filter((name) => name !== tool.name) : [...now, tool.name]))}
                                    className="inline-flex h-7 max-sm:h-9 max-w-full cursor-pointer items-center gap-1.5 rounded-lg border border-hair bg-panel px-2 text-[12.5px] text-body transition-colors duration-150 hover:border-hair-strong aria-pressed:border-[var(--accent-edge)] aria-pressed:bg-[var(--accent-tint)] motion-reduce:transition-none"
                                >
                                    {isAllowed ? <Check size={13} className="text-ok" aria-hidden="true" /> : <Plus size={13} className="text-faint" aria-hidden="true" />}
                                    <span className="truncate">{tool.label}</span>
                                </button>
                            );
                        })}
                    </div>
                    <p className="mt-1 text-[12px] text-muted">Everything else is read only.</p>
                </fieldset>
            )}

            {!isCall && card.isDraft && (
                <div className="mt-3" data-testid="thread-automation-who">
                    <p className="mb-1 text-[12.5px] font-semibold text-body">Who is it for?</p>
                    <div className="flex min-w-0 flex-wrap items-center gap-x-3 gap-y-1.5">
                        <WhoIsItFor isPrivate={isPrivate} onChange={setIsPrivate} canBeTeam={card.hasTeamAccount} disabled={isTurningOn} />
                    </div>
                    {card.tellsOthers.length > 0 && <p className="mt-1 text-[12.5px] text-muted">{isPrivate ? `Only you get its messages. Pick Team to tell ${card.tellsOthers.join(', ')} too.` : `It also tells ${card.tellsOthers.join(', ')}.`}</p>}
                </div>
            )}

            <div className="mt-3 flex flex-wrap items-center gap-2">
                {isCall ? (
                    <Link href={card.url} className="inline-flex h-8 items-center rounded-lg bg-accent px-3 text-[13px] font-medium text-accent-ink hover:brightness-[1.07]" data-testid="thread-automation-open">Turn it on in Automations</Link>
                ) : (
                    <Button
                        variant="primary"
                        pending={isTurningOn}
                        pendingLabel="Turning on"
                        onClick={() => {
                            setIsTurningOn(true);
                            switchAutomation(card.id, true, { revision: card.revision, allowedWrites: allowed, ...(card.isDraft ? { isPrivate } : {}) }, () => setIsTurningOn(false));
                        }}
                        data-testid="thread-automation-turn-on"
                    >
                        Turn on
                    </Button>
                )}
                <Link href={card.url} className="text-[13px] text-muted hover:text-body hover:underline">Change it first</Link>
            </div>
        </section>
    );
}
