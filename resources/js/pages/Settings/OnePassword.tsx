import { Button, ConfirmDialog, Field, TextInput } from '@geocodio/console-ui';
import { Head, router, useForm } from '@inertiajs/react';
import { CircleAlert, CircleCheck, RefreshCw } from 'lucide-react';
import { useState, type ReactNode } from 'react';
import { PendingAction } from '@/components/async/PendingAction';
import { useUserActionRuns } from '@/components/async/useUserActionRuns';
import { AppLayout } from '@/layouts/AppLayout';
import { SettingsLayout } from '@/layouts/SettingsLayout';
import { check, destroy, store } from '@/routes/settings/one-password';
import type { PageProps } from '@/types/shared';

type Vault = { name: string; itemsCount: number; checkedAt: string | null; isBroken: boolean };

type Props = PageProps<{ vault: Vault | null; docsUrl: string }>;

export default function OnePassword({ vault, docsUrl }: Props) {
    const { runOf } = useUserActionRuns(['vault']);
    const run = runOf('one-password.check');
    const isChecking = run?.status === 'pending';
    const form = useForm({ token: '' });
    const [isReplacing, setIsReplacing] = useState(false);
    const [isRemoving, setIsRemoving] = useState(false);
    const [isBusy, setIsBusy] = useState(false);
    const isFormShown = !isChecking && (vault === null || vault.isBroken || isReplacing);
    const failure = run?.status === 'failed' && !form.isDirty ? run.message : null;

    const save = () => form.post(store.url(), { preserveScroll: true, onSuccess: () => { form.reset(); setIsReplacing(false); } });
    const remove = () => router.delete(destroy.url(), { preserveScroll: true, onStart: () => setIsBusy(true), onFinish: () => { setIsBusy(false); setIsRemoving(false); } });

    return (
        <>
            <Head title="1Password" />
            <div className="flex max-w-[680px] flex-col gap-6">
                <p className="text-[13px] leading-relaxed text-muted">
                    When Claude needs a key, Yak can look for it in one of your vaults, and you approve it for that thread. Yak never reads a key that you did not approve.{' '}
                    <a href={docsUrl} target="_blank" rel="noreferrer" className="text-accent-text underline">How keys work</a>
                </p>

                {vault !== null && !isChecking && (
                    <div className="flex flex-wrap items-center gap-3 rounded-card border border-hair bg-panel px-4 py-3 shadow-card" data-testid="one-password-vault">
                        <div className="min-w-0 flex-1">
                            <div className="text-[13.5px] font-semibold break-words">{vault.name}</div>
                            <div className="text-[12.5px] text-muted">{vault.itemsCount === 1 ? '1 item' : `${vault.itemsCount} items`}</div>
                        </div>
                        <span className="flex items-center gap-1.5 text-[13px]">
                            {vault.isBroken ? <CircleAlert size={14} className="text-fail" aria-hidden /> : <CircleCheck size={14} className="text-ok" aria-hidden />}
                            {vault.isBroken ? 'Needs a new token' : 'Works'}
                        </span>
                        <div className="flex gap-2">
                            <Button variant="secondary" icon={<RefreshCw size={13} />} onClick={() => router.post(check.url(), {}, { preserveScroll: true })} data-testid="one-password-check">Check</Button>
                            {!vault.isBroken && !isReplacing && <Button variant="secondary" onClick={() => setIsReplacing(true)}>Replace</Button>}
                            <Button variant="secondary" onClick={() => setIsRemoving(true)} data-testid="one-password-remove">Remove</Button>
                        </div>
                    </div>
                )}

                {isChecking && run !== undefined && <PendingAction run={run} status="Asking 1Password what this token can read" />}
                {failure !== null && failure !== undefined && <p role="alert" className="rounded-card bg-fail-soft px-4 py-3 text-[13px]" data-testid="one-password-failure">{failure}</p>}

                {isFormShown && (
                    <form className="flex flex-col gap-4 rounded-card border border-hair bg-panel px-4 py-4 shadow-card" onSubmit={(event) => { event.preventDefault(); save(); }} data-testid="one-password-form">
                        <h2 className="text-[14px] font-semibold">{vault === null ? 'Connect a 1Password vault' : 'Use a new token'}</h2>
                        <ol className="list-decimal space-y-1 pl-5 text-[13px]">
                            <li>Make a vault in 1Password, for example “Yak”. Put only items there that Yak may ask you for.</li>
                            <li>In 1Password, open Developer, then Service Accounts, and make one that can only read that vault.</li>
                            <li>Paste its token here.</li>
                        </ol>
                        <Field label="Service account token" error={form.errors.token} description="Yak stores it encrypted. Claude never gets it.">
                            <TextInput type="password" value={form.data.token} onChange={(event) => form.setData('token', event.target.value)} placeholder="ops_…" autoComplete="off" data-testid="one-password-token" />
                        </Field>
                        <div className="flex flex-wrap gap-2">
                            <Button type="submit" variant="primary" pending={form.processing} pendingLabel="Connecting…" disabled={form.data.token.trim() === ''} data-testid="one-password-connect">Check and connect</Button>
                            {isReplacing && <Button type="button" variant="tertiary" onClick={() => setIsReplacing(false)}>Cancel</Button>}
                        </div>
                        <p className="text-[12.5px] text-muted">Is there no way to make a service account? Ask your 1Password admin to allow it. You can always paste a key in the thread instead.</p>
                    </form>
                )}
            </div>

            <ConfirmDialog
                open={isRemoving}
                onOpenChange={setIsRemoving}
                title={`Remove ${vault?.name ?? 'the vault'}?`}
                body="Yak forgets the token. Threads keep the keys you approved until they close or you remove them. Delete the service account in 1Password too."
                confirmLabel="Remove"
                busy={isBusy}
                onConfirm={remove}
            />
        </>
    );
}

OnePassword.layout = (page: ReactNode) => <AppLayout><SettingsLayout slug="1password">{page}</SettingsLayout></AppLayout>;
