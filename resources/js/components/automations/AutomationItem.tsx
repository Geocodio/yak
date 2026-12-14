import { Button, Toggle, cn } from '@geocodio/console-ui';
import { Check, ChevronRight, History, Lock, Pencil, Play, TriangleAlert, X } from 'lucide-react';
import { useId, useState } from 'react';
import { Link, usePage } from '@inertiajs/react';
import { AccountMark } from '@/components/accounts/AccountMark';
import { DESKTOP_SESSION_NOTICE } from '@/lib/desktopSession';
import { formatAgo } from '@/lib/format';
import { show } from '@/routes/threads';
import type { AutomationRow, AutomationsPageProps } from '@/types/automations';
import { accountLine, limitLine, mayLines, pausedLine } from './automationText';
import { switchAutomation, tryNow } from './automationActions';
import { ReadingsChart } from './ReadingsChart';
import { RunStrip } from './RunStrip';
import { RunsOnChips } from './RunsOnChips';
import { TriggerTile } from './TriggerTile';

type Props = {
    row: AutomationRow;
    page: Pick<AutomationsPageProps, 'picker' | 'connections'>;
    onChange: () => void;
    onHistory: () => void;
};

/** One automation: the line you scan, and below it what it does, what it may do, and the buttons. */
export function AutomationItem({ row, page, onChange, onHistory }: Props) {
    const { isDesktopSession } = usePage<{ isDesktopSession?: boolean }>().props;
    const [isOpen, setIsOpen] = useState(false);
    // What the switch was just set to, until the server has answered.
    const [switchingTo, setSwitchingTo] = useState<boolean | null>(null);
    const isOn = switchingTo ?? row.isActive;
    const [isTrying, setIsTrying] = useState(false);
    const bodyId = useId();
    // Turning on a call automation hands out a secret address that outlives the Mac, so a Mac session cannot do it.
    const isRefusedHere = isDesktopSession === true && row.canEdit && row.trigger === 'call' && !row.isActive;
    const may = mayLines(row, page.connections);
    const paused = pausedLine(row.pausedReason);
    const found = row.lastResult;
    const { account, isPrivate } = row.runsOn;
    const status = paused !== null ? 'Paused' : !row.isActive ? 'Off' : found === null ? 'Nothing found yet' : (found.headline ?? 'Found something');

    return (
        <div className="group/row" data-testid="automation-row" data-automation={row.id}>
            <div className="flex items-center gap-3 px-3.5 py-2.5 hover:bg-panel-2/55 sm:gap-3.5">
                <button
                    type="button"
                    onClick={() => setIsOpen((open) => !open)}
                    aria-expanded={isOpen}
                    aria-controls={bodyId}
                    className="grid min-w-0 flex-1 cursor-pointer grid-cols-[30px_minmax(0,1fr)] items-center gap-x-3 rounded-lg text-left @3xl:grid-cols-[30px_minmax(0,1fr)_144px_190px] @3xl:gap-x-3.5"
                >
                    <TriggerTile trigger={row.trigger} />
                    <span className="min-w-0">
                        <span className="flex items-center gap-1.5 text-[13.5px] font-medium text-body">
                            <span className="truncate">{row.name || 'Untitled automation'}</span>
                            {isPrivate && <Lock size={12} className="shrink-0 text-faint" aria-label="Its threads are private" />}
                        </span>
                        <span className="flex min-w-0 items-center gap-2 text-[12.5px] text-muted">
                            <span className="truncate @max-lg:line-clamp-2 @max-lg:whitespace-normal" title={row.triggerText}>{row.triggerText}</span>
                            {account !== null && (
                                <span className="inline-flex shrink-0 items-center gap-1 @max-lg:hidden">
                                    <AccountMark appearance={account} size={16} />
                                    {account.name}
                                </span>
                            )}
                        </span>
                    </span>
                    <RunStrip runs={row.runs} className="@max-3xl:hidden" />
                    <span className="min-w-0 text-[12.5px] @max-3xl:hidden">
                        <span className={cn('block truncate', row.isActive && found !== null ? 'text-body' : 'text-muted')} title={status}>{status}</span>
                        {row.isActive && found !== null && <span className="block truncate text-faint">{formatAgo(found.at)}</span>}
                    </span>
                </button>
                {!isRefusedHere && <Toggle
                    checked={isOn}
                    label={`${row.name || 'Automation'} is ${isOn ? 'on' : 'off'}`}
                    disabled={!row.canEdit || switchingTo !== null}
                    title={row.canEdit ? undefined : `Only ${row.createdBy ?? 'the person who set it up'} or an admin can switch this`}
                    onCheckedChange={(on) => {
                        setSwitchingTo(on);
                        switchAutomation(row.id, on, { revision: row.revision, allowedWrites: row.allowedWrites }, () => setSwitchingTo(null));
                    }}
                    data-testid="automation-switch"
                />}
                <button
                    type="button"
                    tabIndex={-1}
                    aria-hidden="true"
                    onClick={() => setIsOpen((open) => !open)}
                    className="grid size-6 shrink-0 cursor-pointer place-items-center text-faint"
                >
                    <ChevronRight size={14} className={cn('transition-transform duration-150 motion-reduce:transition-none', isOpen && 'rotate-90')} />
                </button>
            </div>

            {isRefusedHere && <p className="mx-3.5 mb-2.5 text-[12.5px] text-muted" data-testid="desktop-notice">{DESKTOP_SESSION_NOTICE}</p>}

            {paused !== null && (
                <p className="mx-3.5 mb-2.5 flex items-start gap-2 rounded-lg bg-warn-soft px-3 py-1.5 text-[12.5px] text-body" role="status" data-testid="automation-paused">
                    <TriangleAlert size={14} className="mt-[2.5px] shrink-0 text-warn" aria-hidden="true" />
                    {paused}
                </p>
            )}

            {isOpen && (
                <div id={bodyId} className="grid gap-x-6 gap-y-4 px-3.5 pb-4 text-[13.5px] @3xl:grid-cols-[minmax(0,1fr)_minmax(0,1.15fr)] @3xl:pl-[58px]">
                    <div className="min-w-0">
                        <h4 className="mb-0.5 text-[12.5px] font-semibold text-body">What it does</h4>
                        <p className="whitespace-pre-line text-body wrap-anywhere">{row.prompt}</p>
                        <h4 className="mb-0.5 mt-3 text-[12.5px] font-semibold text-body">Without asking you, it may</h4>
                        <ul className="my-1 grid gap-1">
                            {may.allowed.map((line) => (
                                <li key={line} className="flex items-start gap-2">
                                    <Check size={14} className="mt-[3px] shrink-0 text-ok" aria-hidden="true" />
                                    <span className="wrap-anywhere">{line}</span>
                                </li>
                            ))}
                            {may.asksFirst.map((line) => (
                                <li key={line} className="flex items-start gap-2 text-faint">
                                    <X size={14} className="mt-[3px] shrink-0" aria-hidden="true" />
                                    <span className="wrap-anywhere">{line}: asks first</span>
                                </li>
                            ))}
                            {may.allowed.length === 0 && may.asksFirst.length === 0 && <li className="text-muted">It only reads what you give it.</li>}
                        </ul>
                        <p className="mt-2 text-[12.5px] text-muted">
                            {accountLine(row)} {limitLine(row.dailyLimit)}
                            {row.createdBy !== null && <> Set up by {row.createdBy}.</>}
                        </p>
                    </div>
                    {found !== null && (
                        <div className="min-w-0 self-start rounded-xl border border-hair-strong bg-panel p-3.5" data-testid="automation-found">
                            <h4 className="text-[13.5px] font-semibold text-body wrap-anywhere">{found.headline ?? 'It found something'}</h4>
                            <p className="mt-0.5 text-[12.5px] text-muted">{formatAgo(found.at)}</p>
                            {row.check !== null && row.readings.length > 1 && <ReadingsChart readings={row.readings} rule={row.check.rule} />}
                            {found.threadId !== null && (
                                <Link href={show.url(found.threadId)} className="mt-3 inline-flex h-8 items-center rounded-lg bg-accent px-3 text-[13px] font-medium text-accent-ink hover:brightness-[1.07]">
                                    Open the thread
                                </Link>
                            )}
                        </div>
                    )}
                </div>
            )}

            {isOpen && (
                <div className="flex flex-wrap items-center gap-x-2 gap-y-2.5 border-t border-hair bg-panel-2/50 px-3.5 py-2 text-[12.5px] text-muted @3xl:pl-[58px]">
                    <RunsOnChips row={row} picker={page.picker} disabled={!row.canEdit} />
                    <span className="ml-auto flex items-center gap-2 @max-xl:w-full @max-xl:[&>*]:flex-1">
                        <Button
                            variant="secondary"
                            icon={<Play size={14} aria-hidden="true" />}
                            pending={isTrying}
                            pendingLabel="Starting"
                            disabled={!row.canEdit || row.isDraft}
                            onClick={() => {
                                setIsTrying(true);
                                tryNow(row.id, row.revision, () => setIsTrying(false));
                            }}
                            data-testid="automation-try"
                        >
                            Try it now
                        </Button>
                        <Button variant="secondary" icon={<Pencil size={14} aria-hidden="true" />} disabled={!row.canEdit} onClick={onChange} data-testid="automation-change">Change</Button>
                        <Button variant="secondary" icon={<History size={14} aria-hidden="true" />} onClick={onHistory} data-testid="automation-history">All runs</Button>
                    </span>
                </div>
            )}
        </div>
    );
}
