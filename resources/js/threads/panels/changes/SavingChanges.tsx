import type { ReactNode } from 'react';
import { useNow } from '@/components/activity/Elapsed';
import { savingWait } from '@/components/threads/composer/saving';

function SlowPill({ children }: { children: ReactNode }) {
    return (
        <span className="inline-flex items-center gap-2 rounded-full bg-warn-soft px-3 py-1 text-[12px] font-medium text-body">
            <span className="activity-pulse size-2 shrink-0 rounded-full bg-warn" aria-hidden />
            <span>{children}</span>
        </span>
    );
}

/** In place of "No changes yet" while the files of the last turn are not stored. `whileFast` replaces it in the first minute. */
export function SavingEmpty({ since, whileFast = null }: { since: string; whileFast?: ReactNode }) {
    const { isSlow, waited } = savingWait(since, useNow());

    if (!isSlow && whileFast !== null) {
        return whileFast;
    }

    return (
        <div className="flex w-full max-w-[380px] flex-col items-center gap-1.5 text-center" data-testid="changes-saving">
            <span className="mb-2">
                {isSlow ? (
                    <SlowPill>
                        Not saved yet · <span className="tnum">{waited}</span>
                    </SlowPill>
                ) : (
                    <span className="inline-flex items-center gap-2 rounded-full bg-accent-soft px-3 py-1 text-[12px] font-medium text-accent-text">
                        <span className="activity-pulse size-2 rounded-full bg-accent" aria-hidden />
                        Saving the changes
                    </span>
                )}
            </span>
            <p className="text-[14px] font-medium text-body">{isSlow ? 'The changes wait to be saved' : 'The turn is done'}</p>
            <p className="text-[12.5px] text-muted">{isSlow ? 'Yak is busy. The files are safe in the sandbox and show up here by themselves.' : 'The files Yak changed show up here in a moment.'}</p>
        </div>
    );
}

/** Above the files of an earlier turn, once saving those of the last one takes longer than a minute. */
export function SavingNote({ since }: { since: string }) {
    const { isSlow, waited } = savingWait(since, useNow());

    return isSlow ? (
        <div className="shrink-0 border-b border-hair px-3 py-2" data-testid="changes-saving-note">
            <SlowPill>
                Changes of the last turn not saved yet · <span className="tnum">{waited}</span>
            </SlowPill>
        </div>
    ) : null;
}
