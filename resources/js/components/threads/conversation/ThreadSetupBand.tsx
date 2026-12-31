import { cn } from '@geocodio/console-ui';
import { Check, ChevronDown } from 'lucide-react';
import { useState } from 'react';
import { Fold } from '@/components/Fold';
import { TerrainWait } from '@/components/terrain/TerrainWait';
import { setupSeconds, type ThreadSetup } from './threadStart';

/**
 * The first setup of a thread under its request: the terrain band while the sandbox starts, the code is checked out
 * and Claude reads the request; once Claude answers, one "Ready" line that opens the steps again.
 */
export function ThreadSetupBand({ setup }: { setup: ThreadSetup }) {
    const [isOpen, setIsOpen] = useState(false);
    const isReady = setup.current === null;

    if (isReady && setup.readyMs === null) {
        return null;
    }

    const ready = isReady ? (
        <button type="button" onClick={() => setIsOpen((open) => !open)} aria-expanded={isOpen} className="terrain-fade flex h-9 min-w-0 cursor-pointer items-center gap-3 text-left text-[13px] text-muted" data-testid="thread-setup-ready">
            <span className="shrink-0 font-medium text-body">Ready in {setupSeconds(setup.readyMs ?? 0)}</span>
            <span className="truncate">{['Sandbox', setup.branch].filter(Boolean).join(' · ')}</span>
            <ChevronDown size={14} className={cn('shrink-0 text-faint transition-transform', isOpen && 'rotate-180')} aria-hidden />
        </button>
    ) : null;

    return (
        <div className="-my-2" data-testid="thread-setup">
            <TerrainWait steps={setup.steps} current={setup.current} since={setup.startedAt === null ? null : Date.parse(setup.startedAt)} ready={ready} testId="thread-setup-band" />
            <Fold isOpen={isReady && isOpen}>
                    <ul className="ml-10 flex flex-col gap-1 pb-1" data-testid="thread-setup-steps">
                        {setup.steps.map((step) => (
                            <li key={step.key} className="flex items-center gap-2.5 rounded-lg py-1 pr-2.5 pl-1 text-[13px] text-muted">
                                <span className="grid size-6 shrink-0 place-items-center rounded-[7px] bg-panel-2">
                                    <Check size={12} aria-hidden />
                                </span>
                                <span className="min-w-0 flex-1 truncate">{step.label}</span>
                                {step.durationMs !== null && <span className="tnum text-[12px] text-faint">{setupSeconds(step.durationMs)}</span>}
                            </li>
                        ))}
                    </ul>
            </Fold>
        </div>
    );
}
