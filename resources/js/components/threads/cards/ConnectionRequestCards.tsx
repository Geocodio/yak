import { Button } from '@geocodio/console-ui';
import { IconBrandGithub } from '@tabler/icons-react';
import { Lock, PlugZap } from 'lucide-react';
import { useRouterAction } from '@/lib/useRouterAction';
import { leavePage } from '@/threads/dock/panelFrame';
import { decide } from '@/routes/threads/connection-requests';
import type { ConnectionRequest } from '@/types/redesign';

/** Cards above the composer for a connection that waits on a person: a sign-in, or the question whether a sensitive connection may be read. */
export function ConnectionRequestCards({ threadId, requests }: { threadId: string; requests: ConnectionRequest[] }) {
    const action = useRouterAction();

    if (requests.length === 0) {
        return null;
    }

    const answer = (request: ConnectionRequest, allow: boolean) =>
        action.run(`${request.id}:${allow ? 'allow' : 'decline'}`, 'post', decide.url({ thread: threadId, connectionRequest: request.id }), { allow });

    return (
        <div className="flex flex-col gap-3" data-testid="connection-request-cards">
            {requests.map((request) => {
                const isSensitive = request.kind === 'sensitive';
                const Icon = isSensitive ? Lock : PlugZap;
                const titleId = `connection-request-${request.kind}-${request.id}`;
                const person = request.personName ?? 'Someone';

                if (request.kind === 'github_link') {
                    return (
                        <section key={`github-link-${request.id}`} className="rounded-card border border-accent/40 bg-panel" aria-labelledby={titleId} data-testid="card-github-link">
                            <div className="rounded-[inherit] bg-accent-soft/40 px-3.5 py-3">
                                <h2 id={titleId} className="flex items-start gap-2 text-[14px] leading-snug font-semibold">
                                    <IconBrandGithub className="mt-0.5 size-3.5 shrink-0 text-accent-text" aria-hidden />
                                    <span className="min-w-0 break-words">Connect GitHub</span>
                                </h2>
                                <p className="mt-1 text-[13px] leading-normal break-words">
                                    {request.isForViewer ? `Yak needs your GitHub account to ${request.reason}.` : `Yak needs ${person}'s GitHub account to ${request.reason}.`}
                                </p>
                                {request.isForViewer && request.signInUrl !== null && (
                                    <div className="mt-3">
                                        <Button variant="primary" className="max-sm:h-11 max-sm:w-full" onClick={() => leavePage(request.signInUrl as string)} data-testid="github-link-connect">
                                            Connect GitHub
                                        </Button>
                                    </div>
                                )}
                            </div>
                        </section>
                    );
                }

                return (
                    <section key={`${request.kind}-${request.id}`} className="rounded-card border border-accent/40 bg-panel" aria-labelledby={titleId} data-testid={`card-connection-${request.kind}`}>
                        <div className="rounded-[inherit] bg-accent-soft/40 px-3.5 py-3">
                            <h2 id={titleId} className="flex items-start gap-2 text-[14px] leading-snug font-semibold">
                                <Icon className="mt-0.5 size-3.5 shrink-0 text-accent-text" aria-hidden />
                                <span className="min-w-0 break-words">
                                    {isSensitive ? `${request.connection} holds sensitive data` : request.isForViewer ? `You need to sign in to ${request.connection}` : `${person} must sign in to ${request.connection}`}
                                </span>
                            </h2>
                            {isSensitive ? (
                                <>
                                    <p className="mt-1 text-[13px] leading-normal">
                                        {request.othersCount > 0
                                            ? `Yak wants to read it, and ${request.othersCount === 1 ? '1 person who can see this thread' : `${request.othersCount} people who can see this thread`} may not.`
                                            : 'Yak wants to read it. A thread that reads it becomes private.'}
                                    </p>
                                    {request.whoCanAllow !== null && <p className="mt-2 text-[12.5px] text-muted" data-testid="connection-who-can-allow">{request.whoCanAllow}</p>}
                                    {request.canDecline && (
                                        <div className="mt-3 flex flex-wrap gap-2">
                                            {request.canAllow && (
                                                <Button variant="primary" className="max-sm:h-11 max-sm:w-full" pending={action.isPending(`${request.id}:allow`)} pendingLabel="Making private…" disabled={action.pendingKey !== null} onClick={() => answer(request, true)} data-testid="connection-allow">
                                                    Make private and continue
                                                </Button>
                                            )}
                                            <Button variant="secondary" className="max-sm:h-11 max-sm:w-full" pending={action.isPending(`${request.id}:decline`)} pendingLabel="Saving…" disabled={action.pendingKey !== null} onClick={() => answer(request, false)} data-testid="connection-decline">
                                                Do not read
                                            </Button>
                                        </div>
                                    )}
                                </>
                            ) : (
                                <>
                                    <p className="mt-1 text-[13px] leading-normal">
                                        {request.isForViewer ? `Yak reads ${request.connection} with your account. The thread goes on when you are signed in.` : `Yak waits for ${person}. It reads ${request.connection} with their account.`}
                                    </p>
                                    {request.isForViewer && request.signInUrl !== null && (
                                        <div className="mt-3">
                                            <Button variant="primary" className="max-sm:h-11 max-sm:w-full" onClick={() => leavePage(request.signInUrl as string)} data-testid="connection-sign-in">
                                                Sign in to {request.connection}
                                            </Button>
                                        </div>
                                    )}
                                </>
                            )}
                        </div>
                    </section>
                );
            })}
        </div>
    );
}
