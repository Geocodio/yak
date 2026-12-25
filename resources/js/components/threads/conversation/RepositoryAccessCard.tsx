import { Button, cn } from '@geocodio/console-ui';
import { Link, usePage } from '@inertiajs/react';
import { useEffect, useState } from 'react';
import { Check, ExternalLink, GitBranch, Link2, Lock, RefreshCw, Send, ShieldCheck, X } from 'lucide-react';
import { clockTime, formatAgoLong } from '@/lib/format';
import repos from '@/routes/repos';
import type { SharedProps } from '@/types/shared';
import type { RepositoryCardData } from '@/types/thread-events';

type CheckStatus = 'done' | 'todo' | 'missing' | 'waiting';

/** The server asks the admins again no sooner than this after the last ask. */
const ASK_AGAIN_AFTER_MS = 60 * 60 * 1000;

const owner = (repo: string): string => repo.split('/')[0] ?? repo;
const name = (repo: string): string => repo.split('/').slice(1).join('/');
const initials = (repo: string): string => owner(repo).slice(0, 2).toUpperCase();

function Mark({ status }: { status: CheckStatus }) {
    return (
        <span
            aria-hidden
            className={cn(
                'flex size-[18px] shrink-0 items-center justify-center rounded-pill',
                status === 'done' && 'bg-ok text-accent-ink',
                status === 'todo' && 'border-[1.5px] border-dashed border-accent',
                status === 'missing' && 'bg-fail-soft text-fail',
                status === 'waiting' && 'border-[1.5px] border-hair-strong',
            )}
        >
            {status === 'done' && <Check className="size-[11px]" strokeWidth={3} />}
            {status === 'missing' && <X className="size-[10px]" strokeWidth={3} />}
        </span>
    );
}

function CheckRow({ status, label, detail, testId }: { status: CheckStatus; label: string; detail: string; testId: string }) {
    return (
        <li className={cn('flex flex-wrap items-center gap-x-2.5 gap-y-0.5 px-2.5 py-2 text-[13px] [&+&]:border-t [&+&]:border-hair', status === 'waiting' && 'text-muted')} data-testid={testId} data-status={status}>
            <Mark status={status} />
            <span className="min-w-0 flex-1">{label}</span>
            <span className="text-[12px] text-muted">{detail}</span>
        </li>
    );
}

function Avatars({ admins }: { admins: { id: number; name: string }[] }) {
    return (
        <span className="inline-flex items-center gap-2 text-[12.5px] text-muted" data-testid="repository-admins">
            <span className="inline-flex">
                {admins.slice(0, 3).map((admin, index) => (
                    <span key={admin.id} title={admin.name} className={cn('flex size-[22px] items-center justify-center rounded-pill border-2 border-panel bg-accent-soft text-[9.5px] font-semibold text-accent-text', index > 0 && '-ml-1.5')}>
                        {admin.name
                            .split(' ')
                            .slice(0, 2)
                            .map((part) => part.charAt(0).toUpperCase())
                            .join('')}
                    </span>
                ))}
            </span>
            {namesOf(admins)}
        </span>
    );
}

const namesOf = (admins: { name: string }[]): string => (admins.length <= 2 ? admins.map((admin) => admin.name).join(' and ') : `${admins[0]?.name} and ${admins.length - 1} others`);

function RepositoryObject({ card }: { card: RepositoryCardData }) {
    const facts = card.github ?? null;

    return (
        <div className="flex gap-3 border-b border-hair bg-panel-2 px-3.5 py-3" data-testid="repository-object">
            <span aria-hidden className={cn('flex size-[34px] shrink-0 items-center justify-center rounded-control font-mono text-[12px] font-semibold', facts ? 'bg-accent-soft text-accent-text' : 'border border-dashed border-hair-strong bg-panel text-faint')}>
                {initials(card.repo)}
            </span>
            <div className="min-w-0 flex-1">
                <div className="flex flex-wrap items-center gap-x-2 gap-y-1.5">
                    <span className="break-all font-mono text-[13px] font-semibold text-body">
                        <span className="font-medium text-muted">{owner(card.repo)}/</span>
                        {name(card.repo)}
                    </span>
                    {facts ? (
                        <span className="inline-flex h-5 items-center gap-1 rounded-pill border border-hair-strong px-[7px] text-[11px] font-medium text-muted" data-testid="repository-visibility">
                            {facts.isPrivate && <Lock aria-hidden className="size-[11px]" />}
                            {facts.isPrivate ? 'Private' : 'Public'}
                        </span>
                    ) : (
                        <span className="inline-flex h-5 items-center rounded-pill bg-fail-soft px-[7px] text-[11px] font-medium text-fail">Not visible to Yak</span>
                    )}
                </div>
                {facts ? (
                    <>
                        {facts.description && <p className="mt-0.5 text-[12.5px] text-muted">{facts.description}</p>}
                        <p className="mt-1 flex flex-wrap items-center gap-x-3 gap-y-1 text-[11.5px] text-faint" data-testid="repository-facts">
                            {facts.language && <span>{facts.language}</span>}
                            {facts.defaultBranch && (
                                <span className="inline-flex items-center gap-1">
                                    <GitBranch aria-hidden className="size-3" />
                                    {facts.defaultBranch}
                                </span>
                            )}
                            {facts.pushedAt && <span>Pushed {formatAgoLong(facts.pushedAt)}</span>}
                        </p>
                    </>
                ) : (
                    <p className="mt-0.5 text-[12.5px] text-muted">Yak can&apos;t see this repository yet, so it can&apos;t show its details.</p>
                )}
            </div>
        </div>
    );
}

/**
 * The card for a repository Yak could not reach, and the one line it collapses to once it is connected. Admins connect
 * it through the add-repository form; everyone else asks an admin, or opens the form as an admin of the repository on GitHub. The page never connects anything in place.
 */
export function RepositoryAccessCard({
    card,
    threadId,
    onAsk,
    onCheckAgain,
}: {
    card: RepositoryCardData;
    threadId: string;
    onAsk?: (repo: string) => void;
    onCheckAgain?: (repo: string) => void;
}) {
    const isAdmin = usePage<SharedProps>().props.auth.user?.isAdmin === true;
    const askedAtMs = card.askedAt == null ? null : Date.parse(card.askedAt);
    const [now, setNow] = useState(() => Date.now());

    // The ask button comes back when the hour has passed, without a reload.
    useEffect(() => {
        if (askedAtMs === null) {
            return;
        }

        const wait = askedAtMs + ASK_AGAIN_AFTER_MS - Date.now();

        if (wait <= 0) {
            setNow(Date.now());

            return;
        }

        const timer = setTimeout(() => setNow(Date.now()), wait + 50);

        return () => clearTimeout(timer);
    }, [askedAtMs]);

    if (card.state === 'connected') {
        return (
            <div className="ml-9 flex flex-wrap items-center gap-2.5 rounded-card bg-ok-soft px-3 py-2 text-[13px]" data-testid={`repository-card-${card.repo}`} data-state="connected">
                <Check aria-hidden className="size-[15px] text-ok" />
                <span>
                    Connected <span className="font-mono font-medium">{card.repo}</span>
                </span>
                {card.connectedAt && <span className="ml-auto text-[12px] text-muted">{clockTime(card.connectedAt)}</span>}
            </div>
        );
    }

    // A card stored before Yak told the two causes apart: show what Yak said then, and let a check find the cause now.
    if (card.cause == null) {
        return (
            <div className="ml-9 overflow-hidden rounded-card border border-hair bg-panel text-[13px]" data-testid={`repository-card-${card.repo}`} data-state="no_access" data-cause="unknown">
                <RepositoryObject card={card} />
                <div className="px-3.5 pb-3.5 pt-3">
                    {card.error && <p className="text-muted">{card.error}</p>}
                    {onCheckAgain && (
                        <Button variant="secondary" className="mt-3" icon={<RefreshCw size={13} />} onClick={() => onCheckAgain(card.repo)} data-testid="repository-check-again">
                            Check again
                        </Button>
                    )}
                </div>
            </div>
        );
    }

    const isAppMissing = card.cause === 'app_missing';
    const isInactive = card.cause === 'inactive';
    const admins = card.admins ?? [];
    const isAsked = card.askedAt != null;
    const canAskAgain = isAsked && askedAtMs !== null && now >= askedAtMs + ASK_AGAIN_AFTER_MS;
    const canAsk = !isAdmin && onAsk !== undefined && (!isAsked || canAskAgain);
    const connectUrl = repos.create.url({ query: { repo: card.repo, thread: threadId } });
    const turnOnUrl = card.repositorySlug ? repos.edit.url(card.repositorySlug) : null;
    // Yak does not know here who administers the repository on GitHub; the page behind the link does.
    const gitHubAdminUrl = isAdmin || isAppMissing ? null : isInactive ? turnOnUrl : connectUrl;
    const lead = isAppMissing ? 'The GitHub app needs access first' : isInactive ? (isAdmin ? 'Switched off in Yak' : 'Switched off, and an admin turns it on') : isAdmin ? 'One step left before Yak can work here' : 'One step left, and an admin takes it';

    return (
        <div className="ml-9 overflow-hidden rounded-card border border-hair bg-panel text-[13px]" data-testid={`repository-card-${card.repo}`} data-state="no_access" data-cause={isAppMissing ? 'app_missing' : isInactive ? 'inactive' : 'not_in_yak'}>
            <RepositoryObject card={card} />
            <div className="px-3.5 pb-3.5 pt-3">
                <p className="mb-2.5 font-semibold" data-testid="repository-lead">
                    {lead}
                </p>
                <ul className="rounded-control border border-hair" data-testid="repository-checklist">
                    <CheckRow testId="repository-check-app" status={isAppMissing ? 'missing' : 'done'} label="GitHub app can see it" detail={isAppMissing ? `Not installed on ${owner(card.repo)}` : `Installed on ${owner(card.repo)}`} />
                    <CheckRow
                        testId="repository-check-yak"
                        status={isAppMissing ? 'waiting' : 'todo'}
                        label="Set up in Yak"
                        detail={isAppMissing ? 'After the app' : isInactive ? 'Switched off' : isAdmin ? 'Not connected yet' : isAsked ? `Asked ${namesOf(admins)}` : 'Needs an admin'}
                    />
                </ul>

                <div className="mt-3.5 flex flex-wrap items-center gap-x-3 gap-y-2">
                    {isAppMissing && card.installUrl && (
                        <a href={card.installUrl} target="_blank" rel="noreferrer" data-testid="repository-install-app">
                            <Button variant="primary" tabIndex={-1} icon={<ExternalLink size={13} />}>
                                Install the GitHub app
                            </Button>
                        </a>
                    )}
                    {onCheckAgain && (
                        <Button variant="secondary" icon={<RefreshCw size={13} />} onClick={() => onCheckAgain(card.repo)} data-testid="repository-check-again">
                            Check again
                        </Button>
                    )}
                    {!isAppMissing && !isInactive && isAdmin && (
                        <Link href={connectUrl} data-testid="repository-connect">
                            <Button variant="primary" tabIndex={-1} icon={<Link2 size={14} />}>
                                Connect <span className="font-mono text-[12.5px]">{name(card.repo)}</span>
                            </Button>
                        </Link>
                    )}
                    {isInactive && isAdmin && turnOnUrl && (
                        <Link href={turnOnUrl} data-testid="repository-turn-on">
                            <Button variant="primary" tabIndex={-1} icon={<Link2 size={14} />}>
                                Turn it back on
                            </Button>
                        </Link>
                    )}
                    {canAsk && (
                        <>
                            <Button variant={isAppMissing ? 'secondary' : 'primary'} icon={<Send size={13} />} onClick={() => onAsk(card.repo)} data-testid="repository-ask-admin">
                                {canAskAgain ? 'Ask again' : isInactive ? 'Ask an admin to turn it on' : 'Ask an admin to connect it'}
                            </Button>
                            {admins.length > 0 && <Avatars admins={admins} />}
                        </>
                    )}
                </div>

                {!isAppMissing && isAdmin && <p className="mt-1.5 text-[12px] text-faint">{isInactive ? "Yak continues this request once it's switched on and set up." : "Yak continues this request once it's connected."}</p>}
                {!isAdmin && card.noAdminNotified && !isAsked && (
                    <p className="mt-2 text-[12.5px] text-muted" data-testid="repository-no-admin-notified">
                        No admin can get a notification yet. Send them this thread&apos;s link.
                    </p>
                )}
                {!isAppMissing && !isAdmin && !isAsked && <p className="mt-1.5 text-[12px] text-faint">They get a notification with a connect button. Your request waits here.</p>}
                {!isAdmin && isAsked && (
                    <p className="mt-3 flex items-center gap-2 text-[12.5px] text-muted" data-testid="repository-asked">
                        <span aria-hidden className="size-2 shrink-0 rounded-pill bg-warn" />
                        <span>
                            Asked <b className="font-semibold text-body">{namesOf(admins)}</b>
                            {card.askedAt && <> · {clockTime(card.askedAt)}</>}
                        </span>
                    </p>
                )}
                {isAppMissing && (
                    <p className="mt-2.5 flex items-start gap-2 text-[12px] text-muted" data-testid="repository-install-note">
                        <ShieldCheck aria-hidden className="mt-0.5 size-[13px] shrink-0 text-faint" />
                        <span>
                            Only an owner of the <b className="font-semibold text-body">{owner(card.repo)}</b> GitHub organization can install it.
                        </span>
                    </p>
                )}
            </div>
            <div className="flex items-center gap-2 border-t border-hair bg-panel-2 px-3.5 py-2 text-[12px] text-muted">
                <ShieldCheck aria-hidden className="size-3 shrink-0" />
                <span>
                    {isAdmin ? "You can connect it, because you're a Yak admin." : 'A Yak admin or an admin of the repository on GitHub can connect it.'}
                    {gitHubAdminUrl && (
                        <>
                            {' '}
                            <Link href={gitHubAdminUrl} className="font-medium text-accent-text underline" data-testid="repository-connect-as-github-admin">
                                I&apos;m an admin on GitHub
                            </Link>
                        </>
                    )}
                </span>
            </div>
        </div>
    );
}
