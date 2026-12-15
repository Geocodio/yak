import { Button } from '@geocodio/console-ui';
import { Check, Pencil, Plus } from 'lucide-react';
import { usePage } from '@inertiajs/react';
import { useState } from 'react';
import { DESKTOP_SESSION_NOTICE } from '@/lib/desktopSession';
import type { AutomationRow, AutomationsPageProps } from '@/types/automations';
import { isDraftIncomplete, writeToolsOf } from './automationText';
import { patchAutomation, switchAutomation } from './automationActions';
import { RunsOnChips } from './RunsOnChips';
import { whenText } from './schedule';
import { TriggerTile } from './TriggerTile';
import { WhoIsItFor } from './WhoIsItFor';

/** A proposed automation. Nothing runs until a person turns it on; the tools that change things are allowed one by one here. */
export function DraftCard({ row, page, onChange, onDiscard }: { row: AutomationRow; page: Pick<AutomationsPageProps, 'picker' | 'teamAccountIds' | 'connections'>; onChange: () => void; onDiscard: () => void }) {
    const { isDesktopSession } = usePage<{ isDesktopSession?: boolean }>().props;
    const isRefusedHere = isDesktopSession === true && row.trigger === 'call';
    const [allowed, setAllowed] = useState<string[]>(row.allowedWrites);
    const [isTurningOn, setIsTurningOn] = useState(false);
    // What was just picked, until the server has answered.
    const [switchingTo, setSwitchingTo] = useState<boolean | null>(null);
    const isPrivate = switchingTo ?? row.isPrivate;
    const writes = writeToolsOf(page.connections);
    const isIncomplete = isDraftIncomplete(row);
    const reads = row.check?.connectionName ? `Read ${row.check.connectionName}` : page.connections.length > 0 ? 'Read your connections' : null;

    return (
        <section aria-label={`New automation: ${row.name || 'untitled'}`} className="mt-5 overflow-hidden rounded-xl border border-hair-strong bg-panel shadow-card row-enter" data-testid="automation-draft">
            <div className="px-4 pb-4 pt-3.5">
                <div className="flex items-center gap-2.5">
                    <TriggerTile trigger={row.trigger} />
                    <h3 className="min-w-0 flex-1 truncate text-[15px] font-semibold text-body">{row.name || 'Untitled automation'}</h3>
                    <span className="shrink-0 rounded-full bg-panel-2 px-2.5 py-px text-[11.5px] font-medium text-muted">Not on yet</span>
                </div>
                {isIncomplete && (
                    <p className="mt-3 rounded-lg bg-warn-soft px-3 py-1.5 text-[12.5px] text-body" role="status">Yak could not read all of that. Press Change and fill in the rest.</p>
                )}
                <dl className="mt-3 grid gap-x-3 text-[13.5px] sm:grid-cols-[92px_minmax(0,1fr)] sm:gap-y-2.5 [&>dd]:max-sm:mb-2.5 [&>dt]:max-sm:text-[12.5px]">
                    <dt className="text-muted">When</dt>
                    <dd className="m-0 text-body wrap-anywhere">{whenText(row)}</dd>
                    <dt className="text-muted">Then</dt>
                    <dd className="m-0 whitespace-pre-line text-body wrap-anywhere">{row.prompt}</dd>
                    <dt className="text-muted">May do</dt>
                    <dd className="m-0 flex flex-wrap gap-1.5">
                        {reads !== null && <Chip label={reads} />}
                        {row.repository !== null && <Chip label="Open pull requests" />}
                        {writes.map((tool) => {
                            const isOn = allowed.includes(tool.name);

                            return (
                                <button
                                    key={tool.name}
                                    type="button"
                                    aria-pressed={isOn}
                                    onClick={() => setAllowed((now) => (isOn ? now.filter((name) => name !== tool.name) : [...now, tool.name]))}
                                    className="inline-flex h-7 cursor-pointer items-center gap-1.5 rounded-lg border border-hair bg-panel px-2 text-[12.5px] text-body transition-colors duration-150 hover:border-hair-strong aria-pressed:border-[var(--accent-edge)] aria-pressed:bg-[var(--accent-tint)] motion-reduce:transition-none"
                                    data-testid="draft-write-tool"
                                >
                                    {isOn ? <Check size={13} className="text-ok" aria-hidden="true" /> : <Plus size={13} className="text-faint" aria-hidden="true" />}
                                    {tool.label}
                                </button>
                            );
                        })}
                        {reads === null && row.repository === null && writes.length === 0 && <span className="text-muted">Only read what you give it</span>}
                    </dd>
                    <dt className="text-muted">Tell</dt>
                    <dd className="m-0 text-body wrap-anywhere">{isPrivate ? 'You' : row.tell.length > 0 ? row.tell.map((person) => person.name).join(', ') : 'Nobody yet'}</dd>
                </dl>
                <div className="mt-4 flex flex-wrap gap-2">
                    {isRefusedHere
                        ? <p className="self-center text-[12.5px] text-muted" data-testid="desktop-notice">{DESKTOP_SESSION_NOTICE}</p>
                        : <Button
                        variant="primary"
                        pending={isTurningOn}
                        pendingLabel="Turning on"
                        disabled={isIncomplete || switchingTo !== null}
                        onClick={() => {
                            setIsTurningOn(true);
                            switchAutomation(row.id, true, { revision: row.revision, allowedWrites: allowed }, () => setIsTurningOn(false));
                        }}
                        data-testid="draft-turn-on"
                    >
                        Turn on
                    </Button>}
                    <Button variant="secondary" icon={<Pencil size={14} aria-hidden="true" />} onClick={onChange} data-testid="draft-change">Change</Button>
                    <Button variant="tertiary" onClick={onDiscard} data-testid="draft-discard">Throw away</Button>
                </div>
            </div>
            <div className="flex flex-wrap items-center gap-x-3 gap-y-1.5 border-t border-hair px-4 py-2 text-[12.5px] text-muted" data-testid="draft-who">
                <span>Who is it for?</span>
                <WhoIsItFor
                    isPrivate={isPrivate}
                    canBeTeam={page.teamAccountIds[''] !== null}
                    canBePrivate={row.canMakePrivate}
                    disabled={switchingTo !== null || isTurningOn}
                    onChange={(next) => {
                        setSwitchingTo(next);
                        patchAutomation(row.id, { isPrivate: next }, () => setSwitchingTo(null));
                    }}
                />
            </div>
            <div className="border-t border-hair bg-panel-2/50 px-4 py-2 text-[12.5px] text-muted">
                <RunsOnChips row={row} picker={page.picker} />
            </div>
        </section>
    );
}

function Chip({ label }: { label: string }) {
    return (
        <span className="inline-flex h-7 items-center gap-1.5 rounded-lg border border-hair bg-panel-2/60 px-2 text-[12.5px] text-body">
            <Check size={13} className="text-ok" aria-hidden="true" />
            {label}
        </span>
    );
}
