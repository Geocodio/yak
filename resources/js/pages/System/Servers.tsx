import { Head, usePage } from '@inertiajs/react';
import { TelemetryPanel } from '@cboxdk/telemetry-ui';
import { useEffect, useState } from 'react';
import type { ReactNode } from 'react';
import { Card } from '@/components/accounts/AccountsSection';
import { AwakeSandboxesCard } from '@/components/system/AwakeSandboxesCard';
import { OwnPageShell } from '@/components/system/SystemShell';
import { DrainCard, ServerSettingsCard } from '@/components/system/servers/ServerControls';
import { ServerCard, ServerList, ServerTabs } from '@/components/system/servers/ServerValues';
import { ThreadRouting } from '@/components/system/servers/ThreadRouting';
import { Templates } from '@/components/system/servers/Templates';
import { reloadServers } from '@/components/system/servers/reload';
import { AppLayout } from '@/layouts/AppLayout';
import { pollWhileVisible } from '@/threads/realtime/pollWhileVisible';
import type { ServersPageProps } from '@/types/servers';
import type { PageProps } from '@/types/shared';

const MAIN = 'local';
const RELOAD_MS = 10_000;

const OVERVIEW_PANELS = ['servers-memory', 'servers-cpu', 'servers-disk', 'servers-awake', 'servers-network-in', 'servers-network-out'];
const SERVER_PANELS = ['server-memory', 'server-cpu', 'server-disk', 'server-network'];

function Section({ title, children }: { title: string; children: ReactNode }) {
    return (
        <section className="flex flex-col gap-2">
            <h2 className="text-[14px] font-semibold text-body">{title}</h2>
            {children}
        </section>
    );
}

/** The charts and the log: of all servers, or of the one `server`. */
function History({ server, mainService }: { server: string | null; mainService: string }) {
    const isMain = server === MAIN;

    return (
        <div className="flex flex-col gap-6">
            <Section title="Over time">
                <div className="grid gap-4 lg:grid-cols-2" data-testid="charts">
                    {server === null
                        ? OVERVIEW_PANELS.map((id) => <TelemetryPanel key={id} id={id} />)
                        : SERVER_PANELS.map((id) => <TelemetryPanel key={id} id={id} params={{ server }} />)}
                    {isMain && (
                        <>
                            <TelemetryPanel id="system-memory" params={{ service: mainService }} />
                            <TelemetryPanel id="system-filesystem" params={{ service: mainService }} />
                            <TelemetryPanel id="yak-app-disk" />
                        </>
                    )}
                </div>
            </Section>
            {server !== null && (
                <Section title="Log">
                    {isMain ? <TelemetryPanel id="main-server-log" /> : <TelemetryPanel id="server-log" params={{ server }} />}
                </Section>
            )}
        </div>
    );
}

export default function Servers({ telemetryBase, telemetryEnabled, mainService, servers, selected, awakeSlots, copies, controls, routing, docs }: PageProps<ServersPageProps>) {
    const isAdmin = usePage<PageProps>().props.auth.user?.isAdmin ?? false;
    const hasOne = servers.length === 1;
    const server = hasOne ? servers[0] : servers.find((candidate) => candidate.name === selected);
    const title = hasOne ? 'Server' : 'Servers';

    const [isStale, setIsStale] = useState(false);

    useEffect(() => pollWhileVisible(() => reloadServers(setIsStale), { intervalMs: RELOAD_MS }), []);

    return (
        <>
            <Head title={title} />
            <OwnPageShell telemetryBase={telemetryBase} telemetryEnabled={telemetryEnabled} pathname={selected === null ? '/servers' : `/servers/${selected}`}>
                {(charts) => (
                    <div className="flex flex-col gap-6 text-[13px]" data-testid="servers-page">
                        <div>
                            <h2 className="text-[14px] font-semibold text-body">{title}</h2>
                            <p className="mt-0.5 text-muted">{hasOne ? 'The machine that runs Yak and its sandboxes.' : 'The machines that run Yak and its sandboxes.'}</p>
                            <p role="status" className="mt-1 text-warn">{isStale ? 'Yak could not load the newest values.' : ''}</p>
                        </div>
                        {!hasOne && <ServerTabs servers={servers} selected={selected} />}
                        {!server && <ServerList servers={servers} />}
                        {routing !== null && <ThreadRouting routing={routing} />}
                        {server && (
                            <ServerCard
                                server={server}
                                telemetryEnabled={telemetryEnabled}
                                troubleUrl={docs.serverTrouble}
                                showProblem={server.problemCount > (copies ?? []).filter((copy) => copy.state === 'failed').length}
                            />
                        )}
                        {server && controls?.settings && (
                            <Section title="What runs here">
                                <ServerSettingsCard key={server.name} server={server.name} settings={controls.settings} />
                            </Section>
                        )}
                        {server && controls && <DrainCard key={`drain-${server.name}`} server={server} drain={controls.drain} sandboxes={controls.sandboxes} />}
                        {server?.templates && server.state !== 'never' && <Templates key={server.name} server={server} copies={copies} />}
                        {(hasOne || selected === null) && awakeSlots !== null && <AwakeSandboxesCard slots={awakeSlots} />}
                        {charts(server?.state !== 'never' && <History key={server?.name ?? 'all'} server={server?.name ?? null} mainService={mainService} />)}
                        {!telemetryEnabled && server?.state !== 'never' && (
                            <Section title="Over time">
                                <Card className="px-3.5 py-4 text-muted">
                                    Telemetry is off, so Yak keeps no charts. The values above still update.{' '}
                                    <a href={docs.telemetry} target="_blank" rel="noopener noreferrer" className="text-accent-text underline">How to turn it on</a>
                                </Card>
                            </Section>
                        )}
                        {hasOne && isAdmin && (
                            <p className="text-muted">
                                You can add a server that only runs sandboxes. Yak can run Yak checks and threads there.{' '}
                                <a href={docs.addServer} target="_blank" rel="noopener noreferrer" className="text-accent-text underline">How to add a server</a>
                            </p>
                        )}
                    </div>
                )}
            </OwnPageShell>
        </>
    );
}

Servers.layout = (page: ReactNode) => <AppLayout>{page}</AppLayout>;
