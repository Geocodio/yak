import { Button, cn, toast } from '@geocodio/console-ui';
import { LoaderCircle, RotateCw, Sparkles } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import { takeLatestVersionNote, useNewVersion } from '@/lib/useNewVersion';
import { useYakUpdating } from '@/lib/yakUpdating';
import { UpdatingCard } from './UpdatingCard';

const LEAVE_MS = 180;
const LATEST_TOAST_MS = 2400;

/**
 * Tells a person that Yak was updated under the open page, which no longer updates live until it reloads. Bottom right
 * above the toasts, and before that, while the deploy replaces Yak, that it is updating (`className` lifts it clear of a tab bar or composer); on a phone, at the top under the status bar.
 */
export function NewVersionCard({ className }: { className?: string }) {
    const { state, latest, later, reload } = useNewVersion();
    const updating = useYakUpdating();
    const [isLeaving, setIsLeaving] = useState(false);
    const shownAs = useRef<'card' | 'pill'>('card');
    const reloadButton = useRef<HTMLButtonElement>(null);
    const leaveTimer = useRef<number | undefined>(undefined);

    if (state === 'card' || state === 'pill') {
        shownAs.current = state;
    }

    useEffect(() => {
        if (takeLatestVersionNote()) {
            toast.success('You are on the latest version', { durationMs: LATEST_TOAST_MS });
        }

        return () => window.clearTimeout(leaveTimer.current);
    }, []);

    // The card takes the focus only from nobody: a person who is typing keeps their place. On a phone the focus would
    // only draw a ring at the top of the screen, so it stays where it is.
    useEffect(() => {
        const isPhone = window.matchMedia('(width < 40rem)').matches;

        if (state === 'card' && !isPhone && (document.activeElement === null || document.activeElement === document.body)) {
            reloadButton.current?.focus({ preventScroll: true });
        }
    }, [state]);

    const isShown = state !== 'none';
    const isReloading = state === 'reloading';
    const isPill = shownAs.current === 'pill';

    function foldAway(): void {
        setIsLeaving(true);
        leaveTimer.current = window.setTimeout(() => {
            setIsLeaving(false);
            later();
        }, LEAVE_MS);
    }

    return (
        <div
            role="status"
            aria-live="polite"
            data-testid="new-version"
            data-state={updating !== null ? 'updating' : isShown ? (isReloading ? 'reloading' : shownAs.current) : 'none'}
            className={cn(
                'fixed right-6 bottom-6 z-[60] flex justify-end [--new-version-rise:14px]',
                'max-sm:inset-x-3 max-sm:top-[calc(env(safe-area-inset-top)+0.75rem)] max-sm:bottom-auto max-sm:justify-center max-sm:[--new-version-rise:-14px]',
                className,
            )}
        >
            {updating !== null ? (
                <UpdatingCard updating={updating} />
            ) : !isShown ? null : isPill ? (
                <button
                    type="button"
                    data-testid="new-version-pill"
                    onClick={reload}
                    disabled={isReloading}
                    aria-label="A new version of Yak is ready. Reload"
                    className="inline-flex h-10 items-center gap-2.5 rounded-full border border-hair bg-panel py-0 pr-1.5 pl-3.5 text-[13px] font-medium text-body shadow-overlay transition-transform duration-200 ease-[cubic-bezier(.34,1.56,.64,1)] hover:-translate-y-px max-sm:h-12 motion-safe:animate-[new-version-pop_320ms_cubic-bezier(.34,1.56,.64,1)_both] motion-reduce:animate-[new-version-fade_200ms_both] motion-reduce:hover:translate-y-0"
                >
                    <span aria-hidden="true" className="relative size-2 shrink-0">
                        <span className="absolute inset-0 rounded-full bg-accent opacity-50 motion-safe:animate-[ping_2.4s_cubic-bezier(0,0,0.2,1)_infinite]" />
                        <span className="absolute inset-0 rounded-full bg-accent" />
                    </span>
                    <span>New version ready</span>
                    <span className="inline-flex h-7 items-center gap-1.5 rounded-full bg-accent-soft px-[11px] font-semibold text-accent-text max-sm:h-9">
                        {isReloading ? <LoaderCircle aria-hidden="true" className="size-[13px] motion-safe:animate-spin" strokeWidth={2.4} /> : <RotateCw aria-hidden="true" className="size-[13px]" strokeWidth={2.4} />}
                        Reload
                    </span>
                </button>
            ) : (
                <div
                    data-testid="new-version-card"
                    className={cn(
                        'flex w-[360px] flex-col gap-3 rounded-xl border border-hair bg-panel p-4 text-body shadow-overlay max-sm:w-full',
                        isLeaving
                            ? 'motion-safe:animate-[new-version-out_180ms_ease-in_both] motion-reduce:animate-[new-version-fade_180ms_reverse_both]'
                            : 'motion-safe:animate-[new-version-in_420ms_cubic-bezier(.16,1,.3,1)_both] motion-reduce:animate-[new-version-fade_200ms_both]',
                    )}
                >
                    <div className="flex items-start gap-3">
                        <span aria-hidden="true" className="flex size-8 shrink-0 items-center justify-center rounded-lg bg-accent-soft text-accent-text motion-safe:animate-[new-version-sparkle_700ms_160ms_cubic-bezier(.34,1.56,.64,1)_both]">
                            <Sparkles className="size-[17px]" />
                        </span>
                        <div className="flex min-w-0 flex-col gap-[3px] pt-px">
                            <span className="text-sm leading-[1.35] font-semibold">A new version of Yak is ready</span>
                            <span className="text-[13px] leading-normal text-muted">This page won't update until you reload.</span>
                        </div>
                    </div>
                    {latest !== null && (
                        <div data-testid="new-version-latest" className="ml-11 flex items-baseline gap-2 border-t border-hair pt-2.5 text-xs leading-[1.45] text-muted">
                            <span className="shrink-0 font-semibold text-body">New</span>
                            <span className="flex min-w-0 flex-wrap items-baseline gap-x-2">
                                <span>{latest.title}</span>
                                <a href={latest.url} className="whitespace-nowrap text-accent-text underline-offset-[3px] hover:underline">
                                    See what's new
                                </a>
                            </span>
                        </div>
                    )}
                    <div className="flex justify-end gap-2">
                        <Button variant="tertiary" data-testid="new-version-later" onClick={foldAway} disabled={isReloading || isLeaving} className="h-[34px] px-3 max-sm:h-11">
                            Later
                        </Button>
                        <Button
                            ref={reloadButton}
                            variant="primary"
                            data-testid="new-version-reload"
                            onClick={reload}
                            aria-disabled={isReloading}
                            className="group h-[34px] min-w-28 max-sm:h-11"
                            icon={
                                isReloading ? (
                                    <LoaderCircle className="motion-safe:animate-spin" strokeWidth={2.4} />
                                ) : (
                                    <RotateCw className="transition-transform duration-300 ease-[cubic-bezier(.34,1.56,.64,1)] motion-safe:group-hover:rotate-90" strokeWidth={2.4} />
                                )
                            }
                        >
                            {isReloading ? 'Reloading…' : 'Reload'}
                        </Button>
                    </div>
                </div>
            )}
        </div>
    );
}
