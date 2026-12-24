import { Button, cn, Field, Select, Spinner, Textarea, TextInput } from '@geocodio/console-ui';
import { router, usePage } from '@inertiajs/react';
import { Eye, EyeOff, KeyRound } from 'lucide-react';
import { useState } from 'react';
import { PendingAction } from '@/components/async/PendingAction';
import { Disclosure } from '@/components/Disclosure';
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
                            <span className="min-w-0 break-words">{request.isForViewer ? `Let this thread use ${request.label}?` : `Yak waits for ${request.personName ?? 'someone'} to share a key`}</span>
                        </h2>
                        <p className="mt-1 text-[13px] leading-normal break-words">
                            {request.isForViewer ? `To ${request.reason}.` : `For ${request.label}, to ${request.reason}.`}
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
    const [typed, setTyped] = useState<Record<string, string>>({});
    const [hosts, setHosts] = useState<string | null>(null);
    const [audience, setAudience] = useState<'person' | 'thread'>('person');
    // What the person picked instead of Yak's suggestion: the field for each variable, '' for none.
    const [picked, setPicked] = useState<Record<string, string>>({});
    const [isDetailed, setIsDetailed] = useState(false);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [sending, setSending] = useState<'approve' | 'decline' | null>(null);
    const usesVault = vault !== null && !isPasting;
    const field = vault?.fields.find((candidate) => candidate.id === (picked[request.variable] ?? vault.fieldId)) ?? null;
    const alsoFields = vault?.also.map((also) => ({ variable: also.variable, fieldId: picked[also.variable] ?? also.fieldId ?? '' })) ?? [];
    const hasItem = usesVault && vault.state === 'ready' && vault.item !== null && vault.fieldsState === 'ready' && field !== null;
    const missing = hasItem ? alsoFields.filter((also) => also.fieldId === '').map((also) => also.variable) : [];
    const alsoSeen = usesVault
        ? (hasItem ? alsoFields : []).filter((also) => also.fieldId !== '').map((also) => `${also.variable} (field “${vault.fields.find((candidate) => candidate.id === also.fieldId)?.label ?? also.fieldId}”)`)
        : request.also;
    const isWorking = sending === 'approve' || run?.status === 'pending';
    const isReady = usesVault ? hasItem : value.trim() !== '';
    const failure = !isWorking && run?.status === 'failed' ? run.message : null;
    const sentTo = hosts === null ? request.hosts : hosts.split(/[\s,]+/).filter(Boolean);
    const hasDetails = isHidden || hasItem;

    const send = () => {
        setErrors({});
        setSending('approve');
        router.post(approve.url(route), {
            source: usesVault ? '1password' : 'paste',
            value: usesVault ? null : value,
            also: usesVault ? Object.fromEntries(alsoFields.map((also) => [also.variable, also.fieldId])) : typed,
            item_id: usesVault ? vault.item?.id ?? null : null,
            field_id: usesVault ? field?.id ?? null : null,
            hosts: sentTo,
            audience,
        }, {
            preserveScroll: true,
            preserveState: true,
            onError: setErrors,
            onSuccess: () => {
                setValue('');
                setTyped({});
            },
            onFinish: () => setSending(null),
        });
    };

    const refuse = () => {
        setSending('decline');
        router.delete(decline.url(route), { preserveScroll: true, preserveState: true, onFinish: () => setSending(null) });
    };

    const lookAgain = (itemId: string | null) => {
        setPicked({});
        router.post(look.url(route), { item_id: itemId }, { preserveScroll: true, preserveState: true });
    };

    const pasteSwitch = (
        <button type="button" className={cn(LINK, 'w-fit text-[13px]')} disabled={isWorking} onClick={() => setIsPasting(!isPasting)} data-testid="secret-switch">
            {isPasting ? 'Use 1Password' : 'Paste a key instead'}
        </button>
    );

    return (
        <form
            className="mt-2 flex flex-col gap-3"
            onSubmit={(event) => {
                event.preventDefault();
                if (isReady && !isWorking) send();
            }}
        >
            {usesVault ? (
                <VaultLine vault={vault} fieldLabel={field?.label ?? null} isDisabled={isWorking} onLook={lookAgain} />
            ) : (
                <>
                    {request.hasBrokenVault && (
                        <p className="text-[12.5px] text-muted" role="status">
                            1Password refused Yak’s token, so Yak cannot look in your vault.{' '}
                            {hasSettings && <button type="button" className={LINK} onClick={() => leavePage(onePassword.url())}>Fix it in settings</button>}
                        </p>
                    )}
                    {request.also.map((variable) => (
                        <Field key={variable} label={variable} error={errors[`also.${variable}`]}>
                            <TextInput value={typed[variable] ?? ''} onChange={(event) => setTyped({ ...typed, [variable]: event.target.value })} autoComplete="off" spellCheck={false} disabled={isWorking} data-testid="secret-also" />
                        </Field>
                    ))}
                    <Field label={request.also.length === 0 ? 'Key' : request.variable} error={errors.value} description="It goes to Yak’s encrypted store, never into the chat.">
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
                // The website stays in sight: it is what keeps the key safe when a text tricked Claude into asking.
                <p className="flex items-start gap-2 text-[13px]" data-testid="secret-hidden-note">
                    <EyeOff className="mt-0.5 size-3.5 shrink-0 text-muted" aria-hidden />
                    <span className="min-w-0 break-words">
                        Claude cannot see the key. It only goes to <strong className="font-semibold">{sentTo.join(', ')}</strong>.
                        {alsoSeen.length > 0 && ` Claude sees ${alsoSeen.join(', ')}${request.isPublicRepo ? ', and this repository is public' : ''}.`}
                    </span>
                </p>
            ) : (
                <div className="flex items-start gap-2 rounded-control bg-warn-soft px-3 py-2 text-[13px]" data-testid="secret-visible-warning">
                    <Eye className="mt-0.5 size-3.5 shrink-0 text-warn" aria-hidden />
                    <p className="min-w-0 break-words">
                        <strong className="font-semibold">Claude can see this key</strong>, because {request.visibleBecause}.
                        {alsoSeen.length > 0 && ` It also sees ${alsoSeen.join(', ')}.`}
                        {request.isPublicRepo && ' This repository is public, and strangers can write issues and comments that Claude reads. Share only a key you can replace.'}
                    </p>
                </div>
            )}

            {missing.length > 0 && <p className="text-[13px]" role="status" data-testid="secret-missing">The item has no value for {missing.join(', ')}. Choose a field below, or approve without it.</p>}
            {failure !== null && (
                <p role="alert" className="rounded-control bg-fail-soft px-3 py-2 text-[13px]" data-testid="secret-failure">{failure}</p>
            )}
            {run !== null && run.status === 'pending' && <PendingAction run={run} status={usesVault ? 'Getting the key. The thread goes on by itself.' : 'Sharing the key. The thread goes on by itself.'} />}

            <div className="flex flex-wrap items-center gap-2">
                <Button type="submit" variant="primary" className="max-sm:h-11 max-sm:w-full" pending={isWorking} pendingLabel={usesVault ? 'Getting the key…' : 'Sharing…'} disabled={!isReady || sending === 'decline'} data-testid="secret-approve">
                    Approve
                </Button>
                <Button type="button" variant="secondary" className="max-sm:h-11 max-sm:w-full" pending={sending === 'decline'} pendingLabel="Declining…" disabled={sending === 'approve'} onClick={refuse} data-testid="secret-decline">
                    {isWorking ? 'Cancel' : 'Decline'}
                </Button>
                {vault !== null && !hasItem && pasteSwitch}
                {vault === null && !request.hasBrokenVault && hasSettings && (
                    <button type="button" className={cn(LINK, 'px-1 text-[13px] max-sm:w-full')} onClick={() => leavePage(onePassword.url())}>
                        Connect 1Password
                    </button>
                )}
            </div>

            {hasDetails && (
                <Disclosure label="Details" open={isDetailed || missing.length > 0 || errors.hosts !== undefined} onToggle={(event) => setIsDetailed(event.currentTarget.open)}>
                    <div className="mt-2 flex flex-col gap-3" data-testid="secret-details">
                        <div className="grid gap-3 sm:grid-cols-2">
                            {hasItem && (
                                <>
                                    <ItemSelect vault={vault} isDisabled={isWorking} onPick={lookAgain} />
                                    <Field label={request.also.length === 0 ? 'Field' : request.variable}>
                                        <Select value={field.id} onChange={(id) => id !== null && setPicked({ ...picked, [request.variable]: id })} options={vault.fields.filter((candidate) => candidate.isSecret).map(fieldOption)} disabled={isWorking} data-testid="secret-field" />
                                    </Field>
                                    {alsoFields.map((also) => (
                                        <Field key={also.variable} label={also.variable}>
                                            <Select
                                                value={also.fieldId}
                                                onChange={(id) => setPicked({ ...picked, [also.variable]: id ?? '' })}
                                                options={[{ value: '', label: 'Leave it out' }, ...vault.fields.filter((candidate) => !isHidden || !candidate.isSecret).map(fieldOption)]}
                                                disabled={isWorking}
                                                data-testid="secret-also-field"
                                            />
                                        </Field>
                                    ))}
                                </>
                            )}
                            {isHidden && (
                                <>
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
                                </>
                            )}
                        </div>
                        <p className="text-muted">It works in this thread and its sub-threads until the thread closes{isHidden ? '.' : ', for everyone who writes here.'}</p>
                        {hasItem && pasteSwitch}
                    </div>
                </Disclosure>
            )}
        </form>
    );
}

function fieldOption(field: { id: string; label: string }): { value: string; label: string } {
    return { value: field.id, label: field.label };
}

function ItemSelect({ vault, isDisabled, onPick }: { vault: SecretVault; isDisabled: boolean; onPick: (itemId: string) => void }) {
    return (
        <Field label={`Item in “${vault.name}”`}>
            <Select value={vault.item?.id ?? null} placeholder="Choose an item" onChange={(id) => id !== null && onPick(id)} options={vault.items.map((item) => ({ value: item.id, label: item.title }))} disabled={isDisabled} data-testid="secret-item" />
        </Field>
    );
}

/** What Yak found in the vault, or why there is nothing to approve yet. */
function VaultLine({ vault, fieldLabel, isDisabled, onLook }: { vault: SecretVault; fieldLabel: string | null; isDisabled: boolean; onLook: (itemId: string | null) => void }) {
    if (vault.state === 'loading' || (vault.item !== null && vault.fieldsState === 'loading')) {
        return (
            <p className="flex items-center gap-2 text-[13px] text-muted" role="status" data-testid="secret-vault-loading">
                <Spinner size="sm" />
                {vault.state === 'loading' ? 'Looking in your 1Password vault…' : `Reading “${vault.item?.title}”…`}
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

    if (vault.item === null || fieldLabel === null) {
        return (
            <div className="flex flex-col gap-2">
                <p className="text-[13px]" role="status" data-testid="secret-no-match">{vault.item === null ? 'Nothing in your vault looks like this. Choose an item.' : `“${vault.item.title}” has no field with a key. Choose another item.`} {again}</p>
                <ItemSelect vault={vault} isDisabled={isDisabled} onPick={onLook} />
            </div>
        );
    }

    return (
        <p className="text-[13px] break-words" data-testid="secret-found">
            “{vault.item.title}” from your 1Password vault{vault.fields.filter((field) => field.isSecret).length > 1 && `, field “${fieldLabel}”`}.
        </p>
    );
}
