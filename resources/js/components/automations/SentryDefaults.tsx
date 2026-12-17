import { Checkbox, Select } from '@geocodio/console-ui';
import { usePage } from '@inertiajs/react';
import { useEffect, useState } from 'react';
import { CountInput, LEVEL_OPTIONS, plural, WINDOW_OPTIONS } from '@/components/sentry/policyControls';
import type { BuiltInAutomationRow, SentryAlertSummary, SentryPolicyValues } from '@/types/automations';
import type { SharedProps } from '@/types/shared';
import { saveSentryPolicy } from './automationActions';

/** The defaults of the Sentry job and the state of its alerts. Every change saves at once. */
export function SentryDefaults({ row, policy, summary }: { row: BuiltInAutomationRow; policy: SentryPolicyValues; summary: SentryAlertSummary }) {
    const { docs } = usePage<SharedProps>().props;
    const [values, setValues] = useState(policy);
    const [isSaving, setIsSaving] = useState(false);
    const title = row.canEdit ? undefined : 'Only an admin can change this';
    const disabled = !row.canEdit || isSaving;

    const policyKey = JSON.stringify(policy);

    // oxlint-disable-next-line react-hooks/exhaustive-deps -- resets only when the policy's values change, not its identity
    useEffect(() => setValues(policy), [policyKey]);

    const change = (patch: Partial<SentryPolicyValues>) => {
        const next = { ...values, ...patch };

        setValues(next);
        setIsSaving(true);
        saveSentryPolicy(next, { onFinish: () => setIsSaving(false) });
    };

    const labelClass = 'text-[12.5px] text-muted';
    const status = !summary.isConfigured
        ? { dot: 'bg-faint', text: null }
        : summary.failedCount > 0
          ? { dot: 'bg-fail', text: `${plural(summary.failedCount, 'alert')} could not be set up: see the repository settings` }
          : { dot: 'bg-ok', text: `Alerts in sync in ${plural(summary.activeCount, 'Sentry project')}, across ${plural(summary.repositoryCount, 'repository', 'repositories')}` };

    return (
        <>
            <div className="border-t border-hair px-3.5 py-3 @3xl:pl-[58px]" data-testid="sentry-defaults">
                <h3 className="mb-2 text-[12.5px] font-semibold text-body">Defaults for every repository</h3>
                <div className="grid grid-cols-1 items-center gap-x-4 gap-y-2.5 text-[13px] sm:grid-cols-[170px_minmax(0,1fr)]">
                    <span className={labelClass}>Lowest level</span>
                    <div className="flex items-center gap-2">
                        <Select
                            className="w-[120px]"
                            aria-label="Lowest level"
                            title={title}
                            options={LEVEL_OPTIONS}
                            value={values.minimumLevel}
                            disabled={disabled}
                            onChange={(next) => next !== null && change({ minimumLevel: next as SentryPolicyValues['minimumLevel'] })}
                        />
                        <span className={labelClass}>and above</span>
                    </div>
                    <span className={labelClass}>Start a thread after</span>
                    <div className="flex flex-wrap items-center gap-2">
                        <CountInput value={values.eventCount} label="Events before a thread starts" title={title} disabled={disabled} onCommit={(eventCount) => change({ eventCount })} />
                        <span className={labelClass}>events within</span>
                        <Select
                            className="w-[120px]"
                            aria-label="Window"
                            title={title}
                            options={WINDOW_OPTIONS}
                            value={values.window}
                            disabled={disabled}
                            onChange={(next) => next !== null && change({ window: next as SentryPolicyValues['window'] })}
                        />
                    </div>
                    <span className={labelClass}>Threads per repository</span>
                    <div className="flex items-center gap-2">
                        <CountInput value={values.dailyLimit} label="Threads per repository per day" title={title} disabled={disabled} onCommit={(dailyLimit) => change({ dailyLimit })} />
                        <span className={labelClass}>per day</span>
                    </div>
                    <span className={labelClass}>Existing issues</span>
                    <Checkbox
                        label="Work through unresolved issues too, most frequent first, within the daily limit"
                        title={title}
                        checked={values.includeBacklog}
                        disabled={disabled}
                        onCheckedChange={(includeBacklog) => change({ includeBacklog })}
                    />
                </div>
                <p className="mt-2.5 text-[12px] text-muted">Saves at once. Yak updates its alert in each linked Sentry project to match. A repository can override any of these in its settings.</p>
            </div>
            <div className="flex items-center gap-2 border-t border-hair bg-panel-2/50 px-3.5 py-2 text-[12.5px] text-muted @3xl:pl-[58px]" data-testid="sentry-alert-status">
                <span aria-hidden="true" className={`size-2 shrink-0 rounded-full ${status.dot}`} />
                {status.text !== null ? (
                    <span>{status.text}</span>
                ) : (
                    <span>
                        Yak needs the integration&apos;s slug (<code className="font-mono text-[12px]">sentry_app_slug</code>) to set up alerts in Sentry. See the{' '}
                        <a href={`${docs.baseUrl.replace(/\/$/, '')}/channels/#sentry-optional`} target="_blank" rel="noopener noreferrer" className="text-accent-text underline">Sentry setup guide</a>.
                    </span>
                )}
            </div>
        </>
    );
}
