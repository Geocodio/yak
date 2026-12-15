import { Button, Toggle } from '@geocodio/console-ui';
import { Link } from '@inertiajs/react';
import { Check, ChevronDown, History } from 'lucide-react';
import { useId, useState } from 'react';
import { CHIP_TAG, CHIP_TRIGGER } from '@/components/threads/start/chipStyles';
import type { BuiltInAutomationRow } from '@/types/automations';
import { AutomationLine } from './AutomationLine';
import { updateBuiltIn } from './automationActions';
import { worksIn } from './automationText';
import { BuiltInRepositoriesDialog } from './BuiltInRepositoriesDialog';
import { FoundCard } from './FoundCard';
import { SentryDefaults } from './SentryDefaults';

/** A job that Yak starts by itself. Its prompt and its start are fixed; an admin switches it and picks its repositories. */
export function BuiltInItem({ row, onHistory }: { row: BuiltInAutomationRow; onHistory: () => void }) {
    const [isOpen, setIsOpen] = useState(false);
    const [isPicking, setIsPicking] = useState(false);
    // What the switch was just set to, until the server has answered.
    const [switchingTo, setSwitchingTo] = useState<boolean | null>(null);
    const bodyId = useId();
    const isOn = switchingTo ?? row.isActive;
    const isConnected = row.setUpUrl === null;
    const found = row.lastResult;
    const status = !isConnected ? 'Not connected' : !row.isActive ? 'Off' : found === null ? 'No PR yet' : (found.headline ?? 'Opened a PR');
    const scope = worksIn(row.repositories);

    return (
        <div data-testid="built-in-row" data-automation={row.id}>
            <AutomationLine
                name={row.name}
                trigger={row.trigger}
                triggerText={row.triggerText}
                runs={row.runs}
                status={status}
                foundAt={isConnected && row.isActive && found !== null ? found.at : null}
                bodyId={bodyId}
                isOpen={isOpen}
                onToggleOpen={() => setIsOpen((open) => !open)}
            >
                {row.setUpUrl !== null ? (
                    // As wide as a switch, so the strips of all rows line up.
                    <span className="flex w-8 shrink-0 justify-end whitespace-nowrap">
                        <Link href={row.setUpUrl} className="text-[12.5px] text-accent-text hover:underline" aria-label={`Set up ${row.name} on the Channels page`}>Set up</Link>
                    </span>
                ) : (
                    <Toggle
                        checked={isOn}
                        label={`${row.name} is ${isOn ? 'on' : 'off'}`}
                        disabled={!row.canEdit || switchingTo !== null}
                        title={row.canEdit ? undefined : 'Only an admin can switch this'}
                        onCheckedChange={(on) => {
                            setSwitchingTo(on);
                            updateBuiltIn(row.id, { on }, { onFinish: () => setSwitchingTo(null) });
                        }}
                        data-testid="built-in-switch"
                    />
                )}
            </AutomationLine>

            {isOpen && (
                <div id={bodyId}>
                    <div className="grid gap-x-6 gap-y-4 px-3.5 pb-4 pt-2 text-[13.5px] @3xl:grid-cols-[minmax(0,1fr)_minmax(0,1.15fr)] @3xl:pl-[58px]">
                        <div className="min-w-0">
                            <h3 className="mb-0.5 text-[12.5px] font-semibold text-body">What it does</h3>
                            <p className="text-body">{row.description}</p>
                            <h3 className="mb-0.5 mt-3 text-[12.5px] font-semibold text-body">Without asking you, it may</h3>
                            <ul className="my-1 grid gap-1">
                                {row.may.map((line) => (
                                    <li key={line} className="flex items-start gap-2">
                                        <Check size={14} className="mt-[3px] shrink-0 text-ok" aria-hidden="true" />
                                        <span>{line}</span>
                                    </li>
                                ))}
                            </ul>
                            <p className="mt-2 text-[12.5px] text-muted">It runs on the shared Yak account. Turning it off stops new work only.</p>
                        </div>
                        {found !== null && <FoundCard found={found} />}
                    </div>
                    {row.sentryPolicy !== null && row.sentryAlertSummary !== null && <SentryDefaults row={row} policy={row.sentryPolicy} summary={row.sentryAlertSummary} />}
                    <div className="flex flex-wrap items-center gap-x-2 gap-y-2.5 border-t border-hair bg-panel-2/50 px-3.5 py-2 text-[12.5px] text-muted @3xl:pl-[58px]">
                        <span>Works in</span>
                        <button
                            type="button"
                            className={CHIP_TRIGGER}
                            disabled={!row.canEdit || row.repositories.length === 0}
                            title={row.canEdit ? undefined : 'Only an admin can change this'}
                            onClick={() => setIsPicking(true)}
                            data-testid="built-in-repositories"
                        >
                            <span className="pl-1.5">{scope.label}</span>
                            {scope.tag !== null && <span className={CHIP_TAG}>{scope.tag}</span>}
                            <ChevronDown size={13} className="shrink-0 text-faint" aria-hidden="true" />
                        </button>
                        <Button variant="secondary" className="ml-auto" icon={<History size={14} aria-hidden="true" />} onClick={onHistory} data-testid="built-in-history">All runs</Button>
                    </div>
                </div>
            )}
            {isPicking && <BuiltInRepositoriesDialog row={row} onClose={() => setIsPicking(false)} />}
        </div>
    );
}
