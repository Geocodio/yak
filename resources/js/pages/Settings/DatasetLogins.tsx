import { Button, ConfirmDialog, EmptyState, IconButton, StatusPill } from '@geocodio/console-ui';
import { Head, Link } from '@inertiajs/react';
import { BookOpen, KeyRound, Lock, Pencil, Plus, Trash2 } from 'lucide-react';
import { useState, type ReactNode } from 'react';
import { DatasetLoginDialog } from '@/components/datasets/DatasetLoginDialog';
import { AppLayout } from '@/layouts/AppLayout';
import { SettingsLayout } from '@/layouts/SettingsLayout';
import { formatAgoLong } from '@/lib/format';
import { useRouterAction } from '@/lib/useRouterAction';
import repos from '@/routes/repos';
import { destroy } from '@/routes/settings/dataset-logins';
import type { DatasetLoginRow } from '@/types/datasets';
import type { PageProps } from '@/types/shared';

type Props = PageProps<{
    logins: DatasetLoginRow[];
    /** The login that a repository's page asks to fill in. */
    opened: string | null;
    docsUrl: string;
}>;

const STATE = {
    saved: { tone: 'ok', label: 'Saved' },
    server: { tone: 'idle', label: 'On the server' },
    missing: { tone: 'warn', label: 'No value' },
} as const;

/** `acme/app, acme/site and 1 that you cannot open`, each name a link to its dataset. */
function Askers({ login }: { login: DatasetLoginRow }) {
    return (
        <>
            {login.askedBy.map((repository, index) => (
                <span key={repository.id}>
                    {index > 0 && ', '}
                    <Link href={repos.settings.show.url({ repository: repository.slug, section: 'dataset' })} className="text-body underline underline-offset-2">{repository.slug}</Link>
                </span>
            ))}
            {login.hiddenAskers > 0 && `${login.askedBy.length > 0 ? ' and ' : ''}${login.hiddenAskers} that you cannot open`}
        </>
    );
}

function removalText(login: DatasetLoginRow): string {
    if (login.isOnServer) {
        return 'The server also has a value with this name, so Yak uses that one again. Remove the variable on the server too if you want this login gone.';
    }

    return login.askedBy.length + login.hiddenAskers === 0
        ? 'Yak forgets its value. No repository asks for it now.'
        : 'Yak forgets its value. Repositories that ask for it get no new data until you add it again. Sandboxes keep the data they have.';
}

export default function DatasetLogins({ logins, opened, docsUrl }: Props) {
    const action = useRouterAction();
    const [isOpen, setIsOpen] = useState(opened !== null);
    const [editing, setEditing] = useState<DatasetLoginRow | null>(() => logins.find((login) => login.name === opened) ?? null);
    const [removing, setRemoving] = useState<DatasetLoginRow | null>(null);
    const open = (login: DatasetLoginRow | null) => {
        setEditing(login);
        setIsOpen(true);
    };
    const add = <Button variant="primary" icon={<Plus size={13} />} onClick={() => open(null)} data-testid="dataset-login-add">Add a login</Button>;

    return (
        <SettingsLayout slug="dataset-logins" action={logins.length > 0 ? add : undefined}>
            <Head title="Dataset logins" />
            {logins.length === 0 ? (
                <div className="rounded-card border border-hair bg-panel shadow-card">
                    <EmptyState icon={<KeyRound size={20} />} title="No logins yet" body="A dataset needs one only when its download command has to sign in somewhere. Names that a repository asks for show here by themselves." action={add} />
                </div>
            ) : (
                <ul className="overflow-hidden rounded-card border border-hair bg-panel shadow-card" aria-label="Dataset logins">
                    {logins.map((login) => (
                        <li key={login.name} className="flex flex-wrap items-center gap-x-4 gap-y-2.5 border-t border-hair px-4 py-3 first:border-t-0 sm:flex-nowrap" data-testid={`dataset-login-${login.name}`}>
                            <span className="grid size-8 shrink-0 place-items-center rounded-control bg-panel-2 text-muted max-sm:hidden" aria-hidden><KeyRound size={14} /></span>
                            <div className="min-w-0 flex-1 basis-60 max-sm:basis-full">
                                <h2 className="font-mono text-[13px] font-medium [overflow-wrap:anywhere]">{login.name}</h2>
                                <p className="mt-0.5 text-[12.5px] leading-normal text-muted">{login.askedBy.length + login.hiddenAskers === 0 ? 'No repository asks for it.' : <>Asked for by <Askers login={login} />{login.state === 'missing' ? '. New data waits for it.' : ''}</>}</p>
                            </div>
                            <div className="shrink-0 sm:w-44">
                                <StatusPill tone={STATE[login.state].tone} label={STATE[login.state].label} />
                                {login.changedAt !== null && <p className="mt-1 text-[12px] text-faint">{formatAgoLong(login.changedAt)}{login.changedBy === null ? '' : ` by ${login.changedBy}`}</p>}
                            </div>
                            <div className="flex shrink-0 items-center justify-end gap-1 max-sm:ml-auto sm:w-32">
                                {login.state === 'saved' ? (
                                    <>
                                        <IconButton label={`Replace the value of ${login.name}`} onClick={() => open(login)} data-testid={`dataset-login-edit-${login.name}`}><Pencil size={14} /></IconButton>
                                        <IconButton label={`Remove ${login.name}`} onClick={() => setRemoving(login)} data-testid={`dataset-login-remove-${login.name}`}><Trash2 size={14} /></IconButton>
                                    </>
                                ) : <Button onClick={() => open(login)} aria-label={login.state === 'server' ? `Move ${login.name} into Yak` : `Add a value for ${login.name}`}>{login.state === 'server' ? 'Move into Yak' : 'Add a value'}</Button>}
                            </div>
                        </li>
                    ))}
                </ul>
            )}
            <div className="mt-3 flex flex-wrap items-center justify-between gap-x-6 gap-y-2 text-[12px] text-muted">
                <p className="flex items-center gap-2"><Lock size={13} className="shrink-0" aria-hidden />Every repository can ask for every login. It gets one only after an admin approved its dataset with that name.</p>
                <a href={docsUrl} target="_blank" rel="noopener noreferrer" className="inline-flex items-center gap-1 text-accent-text hover:underline"><BookOpen size={12} /> How dataset logins work</a>
            </div>
            <DatasetLoginDialog open={isOpen} onOpenChange={setIsOpen} login={editing} />
            <ConfirmDialog
                open={removing !== null}
                onOpenChange={(isShown) => !isShown && setRemoving(null)}
                title={`Remove ${removing?.name ?? ''}?`}
                body={removing === null ? '' : removalText(removing)}
                confirmLabel="Remove"
                confirmTestId="dataset-login-remove-confirm"
                busy={action.isPending('remove')}
                onConfirm={() => removing?.id != null && action.run('remove', 'delete', destroy.url(removing.id), {}, { onFinish: () => setRemoving(null) })}
            />
        </SettingsLayout>
    );
}

DatasetLogins.layout = (page: ReactNode) => <AppLayout>{page}</AppLayout>;
