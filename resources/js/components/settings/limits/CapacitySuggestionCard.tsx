import { router } from '@inertiajs/react';
import { Button } from '@geocodio/console-ui';
import { useState } from 'react';
import { Disclosure } from '@/components/Disclosure';
import limitsRoutes from '@/routes/settings/limits';
import type { CapacitySuggestion } from '@/types/limits';
import { CapacityChart } from './CapacityChart';

const DISMISS_KEY = 'yak.limits.capacity-suggestion-dismissed-until';
const DISMISS_DAYS = 7;

const percent = (ratio: number) => Math.round(ratio * 100);

function isDismissed(): boolean {
    try {
        return Number(window.localStorage.getItem(DISMISS_KEY) ?? 0) > Date.now();
    } catch {
        return false;
    }
}

function dismiss(): void {
    try {
        window.localStorage.setItem(DISMISS_KEY, String(Date.now() + DISMISS_DAYS * 86_400_000));
    } catch {
        // Without storage the card simply comes back on the next visit.
    }
}

const TONES: Record<CapacitySuggestion['state'], { surface: string; dot: string }> = {
    up: { surface: 'bg-ok-soft', dot: 'bg-ok' },
    down: { surface: 'bg-fail-soft', dot: 'bg-fail' },
    fits: { surface: 'bg-panel', dot: 'bg-muted' },
    wait: { surface: 'bg-panel', dot: 'bg-faint' },
};

function title({ state, servers }: CapacitySuggestion): string {
    const isMain = servers !== undefined;

    return {
        up: `The ${isMain ? 'main server' : 'server'} can take more awake sandboxes`,
        down: `The limit may be too high for ${isMain ? 'the main server' : 'this server'}`,
        fits: `The limit fits ${isMain ? 'the main server' : 'this server'}`,
        wait: 'No suggestion yet',
    }[state];
}

function explanation(suggestion: CapacitySuggestion, memoryFloorGb: number): string {
    const { state, cap, suggested, samplesAtLimit, memoryPeak, cpuPeak, evictions, highestAwake, measuredCap, totalSamples } = suggestion;
    const highest = Math.max(memoryPeak, cpuPeak);
    const peakName = memoryPeak >= cpuPeak ? 'memory' : 'CPU';
    const server = suggestion.servers === undefined ? 'server' : 'main server';

    if (state === 'wait') {
        return totalSamples === 0
            ? 'Yak has not recorded any checks yet. It records one every 5 minutes, so a suggestion appears once the limit has been reached.'
            : `Yak did not reach the limit of ${cap} in the last 7 days, so nothing shows how the ${server} copes with that many. The most awake at once was ${highestAwake}.`;
    }

    if (state === 'fits') {
        return `At the limit of ${measuredCap}, the ${server} used at most ${percent(memoryPeak)}% of its memory and ${percent(cpuPeak)}% of its CPU in the last 7 days.`;
    }

    const expected = suggested === null ? 0.7 : Math.min(0.7, (highest * suggested) / Math.max(1, measuredCap));
    const target = Math.max(5, Math.ceil(expected * 20) * 5);

    if (state === 'up') {
        return `In the last 7 days, Yak reached the limit of ${measuredCap} at ${samplesAtLimit.toLocaleString('en')} checks. At those times the ${server} never used more than ${percent(memoryPeak)}% of its memory or ${percent(cpuPeak)}% of its CPU. A limit of ${suggested} should still keep it under about ${target}%.`;
    }

    const reasons = [
        samplesAtLimit > 0 ? `${peakName} reached ${percent(highest)}% while ${measuredCap} sandboxes were awake` : null,
        evictions > 0 ? `Yak stopped ${evictions} ${evictions === 1 ? 'sandbox' : 'sandboxes'} to keep ${memoryFloorGb} GB free` : null,
    ].filter(Boolean);

    return `In the last 7 days, ${reasons.join(', and ')}. A limit of ${suggested} should keep ${samplesAtLimit > 0 ? peakName : 'memory'} under about ${target}%.`;
}

/** Server use colours: over 90% is a problem, half or more leaves little room to raise the limit. */
function usageTone(ratio: number): string {
    if (ratio > 0.9) {
        return 'bg-fail';
    }

    return ratio >= 0.5 ? 'bg-warn' : 'bg-ok';
}

function Meter({ label, value, ratio, barClassName }: { label: string; value: string; ratio: number; barClassName: string }) {
    return (
        <div className="flex min-w-0 flex-col gap-1">
            <span className="text-[11px] text-muted">{label}</span>
            <span className="font-medium tabular-nums">{value}</span>
            <div className="h-[5px] overflow-hidden rounded-[3px] bg-panel-2" role="presentation">
                <i className={`block h-full rounded-[3px] ${barClassName}`} style={{ width: `${Math.min(100, Math.max(0, percent(ratio)))}%` }} />
            </div>
        </div>
    );
}

/** What the last 7 days of checks say about the awake sandbox limit, with the one-click change when they suggest one. */
export function CapacitySuggestionCard({ suggestion, memoryFloorGb }: { suggestion: CapacitySuggestion; memoryFloorGb: number }) {
    const [isHidden, setIsHidden] = useState(isDismissed);
    const [isSaving, setIsSaving] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const { state, suggested, cap, samplesAtLimit, totalSamples } = suggestion;
    const tone = TONES[state];
    const canChange = (state === 'up' || state === 'down') && suggested !== null && suggested !== cap;

    if (isHidden && canChange) {
        return null;
    }

    const apply = () => {
        setIsSaving(true);
        setError(null);
        router.put(limitsRoutes.update.url(), { values: { awake_cap: suggested } }, {
            preserveScroll: true,
            onError: (errors) => setError(Object.values(errors)[0] ?? 'Yak could not save this limit.'),
            onFinish: () => setIsSaving(false),
        });
    };

    const notNow = () => {
        dismiss();
        setIsHidden(true);
    };

    return (
        <div className={`content-enter flex flex-col gap-2.5 rounded-card border border-hair p-3.5 ${tone.surface}`} data-testid="capacity-suggestion" data-state={state}>
            <div className="flex items-baseline gap-2">
                <span className={`size-2 flex-none -translate-y-px rounded-full ${tone.dot}`} aria-hidden="true" />
                <span className="font-semibold">{title(suggestion)}</span>
            </div>
            <p>{explanation(suggestion, memoryFloorGb)}</p>

            {state !== 'wait' && totalSamples > 0 ? (
                <>
                    <div className="grid gap-3 sm:grid-cols-3">
                        <Meter label="Times at the limit" value={`${samplesAtLimit.toLocaleString('en')} of ${totalSamples.toLocaleString('en')} checks`} ratio={samplesAtLimit / totalSamples} barClassName="bg-muted" />
                        <Meter label="Peak memory at the limit" value={`${suggestion.memoryUsedGbAtPeak} of ${suggestion.memoryTotalGb} GB · ${percent(suggestion.memoryPeak)}%`} ratio={suggestion.memoryPeak} barClassName={usageTone(suggestion.memoryPeak)} />
                        <Meter label="Peak CPU at the limit" value={`${percent(suggestion.cpuPeak)}% of ${suggestion.cores} ${suggestion.cores === 1 ? 'core' : 'cores'}`} ratio={suggestion.cpuPeak} barClassName={usageTone(suggestion.cpuPeak)} />
                    </div>
                    <CapacityChart suggestion={suggestion} />
                </>
            ) : null}

            {canChange ? (
                <div className="flex flex-wrap gap-1.5">
                    <Button variant="primary" pending={isSaving} onClick={apply} data-testid="capacity-apply">
                        {state === 'up' ? 'Raise' : 'Lower'} the limit to {suggested}
                    </Button>
                    <Button variant="secondary" onClick={notNow} disabled={isSaving}>Not now</Button>
                </div>
            ) : null}
            {error ? <p role="alert" className="text-[12px] text-fail">{error}</p> : null}

            <Disclosure label="How Yak works this out">
                <ol className="mt-1.5 text-[12px] text-muted flex list-decimal flex-col gap-0.5 pl-[18px]">
                    <li>Every 5 minutes, Yak records the number of awake sandboxes next to the {suggestion.servers === undefined ? 'server' : 'main server'}&rsquo;s memory and CPU use.</li>
                    <li>It looks only at the checks from the last 7 days where the number reached the limit.</li>
                    <li>It takes the highest memory and CPU use from those checks.</li>
                    <li>If both stay under 50%, it suggests a limit that would bring the higher of the two to about 70%, at most double the current limit.</li>
                    <li>If either goes over 90%, or Yak had to stop a sandbox to keep memory free, it suggests a lower limit in the same way.</li>
                </ol>
            </Disclosure>
        </div>
    );
}

export function CapacitySuggestionSkeleton() {
    return (
        <div className="flex flex-col gap-3 rounded-card border border-hair bg-panel p-3.5" aria-busy="true" aria-label="Checking the last 7 days" data-testid="capacity-suggestion-loading">
            <div className="h-4 w-1/2 animate-pulse rounded bg-panel-2" />
            <div className="h-3 w-full animate-pulse rounded bg-panel-2" />
            <div className="h-3 w-3/4 animate-pulse rounded bg-panel-2" />
        </div>
    );
}
