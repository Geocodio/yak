import { RadioGroup, Select } from '@geocodio/console-ui';
import { useEffect, useState } from 'react';
import { useInstantSave } from '@/components/repositories/settings/InstantToggle';
import { SettingRow } from '@/components/repositories/settings/SettingsCard';
import { CountInput, describeThreshold, LEVEL_OPTIONS, WINDOW_OPTIONS } from '@/components/sentry/policyControls';
import type { SentryPolicyValues } from '@/types/automations';
import type { RepositoryDetail } from '@/types/repositories';

type Policy = RepositoryDetail['sentryPolicy'];
type Patch = Partial<Policy>;

/** Saves some fields of the repository's own Sentry policy at once, and takes the old values back when it fails. */
function usePolicy(slug: string, policy: Policy) {
    const { save, isSaving } = useInstantSave(slug);
    const [current, setCurrent] = useState(policy);

    const policyKey = JSON.stringify(policy);

    // oxlint-disable-next-line react-hooks/exhaustive-deps -- resets only when the policy's values change, not its identity
    useEffect(() => setCurrent(policy), [policyKey]);

    const change = (patch: Patch) => {
        const previous = current;

        setCurrent({ ...current, ...patch });
        save({ sentry_policy: patch }, () => setCurrent(previous));
    };

    return { current, change, isSaving };
}

/** The three rows that override the Automations page defaults for one repository. */
export function SentryPolicyRows({
    slug,
    policy,
    defaults,
    startedToday,
}: {
    slug: string;
    policy: Policy;
    defaults: SentryPolicyValues;
    startedToday: number;
}) {
    const { current, change, isSaving } = usePolicy(slug, policy);
    const hasOwnThreshold = current.minimumLevel !== null || current.eventCount !== null || current.window !== null;
    const [isCustom, setIsCustom] = useState(hasOwnThreshold);
    const [isCustomLimit, setIsCustomLimit] = useState(current.dailyLimit !== null);

    useEffect(() => setIsCustom(hasOwnThreshold), [hasOwnThreshold]);
    useEffect(() => setIsCustomLimit(current.dailyLimit !== null), [current.dailyLimit]);

    const level = current.minimumLevel ?? defaults.minimumLevel;
    const eventCount = current.eventCount ?? defaults.eventCount;
    const window = current.window ?? defaults.window;
    const backlogDefault = defaults.includeBacklog ? 'work through' : 'skip';

    return (
        <>
            <SettingRow label="When to start a thread" description="The defaults come from the Automations page.">
                <div className="flex w-full min-w-[220px] flex-col gap-2" data-testid="sentry-threshold">
                    <RadioGroup
                        label="Threshold"
                        orientation="horizontal"
                        value={isCustom ? 'custom' : 'default'}
                        disabled={isSaving}
                        options={[
                            { value: 'default', label: 'Use defaults' },
                            { value: 'custom', label: 'Custom' },
                        ]}
                        onChange={(next) => {
                            setIsCustom(next === 'custom');

                            if (next === 'default' && hasOwnThreshold) {
                                change({ minimumLevel: null, eventCount: null, window: null });
                            }
                        }}
                    />
                    {isCustom && (
                        <div className="flex flex-wrap items-center gap-2 text-[12.5px] text-muted">
                            <Select
                                className="w-[110px]"
                                aria-label="Lowest level"
                                options={LEVEL_OPTIONS}
                                value={level}
                                disabled={isSaving}
                                onChange={(next) => next !== null && change({ minimumLevel: next as SentryPolicyValues['minimumLevel'] })}
                            />
                            <span>after</span>
                            <CountInput value={eventCount} label="Events before a thread starts" disabled={isSaving} onCommit={(next) => change({ eventCount: next })} />
                            <span>events in</span>
                            <Select
                                className="w-[110px]"
                                aria-label="Window"
                                options={WINDOW_OPTIONS}
                                value={window}
                                disabled={isSaving}
                                onChange={(next) => next !== null && change({ window: next as SentryPolicyValues['window'] })}
                            />
                        </div>
                    )}
                    <p className="text-[12px] text-muted">Default: {describeThreshold(defaults)}.</p>
                </div>
            </SettingRow>
            <SettingRow label="Threads per day" description="Issues over the limit wait for the next day, most frequent first.">
                <div className="flex w-full min-w-[220px] flex-col gap-2" data-testid="sentry-daily-limit">
                    <RadioGroup
                        label="Daily limit"
                        orientation="horizontal"
                        value={isCustomLimit ? 'custom' : 'default'}
                        disabled={isSaving}
                        options={[
                            { value: 'default', label: `Use default (${defaults.dailyLimit})` },
                            { value: 'custom', label: 'Custom' },
                        ]}
                        onChange={(next) => {
                            setIsCustomLimit(next === 'custom');

                            if (next === 'default' && current.dailyLimit !== null) {
                                change({ dailyLimit: null });
                            }
                        }}
                    />
                    {isCustomLimit && (
                        <div className="flex items-center gap-2 text-[12.5px] text-muted">
                            <CountInput value={current.dailyLimit ?? defaults.dailyLimit} label="Threads per day" disabled={isSaving} onCommit={(next) => change({ dailyLimit: next })} />
                            <span>per day</span>
                        </div>
                    )}
                    <p className="text-[12px] text-muted" data-testid="sentry-started-today">{startedToday} started today.</p>
                </div>
            </SettingRow>
            <SettingRow label="Existing issues" description="Unresolved issues from before the project was linked.">
                <Select
                    className="w-full min-w-[220px]"
                    aria-label="Existing issues"
                    value={current.includeBacklog === null ? '' : current.includeBacklog ? 'true' : 'false'}
                    disabled={isSaving}
                    options={[
                        { value: '', label: `Default (${backlogDefault})` },
                        { value: 'true', label: 'Work through' },
                        { value: 'false', label: 'Skip' },
                    ]}
                    onChange={(next) => change({ includeBacklog: next === null || next === '' ? null : next === 'true' })}
                />
            </SettingRow>
        </>
    );
}
