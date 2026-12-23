import { Check, X } from 'lucide-react';
import type { ReactNode } from 'react';

/** Mirrors PublicRepoLimitsData. */
export type PublicLimits = { repo: string; activeConnections: string[]; hasHiddenConnections: boolean; connectionsOff?: { text: string; isSentryOn: boolean } | null };

function LimitRow({ isAllowed, title, children }: { isAllowed: boolean; title: string; children: ReactNode }) {
    const Icon = isAllowed ? Check : X;

    return (
        <li className="flex items-start gap-3 text-[13px]">
            <Icon size={14} className={`mt-[3px] shrink-0 ${isAllowed ? 'text-ok' : 'text-muted'}`} aria-label={isAllowed ? 'Allowed' : 'Off'} />
            <span className="min-w-0 [overflow-wrap:anywhere]">
                <span className="block font-medium">{title}</span>
                <span className="block text-[12px] text-muted">{children}</span>
            </span>
        </li>
    );
}

/**
 * What a thread in a public repo may use and what is off, with the reason. The repo settings and the Public repo badge of a thread header
 * show this same list. A thread says whether its connections are on this turn: on, they are listed with what Yak can use; off, why.
 * The repo settings, with no thread, keep the connections that are active now under what is off.
 */
export function PublicRepoLimits({ limits, hasWhyLabel = false }: { limits: PublicLimits; hasWhyLabel?: boolean }) {
    const connections = limits.activeConnections.length > 0 ? `Active now: ${limits.activeConnections.join(', ')}` : limits.hasHiddenConnections ? 'All connections are off' : 'None are active';
    const isThread = limits.connectionsOff !== undefined;
    const off = limits.connectionsOff ?? null;
    const areOn = isThread && off === null && (limits.activeConnections.length > 0 || limits.hasHiddenConnections);

    return (
        <div data-testid="public-repo-limits-list">
            <div className="flex flex-col gap-2">
                <h4 className="text-[12.5px] font-semibold">Yak can use</h4>
                <ul className="flex flex-col gap-2.5">
                    <LimitRow isAllowed title={limits.repo}>Read code, push branches, open pull requests</LimitRow>
                    <LimitRow isAllowed title="The internet">Docs and public packages</LimitRow>
                    <LimitRow isAllowed title="Other Yak threads">Find and read the ones that everyone in the thread can open</LimitRow>
                    {areOn && (
                        <LimitRow isAllowed title="Connections">
                            <span data-testid="public-limits-connections">{limits.activeConnections.join(', ') || 'Active now'}</span>
                        </LimitRow>
                    )}
                </ul>
            </div>
            <div className="mt-4 flex flex-col gap-2">
                <h4 className="text-[12.5px] font-semibold">Off for public repos</h4>
                <ul className="flex flex-col gap-2.5">
                    {off !== null && (
                        <LimitRow isAllowed={false} title="Connections">
                            <span data-testid="public-limits-connections">{off.isSentryOn ? 'Off this turn, except Sentry' : 'Off this turn'}: {off.text}</span>
                        </LimitRow>
                    )}
                    <LimitRow isAllowed={false} title="Private repos">Yak cannot read them here</LimitRow>
                    {!isThread && (
                        <LimitRow isAllowed={false} title="All connections">
                            <span data-testid="public-limits-connections">{connections}</span>
                        </LimitRow>
                    )}
                </ul>
            </div>
            <p className="mt-4 border-t border-hair pt-4 text-[12.5px] leading-relaxed text-muted" data-testid="public-limits-why">
                {hasWhyLabel && <strong className="font-semibold text-body">Why? </strong>}
                Anyone can write issues and comments on a public repo, and Yak reads them. These limits leave less private information in reach if one of them tries to trick Yak.
            </p>
        </div>
    );
}
