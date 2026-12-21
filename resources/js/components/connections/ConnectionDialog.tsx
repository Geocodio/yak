import { Button, Dialog, Field, RadioGroup, TextInput, Toggle } from '@geocodio/console-ui';
import { useForm, usePage } from '@inertiajs/react';
import { useEffect } from 'react';
import { PeopleChecklist } from '@/components/connections/PeopleDialog';
import { Disclosure } from '@/components/Disclosure';
import { Segmented } from '@/components/connections/Segmented';
import { store, update } from '@/routes/connections';
import type { ConnectionForm, ConnectionPerson, ConnectionRow } from '@/types/connections';

type Fields = Omit<ConnectionForm, 'allowed_tools'>;

const blank: Fields = { name: '', description: null, url: '', auth: 'oauth', account_mode: 'personal', access: 'everyone', user_ids: [], is_sensitive: false, is_active: true, token: null, oauth_client_id: null, oauth_client_secret: null };

function fieldsOf(connection: ConnectionRow): Fields {
    return { ...blank, name: connection.name, description: connection.description, url: connection.url ?? '', auth: connection.auth, account_mode: connection.accountMode, access: connection.access, user_ids: connection.personIds, is_sensitive: connection.isSensitive, is_active: connection.isActive };
}

/** Add a connection, or change the address and sign-in of one. The other settings live on the row, where they save as soon as they change. */
export function ConnectionDialog({ open, onOpenChange, connection, people, onSignInNeeded }: { open: boolean; onOpenChange: (open: boolean) => void; connection: ConnectionRow | null; people: ConnectionPerson[]; onSignInNeeded: (connection: ConnectionRow) => void }) {
    const form = useForm<Fields>(blank);
    const isEditing = connection !== null;
    const isLinear = connection?.kind === 'linear';
    const rows = usePage<{ connections: ConnectionRow[] }>().props.connections;

    useEffect(() => {
        if (open) {
            form.setData(connection === null ? blank : fieldsOf(connection));
            form.clearErrors();
        }
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [open, connection?.id]);

    const submit = () => {
        const options = { preserveScroll: true, only: ['connections', 'people', 'flash'], onSuccess: () => onOpenChange(false) };

        if (connection === null) {
            const knownIds = new Set(rows.map((row) => row.id));
            // Only the Mac app's page gets here for a sign-in: in a browser the server sends the page to the sign-in itself.
            form.post(store.url(), { ...options, onSuccess: (page) => {
                onOpenChange(false);
                const added = (page.props as { connections?: ConnectionRow[] }).connections?.find((row) => !knownIds.has(row.id));

                if (added?.auth === 'oauth') {
                    onSignInNeeded(added);
                }
            } });

            return;
        }

        const initial = fieldsOf(connection);
        form.transform((data) => Object.fromEntries(Object.entries(data).filter(([key, value]) => key === 'token' ? value !== null && value !== '' : JSON.stringify(value) !== JSON.stringify(initial[key as keyof Fields]))) as Partial<Fields>);
        form.patch(update.url(connection.id), options);
    };

    const data = form.data;

    return (
        <Dialog
            open={open}
            onOpenChange={onOpenChange}
            title={isEditing ? `Edit ${connection.name}` : 'Add a connection'}
            description={isEditing ? undefined : 'Any service with a remote MCP server. Its token stays in Yak and never reaches a sandbox.'}
            width="w-[30rem]"
            footer={
                <>
                    <Button variant="tertiary" onClick={() => onOpenChange(false)}>Cancel</Button>
                    <Button variant="primary" pending={form.processing} pendingLabel={isEditing ? 'Saving…' : 'Connecting…'} onClick={submit} data-testid="connection-save">{isEditing ? 'Save' : 'Connect'}</Button>
                </>
            }
        >
            <form className="-mx-1 flex max-h-[min(68dvh,640px)] flex-col gap-4 overflow-y-auto px-1 pb-1" onSubmit={(event) => { event.preventDefault(); submit(); }}>
                <Field label="Name" error={form.errors.name}>
                    <TextInput autoFocus placeholder="Analytics" maxLength={60} value={data.name} onChange={(event) => form.setData('name', event.target.value)} data-testid="connection-name" />
                </Field>
                <Field label="What it is for (optional)" error={form.errors.description}>
                    <TextInput placeholder="Customer and usage data" maxLength={255} value={data.description ?? ''} onChange={(event) => form.setData('description', event.target.value === '' ? null : event.target.value)} />
                </Field>
                {!isLinear && (
                    <>
                        <Field label="Address of the MCP server" description={isEditing ? 'It must start with https. A new address signs everybody out of this connection.' : 'It must start with https.'} error={form.errors.url}>
                            <TextInput inputMode="url" autoCapitalize="none" spellCheck={false} placeholder="https://metrics.example.com/mcp" value={data.url} onChange={(event) => form.setData('url', event.target.value)} className="font-mono" data-testid="connection-url" />
                        </Field>
                        <RadioGroup
                            label="How Yak signs in"
                            options={[
                                { value: 'oauth', label: 'Sign in with the service', description: 'Yak sends you there to sign in.' },
                                { value: 'token', label: 'A token', description: 'Yak keeps it and never shows it again.' },
                                { value: 'none', label: 'No sign-in', description: 'The server is open to everybody.' },
                            ]}
                            value={data.auth}
                            onChange={(value) => form.setData('auth', value as Fields['auth'])}
                        />
                        {data.auth === 'token' && (
                            <Field label={isEditing ? 'New token' : 'Token'} description={isEditing ? 'Leave empty to keep the token Yak has.' : data.account_mode === 'personal' ? 'This is your token. Everyone else adds their own.' : undefined} error={form.errors.token}>
                                <TextInput type="password" autoComplete="off" value={data.token ?? ''} onChange={(event) => form.setData('token', event.target.value)} data-testid="connection-token" />
                            </Field>
                        )}
                        {data.auth === 'oauth' && (
                            <Disclosure label="I have a client id and secret">
                                <div className="mt-3 flex flex-col gap-3">
                                    <Field label="Client id" error={form.errors.oauth_client_id}><TextInput autoComplete="off" value={data.oauth_client_id ?? ''} onChange={(event) => form.setData('oauth_client_id', event.target.value === '' ? null : event.target.value)} /></Field>
                                    <Field label="Client secret" error={form.errors.oauth_client_secret}><TextInput type="password" autoComplete="off" value={data.oauth_client_secret ?? ''} onChange={(event) => form.setData('oauth_client_secret', event.target.value === '' ? null : event.target.value)} /></Field>
                                </div>
                            </Disclosure>
                        )}
                        {data.auth !== 'none' && (
                            <div className="flex flex-col gap-1.5">
                                <span className="text-[13px] font-medium">Whose account</span>
                                <Segmented label="Whose account" value={data.account_mode} onChange={(value) => form.setData('account_mode', value)} options={[{ value: 'shared', label: 'One shared account' }, { value: 'personal', label: 'Each person signs in' }]} />
                                <p className="text-[12.5px] text-muted" data-testid="connection-account-hint">{data.account_mode === 'shared' ? 'Yak uses your account for everybody who may use it.' : 'You sign in now. Everyone else signs in with their own account the first time a thread needs it.'}</p>
                            </div>
                        )}
                    </>
                )}
                {!isEditing && (
                    <>
                        <div className="flex flex-col gap-1.5">
                            <span className="text-[13px] font-medium">Who may use it</span>
                            <Segmented label="Who may use it" value={data.access} onChange={(value) => form.setData('access', value)} options={[{ value: 'everyone', label: 'Everyone' }, { value: 'chosen', label: 'Chosen people' }]} />
                            <p className="text-[12.5px] text-muted" data-testid="connection-access-hint">{data.access === 'everyone' ? 'All people in Yak, and all automations.' : 'Only the people you pick. Others do not see it.'}</p>
                            {data.access === 'chosen' && (
                                <div className="mt-2 rounded-control border border-hair p-3">
                                    <PeopleChecklist people={people} ids={data.user_ids} onChange={(ids) => form.setData('user_ids', ids)} />
                                </div>
                            )}
                        </div>
                        <div className="flex items-center justify-between gap-4">
                            <div>
                                <div className="text-[13px] font-medium">Sensitive data</div>
                                <div className="text-[12.5px] text-muted">A thread that uses it becomes private, and Yak logs every query.</div>
                            </div>
                            <Toggle label="Sensitive data" checked={data.is_sensitive} onCheckedChange={(checked) => form.setData('is_sensitive', checked)} />
                        </div>
                    </>
                )}
                <button type="submit" className="sr-only" tabIndex={-1}>Save</button>
            </form>
        </Dialog>
    );
}
