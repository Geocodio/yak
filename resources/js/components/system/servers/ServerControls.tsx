import { router } from '@inertiajs/react';
import { Button, ConfirmDialog, TextInput, Toggle } from '@geocodio/console-ui';
import { useState, type ReactNode } from 'react';
import { Card } from '@/components/accounts/AccountsSection';
import { JobFailure } from '@/components/async/JobFailure';
import { destroy, store } from '@/routes/servers/drain';
import { update } from '@/routes/servers/settings';
import type { Server, ServerDrain, ServerSettings } from '@/types/servers';
import { drainParts, drainQuestion, plural } from './serverRules';

function Row({ label, help, error, children }: { label: string; help: string; error?: string; children: ReactNode }) {
    return (
        <div className="grid grid-cols-[minmax(0,1fr)_auto] items-center gap-x-4 gap-y-1 px-3.5 py-3">
            <div className="min-w-0">
                <div className="font-medium text-body">{label}</div>
                <div className="text-[12px] text-muted">{help}</div>
                {error && <div role="alert" className="mt-1 text-[12px] text-fail">{error}</div>}
            </div>
            <div className="flex items-center justify-end">{children}</div>
        </div>
    );
}

function Limit({ label, value, placeholder, isInvalid, isDisabled, onChange }: { label: string; value: string; placeholder: string; isInvalid: boolean; isDisabled: boolean; onChange: (value: string) => void }) {
    return (
        <TextInput
            value={value}
            placeholder={placeholder}
            inputMode="numeric"
            disabled={isDisabled}
            aria-label={label}
            aria-invalid={isInvalid || undefined}
            className="w-24 text-right tabular-nums"
            onChange={(event) => onChange(event.target.value.replace(/\D/g, ''))}
        />
    );
}

type Values = { threads: boolean; awake: string; reviews: string };

/** Only what the person changed is kept here, so a change that somebody else saves shows on the next reload. */
export function ServerSettingsCard({ server, settings }: { server: string; settings: ServerSettings }) {
    const [edits, setEdits] = useState<Partial<Values>>({});
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [isSaving, setIsSaving] = useState(false);
    const [isSaved, setIsSaved] = useState(false);
    const stored: Values = { threads: settings.acceptsThreads, awake: String(settings.awakeLimit ?? ''), reviews: String(settings.reviewLimit ?? '') };
    const values = { ...stored, ...edits };
    const isDirty = values.threads !== stored.threads || values.awake !== stored.awake || values.reviews !== stored.reviews;

    const edit = (change: Partial<Values>) => {
        setEdits((current) => ({ ...current, ...change }));
        setIsSaved(false);
    };

    const save = () => {
        router.put(update.url(server), { accepts_threads: values.threads, awake_cap: values.awake === '' ? null : Number(values.awake), review_cap: values.reviews === '' ? null : Number(values.reviews) }, {
            preserveScroll: true,
            onStart: () => {
                setIsSaving(true);
                setErrors({});
            },
            onError: setErrors,
            onSuccess: () => {
                setEdits({});
                setIsSaved(true);
            },
            onFinish: () => setIsSaving(false),
        });
    };

    return (
        <Card className="divide-y divide-hair" data-testid="server-settings">
            <Row label="Threads" help="Yak starts new threads here. When you turn this off, the threads that are here already stay.">
                <Toggle checked={values.threads} disabled={isSaving} onCheckedChange={(threads) => edit({ threads })} label="Threads" />
            </Row>
            <Row label="Awake sandboxes" help={`How many threads can be awake here at once. Empty means ${settings.defaultAwakeLimit}, as on the main server.`} error={errors.awake_cap}>
                <Limit label="Awake sandboxes" value={values.awake} placeholder={String(settings.defaultAwakeLimit)} isInvalid={errors.awake_cap !== undefined} isDisabled={isSaving} onChange={(awake) => edit({ awake })} />
            </Row>
            <Row label="PR reviews" help="How many PR reviews run here at once. Empty means no limit." error={errors.review_cap}>
                <Limit label="PR reviews" value={values.reviews} placeholder="No limit" isInvalid={errors.review_cap !== undefined} isDisabled={isSaving} onChange={(reviews) => edit({ reviews })} />
            </Row>
            <div className="flex items-center justify-end gap-3 px-3.5 py-3">
                <span role="status" className="text-[12px] text-muted">{isSaved ? 'Saved' : ''}</span>
                <Button variant="primary" disabled={!isDirty} pending={isSaving} onClick={save}>Save</Button>
            </div>
        </Card>
    );
}

/** "Drain", what is left while it goes on, and "Use again". */
export function DrainCard({ server, drain, sandboxes }: { server: Server; drain: ServerDrain | null; sandboxes: number }) {
    const [isAsking, setIsAsking] = useState(false);
    const [isSending, setIsSending] = useState(false);
    const [hasFailed, setHasFailed] = useState(false);

    const send = () => {
        // The card says that a drain did not start. The app tells the rest.
        const fail = () => {
            setHasFailed(drain === null);

            return drain !== null;
        };

        router.visit(drain === null ? store(server.name) : destroy(server.name), {
            preserveScroll: true,
            preserveState: true,
            onStart: () => {
                setIsSending(true);
                setHasFailed(false);
            },
            onHttpException: (response) => (response.status >= 500 ? fail() : true),
            onNetworkError: fail,
            onFinish: () => setIsSending(false),
        });
    };

    if (drain === null) {
        return (
            <>
                {hasFailed && <JobFailure title="The drain did not start" message="Yak could not save the change. The server works as before." onRetry={send} isRetrying={isSending} />}
                <Card data-testid="drain">
                    <Row label="Drain this server" help="Do this before you restart or remove it. No new sandboxes start here, and Yak saves and deletes the sandboxes.">
                        <Button pending={isSending} onClick={() => setIsAsking(true)}>Drain</Button>
                    </Row>
                </Card>
                <ConfirmDialog
                    open={isAsking}
                    onOpenChange={setIsAsking}
                    title={`Drain ${server.label}?`}
                    body={drainQuestion(sandboxes)}
                    confirmLabel="Drain"
                    onConfirm={() => {
                        setIsAsking(false);
                        send();
                    }}
                />
            </>
        );
    }

    const parts = drainParts(drain);
    const isEmpty = parts.length === 0 && drain.held.length === 0;
    const isSilent = server.state === 'unreachable' || server.state === 'never';

    return (
        <Card className="divide-y divide-hair" data-testid="drain">
            <Row
                label={isEmpty ? 'No sandboxes are left' : 'Yak empties this server'}
                help={isEmpty ? 'You can restart or remove this server now.' : isSilent ? 'Yak continues when the server answers again.' : 'No new sandboxes start here. You can leave this page.'}
            >
                <Button pending={isSending} onClick={send}>Use again</Button>
            </Row>
            {parts.length > 0 && (
                <ul className="flex flex-col gap-1.5 px-3.5 py-3">
                    {parts.map((part) => (
                        <li key={part} className="flex items-center gap-2 text-body">
                            <span className="h-1.5 w-1.5 rounded-pill bg-info" aria-hidden="true" />
                            {part}
                        </li>
                    ))}
                </ul>
            )}
            {drain.held.length > 0 && (
                <div className="px-3.5 py-3">
                    <div className="font-medium text-body">{plural(drain.held.length, 'thread keeps', 'threads keep')} the server from being empty</div>
                    <ul className="mt-2 flex flex-col gap-2.5">
                        {drain.held.map((thread) => (
                            <li key={thread.id}>
                                {thread.url === null ? <span className="text-body">{thread.title}</span> : <a href={thread.url} className="block w-fit text-accent-text hover:underline">{thread.title}</a>}
                                <div className="text-[12px] break-words text-muted">{thread.reason}</div>
                            </li>
                        ))}
                    </ul>
                </div>
            )}
        </Card>
    );
}
