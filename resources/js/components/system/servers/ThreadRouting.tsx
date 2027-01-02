import { Badge, cn } from '@geocodio/console-ui';
import { Link } from '@inertiajs/react';
import { ChevronRight } from 'lucide-react';
import { useId, useState } from 'react';
import { Card } from '@/components/accounts/AccountsSection';
import { Fold } from '@/components/Fold';
import { formatWhen } from '@/lib/format';
import type { ComparedServer, RoutedThread, ThreadRouting as Routing } from '@/types/servers';
import { fullestParts, plural } from './serverRules';

function Share({ share }: { share: Routing['share'] }) {
    const total = share.reduce((sum, server) => sum + server.count, 0);

    return (
        <div className="flex flex-col gap-2 border-b border-hair px-3.5 py-3" data-testid="routing-share">
            <span className="text-[12px] text-muted">New sandboxes, last 24 hours</span>
            {share.map((server) => {
                const percent = total === 0 ? 0 : Math.round((server.count / total) * 100);

                return (
                    <div key={server.label} className="grid grid-cols-[minmax(0,90px)_minmax(0,1fr)_120px] items-center gap-3">
                        <span className="truncate" title={server.label}>{server.label}</span>
                        <div className="h-2 overflow-hidden rounded-[4px] bg-panel-2" aria-hidden="true">
                            <i className="block h-full rounded-[4px] bg-info" style={{ width: `${percent}%` }} />
                        </div>
                        <span className="tabular-nums text-muted">{plural(server.count, 'thread', 'threads')}, {percent}%</span>
                    </div>
                );
            })}
        </div>
    );
}

function Compared({ servers }: { servers: ComparedServer[] }) {
    const percent = (value: number | null) => (value === null ? 'Unknown' : `${value}%`);
    const cell = (isFullest: boolean) => cn('whitespace-nowrap py-1.5 pr-3 tabular-nums', isFullest && 'underline underline-offset-3');

    return (
        <>
            {/* A table cannot get narrower than its words, so a phone scrolls it. */}
            <div className="overflow-x-auto" tabIndex={0} role="region" aria-label="The servers that Yak compared">
                <table className="w-full text-left text-[12.5px]">
                    <thead className="text-muted">
                        <tr>
                            {['Server', 'Places', 'CPU', 'Memory', 'Full', 'Result'].map((heading) => <th key={heading} scope="col" className="py-1 pr-3 font-normal">{heading}</th>)}
                        </tr>
                    </thead>
                    <tbody className="divide-y divide-hair border-t border-hair">
                        {servers.map((server) => {
                            const fullest = fullestParts(server);

                            return (
                                <tr key={server.label} className={cn(server.isChosen && 'font-semibold')}>
                                    <th scope="row" className={cn('whitespace-nowrap py-1.5 pr-3', server.isChosen ? 'font-semibold' : 'font-normal')}>{server.label}</th>
                                    <td className={cell(fullest.places)}>{server.awake} of {server.cap}</td>
                                    <td className={cell(fullest.cpu)}>{percent(server.cpu)}</td>
                                    <td className={cell(fullest.memory)}>{percent(server.memory)}</td>
                                    <td className={cell(false)}>{percent(server.full)}</td>
                                    <td className="py-1.5">{server.result}</td>
                                </tr>
                            );
                        })}
                    </tbody>
                </table>
            </div>
            <p className="text-[12px] text-muted">Full is the highest of places, CPU and memory (underlined). The server with the lowest value comes first.</p>
        </>
    );
}

function Row({ thread }: { thread: RoutedThread }) {
    const [isOpen, setIsOpen] = useState(false);
    const panelId = useId();
    const detail = [thread.repo, thread.isSubThread ? 'sub-thread' : null].filter((part) => part !== null).join(' · ');

    return (
        <li data-testid="routed-thread">
            <button
                type="button"
                aria-expanded={isOpen}
                aria-controls={panelId}
                onClick={() => setIsOpen(!isOpen)}
                className="grid w-full grid-cols-[minmax(0,1fr)_14px] items-center gap-x-3 gap-y-1 px-3.5 py-2.5 text-left hover:bg-panel-2 sm:grid-cols-[76px_minmax(0,1fr)_110px_118px_14px]"
            >
                <span className="text-[12px] tabular-nums text-muted max-sm:col-start-1">{formatWhen(thread.at)}</span>
                <span className="min-w-0 max-sm:col-start-1">
                    <span className="block truncate font-medium text-body">{thread.title ?? 'A thread in a repository you cannot open'}</span>
                    {detail !== '' && <span className="block truncate text-[12px] text-muted">{detail}</span>}
                </span>
                <span className="truncate font-semibold text-body max-sm:col-start-1">{thread.server ?? 'No server yet'}</span>
                <span className="max-sm:col-start-1"><Badge tone={thread.server === null ? 'warn' : 'neutral'}>{thread.label}</Badge></span>
                <ChevronRight size={14} className={cn('text-faint transition-transform motion-reduce:transition-none max-sm:col-start-2 max-sm:row-start-1', isOpen && 'rotate-90')} aria-hidden="true" />
            </button>
            <Fold id={panelId} isOpen={isOpen}>
                {isOpen && (
                    <div className="flex flex-col gap-2 px-3.5 pb-3.5 pt-1">
                        <p>
                            {thread.why}
                            {thread.url !== null && <> <Link href={thread.url} className="text-accent-text underline">Open thread</Link></>}
                        </p>
                        {thread.compared.length > 0 && <Compared servers={thread.compared} />}
                    </div>
                )}
            </Fold>
        </li>
    );
}

/** Which server each new thread sandbox went to, and the numbers that decided it. */
export function ThreadRouting({ routing }: { routing: Routing }) {
    return (
        <section className="flex flex-col gap-2" data-testid="thread-routing">
            <div>
                <h2 className="text-[14px] font-semibold text-body">Thread routing</h2>
                <p className="mt-0.5 text-muted">Where new sandboxes of threads went, and why. A thread that wakes up in its own sandbox stays on its server and is not listed.</p>
            </div>
            {routing.threads.length === 0 ? (
                <Card className="px-3.5 py-4 text-muted">No thread got a new sandbox in the last 14 days. The next one shows here.</Card>
            ) : (
                <Card className="overflow-hidden">
                    <Share share={routing.share} />
                    <ul className="divide-y divide-hair">
                        {routing.threads.map((thread) => <Row key={thread.key} thread={thread} />)}
                    </ul>
                    {routing.moreWaiting > 0 && <p className="border-t border-hair px-3.5 py-2.5 text-muted">{plural(routing.moreWaiting, 'more thread waits', 'more threads wait')} for a server.</p>}
                </Card>
            )}
        </section>
    );
}
