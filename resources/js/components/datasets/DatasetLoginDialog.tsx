import { Button, Dialog, Field, TextInput } from '@geocodio/console-ui';
import { useForm } from '@inertiajs/react';
import { useEffect } from 'react';
import { store, update } from '@/routes/settings/dataset-logins';
import type { DatasetLoginRow } from '@/types/datasets';

/**
 * Adds a login, replaces the value of a saved one, or moves one from the server into Yak. `login` is null for a new one;
 * a row without an id is a name that has no saved value yet.
 */
export function DatasetLoginDialog({ open, onOpenChange, login }: { open: boolean; onOpenChange: (open: boolean) => void; login: DatasetLoginRow | null }) {
    const form = useForm({ name: '', secret: '' });
    const isSaved = login?.id != null;
    const isMove = login?.state === 'server';
    const { data, errors } = form;

    useEffect(() => {
        // Also when it closes, so the value does not stay in the page.
        form.setData({ name: login?.name ?? '', secret: '' });
        form.clearErrors();
        // oxlint-disable-next-line react-hooks/exhaustive-deps -- fills the form once each time the dialog opens or closes
    }, [open]);

    const submit = () => {
        const options = { preserveScroll: true, preserveState: true, onSuccess: () => onOpenChange(false) };

        if (login?.id != null) {
            form.patch(update.url(login.id), options);
        } else {
            form.post(store.url(), options);
        }
    };

    return (
        <Dialog
            open={open}
            onOpenChange={onOpenChange}
            title={isMove ? `Move ${login.name} into Yak` : isSaved ? `Replace the value of ${login.name}` : login === null ? 'Add a login' : `Add a value for ${login.name}`}
            description={isMove ? 'Yak copies the value from the server and encrypts it. After that, Yak uses the saved value, and you can remove the variable from the server.' : 'Yak encrypts the value and never shows it again.'}
            width="w-[30rem]"
            footer={
                <>
                    <Button variant="tertiary" onClick={() => onOpenChange(false)}>Cancel</Button>
                    <Button variant="primary" pending={form.processing} pendingLabel="Saving…" onClick={submit} data-testid="dataset-login-save">{isMove ? 'Move' : 'Save'}</Button>
                </>
            }
        >
            <form className="flex flex-col gap-4" onSubmit={(event) => { event.preventDefault(); submit(); }}>
                {login === null && (
                    <Field label="Name" description="The name that the config lists under data.secrets." error={errors.name}>
                        <TextInput autoFocus autoCapitalize="characters" autoComplete="off" spellCheck={false} maxLength={64} placeholder="DATABASE_TOKEN" className="font-mono" value={data.name} onChange={(event) => form.setData('name', event.target.value)} data-testid="dataset-login-name" />
                    </Field>
                )}
                {login !== null && errors.name !== undefined && <p role="alert" className="text-[12.5px] text-fail">{errors.name}</p>}
                {(!isMove || errors.secret !== undefined) && (
                    <Field label={isSaved ? 'New value' : 'Value'} description={isSaved ? 'A download that runs now keeps the old value until it ends.' : undefined} error={errors.secret}>
                        <TextInput autoFocus={login !== null} type="password" autoComplete="new-password" value={data.secret} onChange={(event) => form.setData('secret', event.target.value)} data-testid="dataset-login-value" />
                    </Field>
                )}
                <button type="submit" className="sr-only" tabIndex={-1}>Save</button>
            </form>
        </Dialog>
    );
}
