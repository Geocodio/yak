import { Button, cn, Field, Select, Spinner, Textarea, TextInput } from '@geocodio/console-ui';
import { router, usePage } from '@inertiajs/react';
import { Eye, EyeOff, KeyRound } from 'lucide-react';
import { useState } from 'react';
import { PendingAction } from '@/components/async/PendingAction';
import { onePassword } from '@/routes/settings';
import { approve, decline, look } from '@/routes/threads/secret-requests';
import { leavePage } from '@/threads/dock/panelFrame';
import type { SecretRequest, SecretVault } from '@/types/threadSecrets';

/** The cards that ask for a key, from the props of the thread page. */
export function useSecretRequests(): SecretRequest[] {
    return usePage<{ secretRequests?: SecretRequest[] } & Record<string, unknown>>().props.secretRequests ?? [];
}

const LINK = 'cursor-pointer rounded-[4px] text-accent-text underline underline-offset-2 disabled:cursor-default disabled:opacity-60 max-sm:min-h-11';

/** Cards above the composer that ask a person for a key. Everybody else sees whom the thread waits for. */
export function SecretRequestCards({ threadId, requests }: { threadId: string; requests: SecretRequest[] }) {
    if (requests.length === 0) {
        return null;
    }

    return (
        <div id="card-secret" className="flex flex-col gap-3" data-testid="secret-request-cards">
            {requests.map((request) => (
                <section key={request.id} className="row-enter rounded-card border border-accent/40 bg-panel" aria-labelledby={`secret-request-${request.id}`} data-testid="card-secret-request">
                    <div className="rounded-[inherit] bg-accent-soft/40 px-3.5 py-3">
                        <h2 id={`secret-request-${request.id}`} className="flex items-start gap-2 text-[14px] leading-snug font-semibold">
                            <KeyRound className="mt-0.5 size-3.5 shrink-0 text-accent-text" aria-hidden />
                            <span className="min-w-0 break-words">{request.isForViewer ? `Yak asks for a key: ${request.label}` : `Yak waits for ${request.personName ?? 'someone'} to share a key`}</span>
                        </h2>
                        <p className="mt-1 text-[13px] leading-normal break-words">
                            {request.isForViewer ? `Yak needs it to ${request.reason}.` : `${request.label}, to ${request.reason}.`}
                        </p>
                        {request.isForViewer && <SecretForm key={request.id} threadId={threadId} request={request} />}
                    </div>
                </section>
            ))}
        </div>
    );
}

function SecretForm({ threadId, request }: { threadId: string; request: SecretRequest }) {
    const { vault, run } = request;
    // The phone app shows threads only, so it cannot open the settings.
    const hasSettings = usePage<{ embed?: unknown } & Record<string, unknown>>().props.embed == null;
    const route = { thread: threadId, secretRequest: request.id };
    const isHidden = request.hosts.length > 0;
    const [isPasting, setIsPasting] = useState(false);
    const [value, setValue] = useState('');
    const [username, setUsername] = useState('');
    const [hosts, setHosts] = useState<string | null>(null);
    const [audience, setAudience] = useState<'person' | 'thread'>('person');
    const [fieldId, setFieldId] = useState<string | null>(null);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [sending, setSending] = useState<'approve' | 'decline' | null>(null);
    const usesVault = vault !== null && !isPasting;
    const field = vault?.fields.find((candidate) => candidate.id === fieldId) ?? vault?.fields[0] ?? null;
    const isWorking = sending === 'approve' || run?.status === 'pending';
    const isReady = usesVault ? vault.item !== null && field !== null && vault.state === 'ready' : value.trim() !== '';
    const failure = !isWorking && run?.status === 'failed' ? run.message : null;

    const send = () => {
        setErrors({});
        setSending('approve');
        router.post(approve.url(route), {
            source: usesVault ? '1password' : 'paste',
            value: usesVault ? null : value,
            username: usesVault || username.trim() === '' ? null : username.trim(),
            item_id: usesVault ? vault.item?.id ?? null : null,
            field_id: usesVault ? field?.id ?? null : null,
            hosts: hosts === null ? request.hosts : hosts.split(/[\s,]+/).filter(Boolean),
            audience,
        }, {
            preserveScroll: true,
            preserveState: true,
            onError: setErrors,
            onSuccess: () => setValue(''),
            onFinish: () => setSending(null),
        });
    };

    const refuse = () => {
        setSending('decline');
        router.delete(decline.url(route), { preserveScroll: true, preserveState: true, onFinish: () => setSending(null) });
    };

    const lookAgain = (itemId: string | null) => {
        setFieldId(null);
        router.post(look.url(route), { item_id: itemId }, { preserveScroll: true, preserveState: true });
    };

    return (
        <form
            className="mt-3 flex flex-col gap-3"
            onSubmit={(event) => {
                event.preventDefault();
                if (isReady && !isWorking) send();
            }}
        >
            {usesVault ? (
                <VaultChoice vault={vault} fieldId={field?.id ?? null} isDisabled={isWorking} onLook={lookAgain} onField={setFieldId} />
            ) : (
                <>
                    {request.hasBrokenVault && (
                        <p className="text-[12.5px] text-muted" role="status">
                            1Password refused Yak’s token, so Yak cannot look in your vault.{' '}
                            {hasSettings && <button type="button" className={LINK} onClick={() => leavePage(onePassword.url())}>Fix it in settings</button>}
                        </p>
                    )}
                    {request.wantsUsername && (
                        <Field label="Username" error={errors.username}>
                            <TextInput value={username} onChange={(event) => setUsername(event.target.value)} autoComplete="off" disabled={isWorking} data-testid="secret-username" />
                        </Field>
                    )}
                    <Field label="Key" error={errors.value} description="It goes to Yak’s encrypted store, never into the chat.">
                        {isHidden ? (
                            <TextInput type="password" value={value} onChange={(event) => setValue(event.target.value)} placeholder="Paste it here" autoComplete="off" disabled={isWorking} data-testid="secret-value" />
                        ) : (
                            // A visible key can have several lines, such as an SSH key.
                            <Textarea rows={2} value={value} onChange={(event) => setValue(event.target.value)} placeholder="Paste it here" autoComplete="off" spellCheck={false} disabled={isWorking} className="font-mono [-webkit-text-security:disc]" data-testid="secret-value" />
                        )}
                    </Field>
                </>
            )}

            {isHidden ? (
                <>
                    <div className="grid gap-3 sm:grid-cols-2">
                        <Field label="Only send it to" error={errors.hosts}>
                            <TextInput value={hosts ?? request.hosts.join(', ')} onChange={(event) => setHosts(event.target.value)} autoComplete="off" spellCheck={false} disabled={isWorking} data-testid="secret-hosts" />
                        </Field>
                        <Field label="Use it for">
                            <Select
                                value={audience}
                                onChange={(next) => setAudience(next === 'thread' ? 'thread' : 'person')}
                                options={[{ value: 'person', label: 'Only my messages' }, { value: 'thread', label: 'Everyone who writes here' }]}
                                disabled={isWorking}
                                data-testid="secret-audience"
                            />
                        </Field>
                    </div>
                    <p className="flex items-start gap-2 text-[12.5px] text-muted">
                        <EyeOff className="mt-0.5 size-3.5 shrink-0" aria-hidden />
                        Claude does not see the key. Yak adds it to requests to {request.hosts.length === 1 && hosts === null ? 'this website' : 'these websites'}, in this thread and its sub-threads, until the thread closes.
                    </p>
                </>
            ) : (
                <div className="flex items-start gap-2 rounded-control bg-warn-soft px-3 py-2 text-[13px]" data-testid="secret-visible-warning">
                    <Eye className="mt-0.5 size-3.5 shrink-0 text-warn" aria-hidden />
                    <p className="min-w-0 break-words">
                        <strong className="font-semibold">{request.isPublicRepo ? 'Claude can see this key, and this repository is public.' : 'Claude can see this key.'}</strong>{' '}
                        {request.isPublicRepo && 'Strangers can write issues and comments that Claude reads. Share only a key you can replace. '}
                        Yak cannot hide it: {request.visibleBecause}. It works in this thread and its sub-threads until the thread closes, for everyone who writes here.
                    </p>
                </div>
            )}

            {failure !== null && (
                <p role="alert" className="rounded-control bg-fail-soft px-3 py-2 text-[13px]" data-testid="secret-failure">{failure}</p>
            )}
            {run !== null && run.status === 'pending' && <PendingAction run={run} status={usesVault ? 'Getting the key. The thread goes on by itself.' : 'Sharing the key. The thread goes on by itself.'} />}

            <div className="flex flex-wrap items-center gap-2">
                <Button type="submit" variant="primary" className="max-sm:h-11 max-sm:w-full" pending={isWorking} pendingLabel={usesVault ? 'Getting the key…' : 'Sharing…'} disabled={!isReady || sending === 'decline'} data-testid="secret-approve">
                    Approve for this thread
                </Button>
                <Button type="button" variant="secondary" className="max-sm:h-11 max-sm:w-full" pending={sending === 'decline'} pendingLabel="Declining…" disabled={sending === 'approve'} onClick={refuse} data-testid="secret-decline">
                    {isWorking ? 'Cancel' : 'Decline'}
                </Button>
                {vault !== null && (
                    <button type="button" className={cn(LINK, 'px-1 text-[13px] max-sm:w-full')} disabled={isWorking} onClick={() => setIsPasting(!isPasting)} data-testid="secret-switch">
                        {isPasting ? 'Use 1Password' : 'Paste a key instead'}
                    </button>
                )}
                {vault === null && !request.hasBrokenVault && hasSettings && (
                    <button type="button" className={cn(LINK, 'px-1 text-[13px] max-sm:w-full')} onClick={() => leavePage(onePassword.url())}>
                        Connect 1Password
                    </button>
                )}
            </div>
        </form>
    );
}

function VaultChoice({ vault, fieldId, isDisabled, onLook, onField }: { vault: SecretVault; fieldId: string | null; isDisabled: boolean; onLook: (itemId: string | null) => void; onField: (fieldId: string | null) => void }) {
    if (vault.state === 'loading') {
        return (
            <p className="flex items-center gap-2 rounded-control border border-hair bg-panel px-3 py-2.5 text-[13px] text-muted" role="status" data-testid="secret-vault-loading">
                <Spinner size="sm" />
                Looking in your 1Password vault…
            </p>
        );
    }

    const again = <button type="button" className={LINK} disabled={isDisabled} onClick={() => onLook(null)} data-testid="secret-look-again">Look again</button>;

    if (vault.error !== null) {
        return <p role="alert" className="rounded-control bg-fail-soft px-3 py-2 text-[13px]" data-testid="secret-vault-error">{vault.error} {again}</p>;
    }

    if (vault.items.length === 0) {
        return <p className="rounded-control border border-hair bg-panel px-3 py-2.5 text-[13px]" data-testid="secret-vault-empty">Your vault “{vault.name}” is empty. Move the item there, then look again. {again}</p>;
    }

    return (
        <div className="grid gap-3 sm:grid-cols-2">
            <Field label={`Item in “${vault.name}”`} description={vault.item === null ? 'Nothing looks like this key. Choose an item.' : undefined}>
                <Select value={vault.item?.id ?? null} placeholder="Choose an item" onChange={(id) => id !== null && onLook(id)} options={vault.items.map((item) => ({ value: item.id, label: item.title }))} disabled={isDisabled} data-testid="secret-item" />
            </Field>
            {vault.item !== null && (
                vault.fieldsState === 'loading' ? (
                    <p className="flex items-center gap-2 self-end pb-2 text-[13px] text-muted" role="status"><Spinner size="sm" />Reading the item…</p>
                ) : vault.fields.length === 0 ? (
                    <p className="self-end pb-2 text-[13px] text-muted" data-testid="secret-no-fields">This item has no field with a key.</p>
                ) : (
                    <Field label="Field">
                        <Select value={fieldId} onChange={onField} options={vault.fields.map((candidate) => ({ value: candidate.id, label: candidate.label }))} disabled={isDisabled} data-testid="secret-field" />
                    </Field>
                )
            )}
        </div>
    );
}
