import { Badge, cn } from '@geocodio/console-ui';
import { ArrowUpRight, ChevronRight } from 'lucide-react';
import { useEffect, useRef } from 'react';
import type { ReactNode } from 'react';
import { Card } from '@/components/accounts/AccountsSection';
import { SectionLink } from '@/components/system/SystemShell';
import { formatBytes, formatWhen } from '@/lib/format';
import type { Server } from '@/types/servers';
import { awakeLine, meterTone, stateBadge } from './serverRules';

function Meter({ label, detail, value }: { label: string; detail: string | null; value: number | null }) {
    return (
        <div className="flex min-w-0 flex-col gap-1">
            <span className="flex flex-wrap items-baseline justify-between gap-x-2 text-[11.5px] text-muted">
                <span>{label}</span>
                {detail !== null && <span className="text-faint">{detail}</span>}
            </span>
            <span className={cn('text-[13px] font-medium tabular-nums text-body', value === null && 'font-normal text-faint')}>{value === null ? 'Unknown' : `${value}%`}</span>
            <div className="h-[5px] overflow-hidden rounded-[3px] bg-panel-2" aria-hidden="true">
                <i className={cn('block h-full rounded-[3px]', meterTone(value ?? 0))} style={{ width: `${value ?? 0}%` }} />
            </div>
        </div>
    );
}

function Meters({ server }: { server: Server }) {
    return (
        <>
            <Meter label="Memory" value={server.memory?.percent ?? null} detail={server.memory ? formatBytes(server.memory.total) : null} />
            <Meter label="CPU" value={server.cpu?.percent ?? null} detail={server.cpu ? `${server.cpu.threads} threads` : null} />
            <Meter label="Disk" value={server.disk?.percent ?? null} detail={server.disk ? formatBytes(server.disk.total) : null} />
        </>
    );
}

function noAnswer(server: Server): string {
    return server.unreachableSince === null ? 'No answer' : `No answer since ${formatWhen(server.unreachableSince)}`;
}

function listLine(server: Server): string {
    switch (server.state) {
        case 'preparing':
            return `${server.templates?.ready ?? 0} of ${server.templates?.total ?? 0} templates are ready`;
        case 'problem':
            return server.problem ?? '';
        case 'unreachable':
            return noAnswer(server);
        case 'never':
            return 'Yak has never heard from it';
        case 'active':
            return awakeLine(server);
    }
}

export function ServerTabs({ servers, selected }: { servers: Server[]; selected: string | null }) {
    const bar = useRef<HTMLElement>(null);
    // In braces: a newer Chromium returns a promise from scrollIntoView, which React takes for a cleanup.
    useEffect(() => {
        bar.current?.querySelector('[aria-current]')?.scrollIntoView({ block: 'nearest', inline: 'nearest' });
    }, [selected]);

    const tabs = [
        { name: null, label: 'All servers', badge: null },
        ...servers.map((server) => ({ name: server.name, label: server.label, badge: stateBadge(server) })),
    ];

    return (
        <nav ref={bar} aria-label="Servers" className="flex gap-1 overflow-x-auto border-b border-hair" data-testid="server-tabs">
            {tabs.map((tab) => (
                <SectionLink
                    key={tab.label}
                    to={tab.name === null ? '/servers' : `/servers/${tab.name}`}
                    aria-current={tab.name === selected ? 'page' : undefined}
                    className={cn('relative inline-flex shrink-0 items-center gap-1.5 border-b-2 border-transparent px-3 py-2 text-[13px] text-muted hover:text-body', tab.name === selected && 'border-accent font-medium text-body')}
                >
                    {tab.badge !== null && <span className={cn('h-2 w-2 rounded-pill', tab.badge.dot)} aria-hidden="true" />}
                    {tab.label}
                    {tab.badge !== null && <span className="sr-only">, {tab.badge.label}</span>}
                </SectionLink>
            ))}
        </nav>
    );
}

export function ServerList({ servers }: { servers: Server[] }) {
    return (
        <Card className="@container divide-y divide-hair overflow-hidden">
            {servers.map((server) => {
                const badge = stateBadge(server);

                return (
                    <SectionLink key={server.name} to={`/servers/${server.name}`} className="block px-3.5 py-3 text-body no-underline hover:bg-panel-2" data-testid={`server-${server.name}`}>
                        <div className="grid items-center gap-x-5 gap-y-2.5 @xl:grid-cols-[minmax(0,1.3fr)_repeat(3,minmax(0,1fr))_14px]">
                            <div className="min-w-0">
                                <div className="flex flex-wrap items-center gap-2">
                                    <span className="font-semibold text-body">{server.label}</span>
                                    <Badge tone={badge.tone}>{badge.label}</Badge>
                                </div>
                                <div className="mt-0.5 text-[12px] text-muted">{listLine(server)}</div>
                            </div>
                            <div className="grid grid-cols-3 gap-3 @xl:contents">
                                <Meters server={server} />
                            </div>
                            <ChevronRight size={14} className="text-faint @max-xl:hidden" aria-hidden="true" />
                        </div>
                    </SectionLink>
                );
            })}
        </Card>
    );
}

/** The values of one server now, and what is wrong with it in words. */
export function ServerCard({ server, telemetryEnabled, troubleUrl, showProblem }: { server: Server; telemetryEnabled: boolean; troubleUrl: string; showProblem: boolean }) {
    const badge = stateBadge(server);
    const isSilent = server.state === 'unreachable' || server.state === 'never';
    let message: ReactNode = showProblem ? server.problem : null;

    if (server.state === 'preparing') {
        message = 'Yak copies the templates one after another.';
    } else if (server.state === 'unreachable') {
        message = `${noAnswer(server)}. ${telemetryEnabled ? 'The charts and the log stop there. ' : ''}Yak tries again every few seconds.`;
    } else if (server.state === 'never') {
        message = 'Yak has never heard from this server. Run the full playbook, and read its last lines.';
    }

    return (
        <Card className={cn('flex flex-col gap-3 px-3.5 py-3.5', server.state === 'unreachable' && 'bg-fail-soft')}>
            <div className="flex flex-wrap items-center gap-2" data-testid="server-card">
                <span className="font-semibold text-body">{server.label}</span>
                <Badge tone={badge.tone}>{badge.label}</Badge>
                {!isSilent && <span className="text-[12px] text-muted sm:ml-auto">{awakeLine(server)}</span>}
            </div>
            {message && <p className={server.state === 'unreachable' ? 'text-body' : 'text-muted'}>{message}</p>}
            {!isSilent && (
                <div className="grid grid-cols-3 gap-4">
                    <Meters server={server} />
                </div>
            )}
            {isSilent && (
                <a href={troubleUrl} target="_blank" rel="noopener noreferrer" className="inline-flex items-center gap-1 self-start text-accent-text hover:underline">
                    What to check
                    <ArrowUpRight size={13} aria-hidden="true" />
                </a>
            )}
        </Card>
    );
}
