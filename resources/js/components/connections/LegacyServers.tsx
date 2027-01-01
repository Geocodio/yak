import { Badge, Button } from '@geocodio/console-ui';
import { Loader2, Trash2 } from 'lucide-react';
import type { LegacyMcpServer } from '@/types/connections';

const STATUS_TEXT: Record<LegacyMcpServer['status'], string> = { connected: 'Works', needs_auth: 'Needs sign-in', failed: 'Needs attention', pending_approval: 'Waiting for approval', token: 'Token in a file', unknown: 'Not checked' };

/** Servers that are not connections yet: their token is in every sandbox. The hint says what to do about it. */
export function LegacyServers({ servers, canManage, onRemove, removing = [] }: { servers: LegacyMcpServer[]; canManage: boolean; onRemove: (server: LegacyMcpServer) => void; removing?: string[] }) {
    if (servers.length === 0) {
        return null;
    }

    return (
        <section aria-labelledby="legacy-servers-title" className="mt-8" data-testid="legacy-servers">
            <h2 id="legacy-servers-title" className="text-[14px] font-semibold">Servers outside connections</h2>
            <p className="mt-1 max-w-prose text-[12.5px] leading-relaxed text-muted">
                Their tokens are in every sandbox. Add the same server as a connection with the same name, and its token stays in Yak.
            </p>
            <ul className="mt-3 overflow-hidden rounded-card border border-hair bg-panel shadow-card">
                {servers.map((server) => (
                    <li key={`${server.source}:${server.name}`} className="flex flex-wrap items-center gap-x-3 gap-y-1 border-t border-hair px-4 py-2.5 first:border-t-0">
                        <div className="min-w-0 flex-1">
                            <div className="truncate text-[13px] font-medium">{server.displayName}</div>
                            <div className="truncate font-mono text-[11.5px] text-muted">{server.target}</div>
                        </div>
                        <Badge tone={server.status === 'connected' || server.status === 'token' ? 'ok' : server.status === 'needs_auth' || server.status === 'failed' ? 'warn' : 'neutral'}>
                            {STATUS_TEXT[server.status]}
                        </Badge>
                        {removing.includes(server.name) && <span className="inline-flex items-center gap-1.5 text-[12px] text-muted" role="status"><Loader2 size={12} className="animate-spin motion-reduce:animate-none" aria-hidden />Removing…</span>}
                        {canManage && server.canRemove && !removing.includes(server.name) && (
                            <Button variant="tertiary" icon={<Trash2 size={13} />} onClick={() => onRemove(server)} aria-label={`Remove ${server.displayName}`}>Remove</Button>
                        )}
                    </li>
                ))}
            </ul>
        </section>
    );
}
