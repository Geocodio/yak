import { Badge, Skeleton } from '@geocodio/console-ui';
import { TriangleAlert } from 'lucide-react';
import type { ReactNode } from 'react';
import type { CoOwnerGateStatus as Status } from '@/types/repositories';

const DOT = { ok: 'bg-ok', warn: 'bg-warn' } as const;

function Row({ tone, title, children }: { tone: keyof typeof DOT; title: string; children: ReactNode }) {
    return (
        <div className="flex items-start gap-2.5" data-testid="co-owner-gate-row">
            <span className={`mt-1.5 size-2 shrink-0 rounded-full ${DOT[tone]}`} />
            <div className="min-w-0 text-[12px]">
                <div className="text-[13px] font-medium">{title}</div>
                <div className="text-muted">{children}</div>
            </div>
        </div>
    );
}

function Mono({ children }: { children: ReactNode }) {
    return <span className="font-mono">{children}</span>;
}

export function CoOwnerGateStatusSkeleton({ branch }: { branch: string }) {
    return (
        <div data-testid="co-owner-gate-loading" className="space-y-2 rounded-card border border-hair bg-panel-2 p-4">
            <div className="text-[13px] font-medium">
                Reading the co-owner gate from <span className="font-mono">.yak/config.yml</span> on {branch}…
            </div>
            <Skeleton className="h-3 w-2/3" />
        </div>
    );
}

export function CoOwnerGateStatus({ status, branch }: { status: Status; branch: string }) {
    const isEnforced = status.mode === 'enforce';
    const { profile, fallbackOwner } = status;
    const hasNoOneToAsk = isEnforced && !fallbackOwner?.resolves;
    const isHealthy = isEnforced && !hasNoOneToAsk;

    return (
        <div data-testid="co-owner-gate-status" className="space-y-3 rounded-card border border-hair bg-panel-2 p-4">
            <div className="flex flex-wrap items-center gap-2">
                <h3 className="text-[13px] font-semibold">Co-owner gate</h3>
                <Badge tone={isEnforced ? (isHealthy ? 'ok' : 'warn') : 'neutral'}>{isEnforced ? 'On' : 'Off'}</Badge>
                <span className="ml-auto text-[12px] text-muted">
                    Read from <Mono>.yak/config.yml</Mono> on {branch}
                </span>
            </div>

            {!isEnforced && (
                <div className="rounded-control bg-panel p-3 text-[12px]">
                    <div className="text-[13px] font-medium">The gate is off for this repository.</div>
                    <p className="text-muted">
                        <Mono>.yak/config.yml</Mono> switches it off, so people with only read access on GitHub can open pull requests through Yak alone. Remove <Mono>co_owner_gate</Mono> from the file to turn the gate on again.
                    </p>
                </div>
            )}

            {hasNoOneToAsk && (
                <div data-testid="co-owner-gate-callout" className="flex flex-wrap items-start gap-3 rounded-card border border-hair bg-warn-soft p-3">
                    <TriangleAlert size={16} className="mt-0.5 shrink-0 text-warn" />
                    <div className="min-w-0 flex-1 space-y-1">
                        <div className="text-[13px] font-medium">No fallback owner is set.</div>
                        <p className="text-[12px] text-muted">
                            Held changes go to the tagged co-owner or whoever last requested changes, and otherwise to people who administer the repository on GitHub. The <Mono>yak / config</Mono> check warns about this too.
                        </p>
                    </div>
                </div>
            )}

            <div className="space-y-2.5">
                {profile ? (
                    <Row tone="ok" title={isEnforced ? 'Concerns present' : 'Concerns'}>
                        <Mono>{profile.path}</Mono> on {branch}, {profile.concernCount} {profile.concernCount === 1 ? 'concern' : 'concerns'}.
                        {!isEnforced && ' Not used while the gate is off.'}
                    </Row>
                ) : (
                    <Row tone="warn" title="No concerns file">
                        {isEnforced ? 'Every change from a requester without write access is held.' : 'Not used while the gate is off.'}
                    </Row>
                )}

                {isEnforced &&
                    (fallbackOwner?.resolves ? (
                        <Row tone="ok" title="Fallback owner">
                            {fallbackOwner.name}, asked when no co-owner is tagged and nobody requested changes.
                        </Row>
                    ) : (
                        <Row tone="warn" title="No fallback owner">
                            Set a fallback owner in this page's Automation section.
                        </Row>
                    ))}
            </div>
        </div>
    );
}
