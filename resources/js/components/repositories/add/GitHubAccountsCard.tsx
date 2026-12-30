import { router } from '@inertiajs/react';
import { Button, Skeleton } from '@geocodio/console-ui';
import { Building2, UserRound } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import { check } from '@/routes/repos/github-accounts';
import type { AddableCatalog, GitHubAccount } from '@/types/repositories';
import { useContentEntrance } from '@/lib/useContentEntrance';

const STATES: Record<GitHubAccount['state'], { label: string; dot: string }> = {
    connected: { label: 'Connected', dot: 'bg-ok' },
    none: { label: 'No repositories chosen', dot: 'bg-faint' },
    private: { label: 'Not available yet', dot: 'bg-warn' },
};

/** The GitHub accounts whose repositories the add page lists, and the way to the person's own. */
export function GitHubAccountsCard({ catalog }: { catalog: AddableCatalog }) {
    const [isSending, setIsSending] = useState(false);
    const isChoosing = useRef(false);
    const isChecking = isSending || catalog.state === 'refreshing';
    // The main installation comes first and can be on a user account too; the person's own account is always the last.
    const personal = catalog.accounts.filter((account) => account.isPersonal).at(-1);

    const entrance = useContentEntrance(catalog.state === 'loading');

    const checkAgain = () =>
        router.post(check.url(), {}, { preserveScroll: true, preserveState: true, onStart: () => setIsSending(true), onFinish: () => setIsSending(false) });

    // The person chooses on GitHub in another tab, so the list is read again when they come back to this one.
    useEffect(() => {
        const comeBack = () => {
            if (isChoosing.current) {
                isChoosing.current = false;
                checkAgain();
            }
        };

        window.addEventListener('focus', comeBack);

        return () => window.removeEventListener('focus', comeBack);
    }, []);

    return (
        <section className="overflow-hidden rounded-card border border-hair bg-panel" aria-labelledby="github-accounts-title" data-testid="github-accounts">
            <div className="px-4 pt-4 pb-3">
                <h2 id="github-accounts-title" className="text-[13px] font-semibold">GitHub accounts</h2>
                <p className="text-[12px] text-muted">From your GitHub connection.</p>
            </div>

            {catalog.state === 'loading' ? (
                <div className="flex items-center gap-3 border-t border-hair px-4 py-3" aria-busy="true" data-testid="github-accounts-loading">
                    <Skeleton className="size-7" />
                    <div className="flex flex-1 flex-col gap-1.5">
                        <Skeleton className="h-3.5 w-28" />
                        <Skeleton className="h-3 w-16" />
                    </div>
                </div>
            ) : (
                <div className={entrance}>
                    <ul>
                        {catalog.accounts.map((account) => (
                            <li key={account.login} className="flex items-center gap-3 border-t border-hair px-4 py-3" data-testid={`github-account-${account.login}`}>
                                <span className="grid size-7 shrink-0 place-items-center rounded-lg bg-panel-2 text-muted" aria-hidden="true">
                                    {account.isPersonal ? <UserRound size={14} /> : <Building2 size={14} />}
                                </span>
                                <div className="min-w-0">
                                    <p className="truncate text-[13px] font-medium">{account.login}</p>
                                    <p className="text-[12px] text-muted">{account.isPersonal ? 'Personal' : 'Organization'}</p>
                                    <p className="inline-flex items-center gap-1.5 text-[12px] text-muted">
                                        <span className={`size-[7px] shrink-0 rounded-full ${STATES[account.state].dot}`} aria-hidden="true" />
                                        {STATES[account.state].label}
                                    </p>
                                </div>
                            </li>
                        ))}
                    </ul>

                    {personal?.state === 'private' && (
                        <p className="px-4 pb-3 text-[12px] text-muted" data-testid="github-app-private">
                            The Yak app works only in your organization now. An owner has to make it public in the app’s settings on GitHub before you can use it with your own repositories.
                        </p>
                    )}
                    {catalog.state === 'unreachable' && (
                        <p className="mx-4 mb-3 rounded-lg bg-fail/10 px-3 py-2 text-[12px]" role="alert" data-testid="github-accounts-error">
                            GitHub did not answer, so this list can be old. Try again in a moment.
                        </p>
                    )}

                    <div className="flex flex-wrap items-center justify-between gap-3 border-t border-hair px-4 py-3">
                        {personal !== undefined && personal.url !== null && (
                            <a
                                href={personal.url}
                                target="_blank"
                                rel="noopener noreferrer"
                                onClick={() => {
                                    isChoosing.current = true;
                                }}
                                className="rounded-control border border-hair-strong bg-panel px-3 py-1.5 text-[12.5px] font-medium shadow-card hover:bg-panel-2"
                                data-testid="choose-personal-repositories"
                            >
                                Choose repositories
                            </a>
                        )}
                        <Button pending={isChecking} pendingLabel="Asking GitHub…" disabled={isChecking} onClick={checkAgain} data-testid="github-accounts-check">
                            {isChecking ? 'Asking GitHub…' : 'Check again'}
                        </Button>
                    </div>
                </div>
            )}
        </section>
    );
}
