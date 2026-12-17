import { Combobox, Select, Toggle, toast } from '@geocodio/console-ui';
import { router } from '@inertiajs/react';
import { Loader2, X } from 'lucide-react';
import { useEffect, useState, type ReactNode } from 'react';
import { SettingRow } from '@/components/repositories/settings/SettingsCard';
import repos from '@/routes/repos';
import { retry } from '@/routes/repos/sentry-alerts';
import type { GeneralSentryProps } from '@/types/repositorySettings';

type Payload = Record<string, string | number | boolean | string[] | Record<string, string | number | boolean | null> | null>;

/**
 * Saves one setting the moment it changes. The server answers with a "Saved"
 * toast; when the request fails for any reason `onFailure` puts the control
 * back and the user is told why. Only the named fields are sent, so no other setting is touched.
 */
export function useInstantSave(slug: string) {
    const [isSaving, setIsSaving] = useState(false);

    const save = (payload: Payload, onFailure: () => void) => {
        let hasSucceeded = false;

        router.patch(repos.update.url(slug), payload, {
            preserveScroll: true,
            preserveState: true,
            onStart: () => setIsSaving(true),
            onSuccess: () => {
                hasSucceeded = true;
            },
            // Server and network failures already toast from app.tsx; a rejected value has no other place to show.
            onError: (errors) => toast.error(Object.values(errors)[0] ?? 'Could not save that change.'),
            onFinish: () => {
                setIsSaving(false);

                if (!hasSucceeded) {
                    onFailure();
                }
            },
        });
    };

    return { save, isSaving };
}

/** A switch row that saves on flip. `intercept` can take over a flip (to ask first) and call `commit` later. */
export function InstantToggle({
    slug,
    field,
    label,
    description,
    checked,
    badge,
    disabled = false,
    below,
    intercept,
}: {
    slug: string;
    field: string;
    label: string;
    description: ReactNode;
    checked: boolean;
    badge?: ReactNode;
    disabled?: boolean;
    below?: ReactNode;
    intercept?: (next: boolean, commit: (extra?: Payload) => void) => boolean;
}) {
    const { save, isSaving } = useInstantSave(slug);
    const [value, setValue] = useState(checked);

    useEffect(() => setValue(checked), [checked]);

    const commit = (next: boolean, extra: Payload = {}) => {
        setValue(next);
        save({ [field]: next, ...extra }, () => setValue(!next));
    };

    const onCheckedChange = (next: boolean) => {
        if (intercept?.(next, (extra) => commit(next, extra))) {
            return;
        }

        commit(next);
    };

    return (
        <SettingRow label={label} description={description} badge={badge} below={below}>
            <Toggle checked={value} onCheckedChange={onCheckedChange} label={label} disabled={disabled || isSaving} />
        </SettingRow>
    );
}

/** A select row that saves on change. An empty string is sent as null. */
export function InstantSelectRow({
    slug,
    field,
    label,
    description,
    value,
    options,
}: {
    slug: string;
    field: string;
    label: string;
    description: ReactNode;
    value: string;
    options: { value: string; label: string }[];
}) {
    const { save, isSaving } = useInstantSave(slug);
    const [current, setCurrent] = useState(value);

    useEffect(() => setCurrent(value), [value]);

    const onChange = (next: string | null) => {
        const previous = current;
        const nextValue = next ?? '';

        setCurrent(nextValue);
        save({ [field]: nextValue === '' ? null : nextValue }, () => setCurrent(previous));
    };

    return (
        <SettingRow label={label} description={description}>
            <Select className="w-full min-w-[220px]" aria-label={label} options={options} value={current} onChange={onChange} disabled={isSaving} />
        </SettingRow>
    );
}

type SentryAlert = GeneralSentryProps['sentryAlerts'][number];

const ALERT_DOT: Record<SentryAlert['status'], { dot: string; label: string }> = {
    active: { dot: 'bg-ok', label: 'Alert set up' },
    pending: { dot: 'bg-faint', label: 'Setting up' },
    failed: { dot: 'bg-fail', label: 'Alert could not be set up' },
    disabled: { dot: 'bg-faint', label: 'Alert is off' },
};

/** The Sentry projects linked to a repository: removable chips with the state of their alert, and a picker for the rest. Each change saves at once. */
export function InstantSentryProjectsRow({
    slug,
    projects,
    options,
    alerts,
}: {
    slug: string;
    projects: string[];
    options: { value: string; label: string; linkedTo: string | null }[];
    alerts: SentryAlert[];
}) {
    const { save, isSaving } = useInstantSave(slug);
    const [current, setCurrent] = useState(projects);
    const [isRetrying, setIsRetrying] = useState(false);

    const projectsKey = projects.join('\n');

    // oxlint-disable-next-line react-hooks/exhaustive-deps -- resets only when the projects change, not the array's identity
    useEffect(() => setCurrent(projects), [projectsKey]);

    const labelFor = (value: string) => options.find((option) => option.value === value)?.label ?? value;
    const alertFor = (value: string) => alerts.find((alert) => alert.projectSlug === value);
    const failed = current.map(alertFor).filter((alert): alert is SentryAlert => alert?.status === 'failed');

    const update = (next: string[]) => {
        const previous = current;

        setCurrent(next);
        save({ sentry_projects: next }, () => setCurrent(previous));
    };

    return (
        <SettingRow label="Sentry projects" description="Alerts from these Sentry projects open threads in this repository. Yak sets up the alert in each one.">
            <div className="flex w-full min-w-[220px] flex-col gap-2" data-testid="sentry-projects">
                {current.length > 0 && (
                    <ul className="flex flex-wrap gap-1.5">
                        {current.map((project) => {
                            const alert = alertFor(project);
                            const state = alert === undefined ? null : ALERT_DOT[alert.status];

                            return (
                                <li key={project} className="inline-flex items-center gap-1.5 rounded-full border border-hair px-2.5 py-1 text-[12px]" data-testid={`sentry-chip-${project}`}>
                                    {state !== null && (
                                        <span role="img" aria-label={state.label} title={alert?.status === 'disabled' && alert.error ? `${state.label}: ${alert.error}` : state.label} className={`size-2 shrink-0 rounded-full ${state.dot}`} />
                                    )}
                                    {labelFor(project)}
                                    <button
                                        type="button"
                                        aria-label={`Remove ${labelFor(project)}`}
                                        disabled={isSaving}
                                        onClick={() => update(current.filter((item) => item !== project))}
                                        className="text-muted hover:text-ink"
                                    >
                                        <X size={12} />
                                    </button>
                                </li>
                            );
                        })}
                    </ul>
                )}
                {failed.map((alert) => (
                    <div key={alert.projectSlug} role="status" className="flex flex-wrap items-center justify-between gap-2 rounded-lg bg-fail/10 px-3 py-2 text-[12px]" data-testid="sentry-alert-failed">
                        <span className="min-w-0 flex-1 basis-48">
                            {labelFor(alert.projectSlug)}: Yak could not set up the alert.{alert.error ? ` Sentry said: ${alert.error}` : ''}
                        </span>
                        <button
                            type="button"
                            disabled={isRetrying}
                            onClick={() =>
                                router.post(retry.url(slug), {}, {
                                    preserveScroll: true,
                                    preserveState: true,
                                    onStart: () => setIsRetrying(true),
                                    onFinish: () => setIsRetrying(false),
                                })
                            }
                            className="inline-flex items-center gap-1 text-accent-text hover:underline disabled:opacity-60"
                        >
                            {isRetrying && <Loader2 size={12} className="animate-spin" aria-hidden="true" />}
                            Try again
                        </button>
                    </div>
                ))}
                <Combobox
                    aria-label="Add a Sentry project"
                    placeholder="Add a Sentry project…"
                    value={null}
                    disabled={isSaving}
                    options={options
                        .filter((option) => !current.includes(option.value))
                        .map((option) => ({
                            value: option.value,
                            label: option.label,
                            ...(option.linkedTo !== null ? { description: `in ${option.linkedTo}`, disabled: true } : {}),
                        }))}
                    onChange={(next) => {
                        if (next !== null) {
                            update([...current, next]);
                        }
                    }}
                />
            </div>
        </SettingRow>
    );
}
