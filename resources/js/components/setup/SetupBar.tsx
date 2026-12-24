import { usePage } from '@inertiajs/react';
import { Button, IconButton } from '@geocodio/console-ui';
import { Check, X } from 'lucide-react';
import { useState } from 'react';
import { AccountDialog, type AccountDialogMode } from '@/components/accounts/AccountDialog';
import { TeleportSetupDialog } from '@/components/teleport/TeleportSetupDialog';
import { connect as githubConnect } from '@/routes/settings/github';
import { useIsThreadListPage } from '@/components/shell/useIsThreadListPage';
import type { SharedProps } from '@/types/shared';
import { PAGES_WITH_ACCESS_CARD } from './accessCardPages';
import { isDismissible, resolveSetupBar, type SetupBarState } from './setupBarState';

type OpenDialog = { kind: 'account'; mode: AccountDialogMode } | { kind: 'teleport' } | null;

function storageKey(userId: number): string {
    return `yak.setupBar.dismissed.${userId}`;
}

function readDismissed(userId: number): string[] {
    try {
        const stored: unknown = JSON.parse(window.localStorage.getItem(storageKey(userId)) ?? '[]');

        return Array.isArray(stored) ? stored.filter((value): value is string => typeof value === 'string') : [];
    } catch {
        return [];
    }
}

function writeDismissed(userId: number, dismissed: string[]): void {
    try {
        window.localStorage.setItem(storageKey(userId), JSON.stringify(dismissed));
    } catch {
        // Dismissal then lasts until the next page load, which is acceptable.
    }
}

/** Pages that carry their own setup checklist; the neutral bar would repeat it. */
const PAGES_WITH_OWN_SETUP = ['Home/Welcome'];

const BAR = '@container flex flex-wrap items-center gap-x-3.5 gap-y-2 border-b border-hair px-3.5 py-2 text-[13px]';
/** Where the bar is narrow, a tip shows its title and buttons only; a problem keeps its sentence. On a phone the buttons take the second line. */
const TIP_TITLE = 'font-semibold @max-[46rem]:grow';
const TIP_TEXT = 'min-w-[200px] flex-1 text-muted @max-[46rem]:hidden';
const TIP_BUTTON = '@max-[30rem]:order-2';
const TIP_DONE = 'inline-flex items-center gap-1.5 font-medium text-ok @max-[46rem]:hidden';
const OPEN_RING = <span className="size-2 rounded-pill border-[1.5px] border-muted" aria-hidden="true" />;

/** One slim bar above the page that says what is left to set up. The dialogs open in place. */
export function SetupBar() {
    const { props, component } = usePage<SharedProps>();
    const { setup, auth, isDesktopSession } = props;
    const userId = auth.user?.id ?? 0;
    const [dismissed, setDismissed] = useState<string[]>(() => readDismissed(userId));
    const [dialog, setDialog] = useState<OpenDialog>(null);
    const resolved = resolveSetupBar(setup, dismissed, isDesktopSession ?? false);
    const isThreadList = useIsThreadListPage();
    const isSaidByPage = resolved !== null && !isThreadList && ((PAGES_WITH_OWN_SETUP.includes(component) && isDismissible(resolved)) || (resolved === 'github-connect' && PAGES_WITH_ACCESS_CARD.includes(component)));
    const state = isSaidByPage ? null : resolved;

    const dismiss = (current: SetupBarState) => {
        const next = [...dismissed, current];
        setDismissed(next);
        writeDismissed(userId, next);
    };
    const startGitHub = () => window.location.assign(githubConnect.url({ query: { return: window.location.pathname + window.location.search } }));
    const openTeleport = () => setDialog({ kind: 'teleport' });
    const dismissButton = state !== null && isDismissible(state) && (
        <IconButton label="Dismiss" onClick={() => dismiss(state)} className={state === 'github-reconnect' ? '@max-[46rem]:order-1' : '@max-[30rem]:order-1'} data-testid="setup-bar-dismiss"><X size={14} aria-hidden="true" /></IconButton>
    );

    return (
        <>
            {state !== null && setup !== null && (
                <section aria-label="Setup" data-testid="setup-bar" data-state={state} className={state === 'yak-account' || state === 'broken-account' || state === 'github-reconnect' || state === 'github-connect' ? `${BAR} bg-warn-soft` : `${BAR} bg-panel`}>
                    {state === 'yak-account' && (
                        <>
                            <span className="size-2 shrink-0 rounded-pill bg-warn" aria-hidden="true" />
                            <span className="font-semibold">Yak has no shared Claude account</span>
                            <span className="min-w-[200px] flex-1 text-muted">Sentry alerts, Linear automation and flaky test fixes cannot run until you add one. It takes about a minute.</span>
                            <Button variant="primary" onClick={() => setDialog({ kind: 'account', mode: 'addSystem' })} data-testid="setup-bar-add-yak-account">Add Yak account</Button>
                        </>
                    )}
                    {state === 'broken-account' && setup.brokenAccount && (
                        <>
                            <span className="size-2 shrink-0 rounded-pill bg-warn" aria-hidden="true" />
                            <span className="font-semibold">Your Claude account &ldquo;{setup.brokenAccount.name}&rdquo; stopped working</span>
                            <span className="min-w-[200px] flex-1 text-muted">Claude rejected the token. Your tasks are paused until you paste a new one.</span>
                            <Button variant="primary" onClick={() => setDialog({ kind: 'account', mode: 'rotate' })} data-testid="setup-bar-replace-token">Replace token</Button>
                        </>
                    )}
                    {state === 'github-reconnect' && (
                        <>
                            <span className="size-2 shrink-0 rounded-pill bg-warn" aria-hidden="true" />
                            <span className="font-semibold @max-[46rem]:min-w-0 @max-[46rem]:grow @max-[46rem]:basis-[calc(100%-5rem)]">Your pull requests open as Yak</span>
                            <span className="min-w-[200px] flex-1 text-muted @max-[46rem]:order-2">Reconnect GitHub once and they open under your name.</span>
                            <Button className="@max-[46rem]:order-2" variant="primary" onClick={startGitHub} data-testid="setup-bar-reconnect-github">Reconnect GitHub</Button>
                        </>
                    )}
                    {state === 'github-connect' && (
                        <>
                            <span className="size-2 shrink-0 rounded-pill bg-warn" aria-hidden="true" />
                            <span className="font-semibold">Connect GitHub to see your repositories</span>
                            <span className="min-w-[200px] flex-1 text-muted">Yak shows you the ones that you can open there, and their threads.</span>
                            <Button variant="primary" onClick={startGitHub} data-testid="setup-bar-connect-github">Connect GitHub</Button>
                        </>
                    )}
                    {state === 'both' && (
                        <>
                            <span className={`${TIP_TITLE} @max-[30rem]:basis-[calc(100%-3.5rem)]`}>Finish your setup</span>
                            <span className={TIP_TEXT}>Run tasks on your own Claude account, and move threads to your computer with Teleport.</span>
                            <Button className={TIP_BUTTON} variant="secondary" icon={OPEN_RING} onClick={() => setDialog({ kind: 'account', mode: 'add' })} data-testid="setup-bar-connect-claude">Connect Claude</Button>
                            <Button className={TIP_BUTTON} variant="secondary" icon={OPEN_RING} onClick={openTeleport} data-testid="setup-bar-set-up-teleport">Set up Teleport</Button>
                        </>
                    )}
                    {state === 'teleport' && (
                        <>
                            <span className={TIP_TITLE}>Teleport is not set up</span>
                            <span className={TIP_TEXT}>Teleport moves a thread between Yak and Claude Code on your computer. No computer is connected yet.</span>
                            <span className={TIP_DONE}><Check size={14} aria-hidden="true" />Claude connected</span>
                            <Button className={TIP_BUTTON} variant="primary" onClick={openTeleport} data-testid="setup-bar-set-up-teleport">Set up Teleport</Button>
                        </>
                    )}
                    {state === 'claude' && (
                        <>
                            <span className={TIP_TITLE}>Your tasks run on the shared Yak account</span>
                            <span className={TIP_TEXT}>Connect your own Claude account so usage counts against your plan.</span>
                            <span className={TIP_DONE}><Check size={14} aria-hidden="true" />Teleport connected</span>
                            <Button className={TIP_BUTTON} variant="primary" onClick={() => setDialog({ kind: 'account', mode: 'add' })} data-testid="setup-bar-connect-claude">Connect Claude</Button>
                        </>
                    )}
                    {dismissButton}
                </section>
            )}

            {setup !== null && dialog?.kind === 'account' && (
                <AccountDialog
                    key={dialog.mode}
                    mode={dialog.mode}
                    account={dialog.mode === 'rotate' ? setup.brokenAccount ?? undefined : undefined}
                    models={setup.models}
                    hasDefault={setup.hasOwnAccount}
                    onClose={() => setDialog(null)}
                    onSetUpTeleport={openTeleport}
                />
            )}
            {dialog?.kind === 'teleport' && <TeleportSetupDialog open onClose={() => setDialog(null)} />}
        </>
    );
}
