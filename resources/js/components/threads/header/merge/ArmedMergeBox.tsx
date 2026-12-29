import { cn, toast } from '@geocodio/console-ui';
import { CircleCheck, CirclePause, Clock, GitMerge, X } from 'lucide-react';
import { useState, type ReactNode } from 'react';
import type { ArmedMerge } from '@/types/thread-pull-requests';
import { armedActions, armedBody, armedTitle, mergeAnywayHead, type ArmedAction, type ArmedTone } from './armedMerge';
import { addressArmedMerge, armMerge, cancelArmedMerge, cancelOutsideMerge, mergeOutsideAnyway } from './armedMergeRequests';
import { ActionButton, Spinner } from './ui';

const TONE_BOX: Record<ArmedTone, string> = {
    info: 'border-info/30 bg-info-soft',
    warn: 'border-warn/40 bg-warn-soft',
    fail: 'border-fail/35 bg-fail-soft',
    merged: 'border-merged/35 bg-merged-soft',
    muted: 'border-hair-strong bg-panel-2',
};

const TONE_ICON: Record<ArmedTone, ReactNode> = {
    info: <Clock size={14} strokeWidth={2.2} aria-hidden className="text-info" />,
    warn: <CirclePause size={14} strokeWidth={2.2} aria-hidden className="text-warn" />,
    fail: <X size={14} strokeWidth={2.6} aria-hidden className="text-fail" />,
    merged: <GitMerge size={14} strokeWidth={2.2} aria-hidden className="text-merged" />,
    muted: <CircleCheck size={14} strokeWidth={2.2} aria-hidden className="text-muted" />,
};

const ACTION_VARIANT: Record<ArmedAction['key'], 'default' | 'accent' | 'go' | 'primary'> = { cancel: 'default', address: 'accent', merge_anyway: 'go' };

/**
 * One armed merge: what Yak waits for or why it stopped, and the person's choices. The PR menu and the card in the
 * thread show the same box; every change comes back through the thread's `armed_merge` event or the menu's reload.
 */
export function ArmedMergeBox({ armed, threadId, canAct, onChanged, extra, className }: { armed: ArmedMerge; threadId: string; canAct: boolean; onChanged?: () => void; extra?: ReactNode; className?: string }) {
    const [busy, setBusy] = useState<ArmedAction['key'] | null>(null);
    const { tone, title } = armedTitle(armed);
    const actions = canAct ? armedActions(armed) : [];
    const detail = armed.detail ?? {};
    const hasQuote = armed.state === 'paused' && armed.reason !== 'commit' && (detail.excerpt ?? '') !== '';
    const primary = armed.state === 'held' && armed.reason !== 'draft' ? 'primary' : null;

    const request = (action: ArmedAction['key']): Promise<ArmedMerge> => {
        if (action === 'cancel') {
            return armed.isOutside === true ? cancelOutsideMerge(threadId, armed.id) : cancelArmedMerge(threadId, armed.rowId);
        }

        if (action === 'address') {
            return addressArmedMerge(threadId, armed.rowId);
        }

        const head = mergeAnywayHead(armed);

        if (head === null) {
            return Promise.reject(new Error('Yak does not know the new commit yet.'));
        }

        return armed.isOutside === true ? mergeOutsideAnyway(threadId, armed.id, head) : armMerge(threadId, armed.rowId, head, armed.method, false, armed.keepsOpen);
    };

    const run = (action: ArmedAction['key']) => {

        setBusy(action);
        request(action)
            .then(() => onChanged?.())
            .catch((caught: unknown) => toast.error('Could not do that', { description: caught instanceof Error ? caught.message : 'Try again in a moment.' }))
            .finally(() => setBusy(null));
    };

    return (
        <div className={cn('flex flex-col gap-1.5 rounded-[8px] border px-3 py-2.5', TONE_BOX[tone], className)} data-testid="armed-merge" data-state={armed.state} data-reason={armed.reason ?? ''}>
            <div className="flex items-start gap-[7px] text-[12.5px] leading-[18px] font-semibold text-body">
                <span className="mt-0.5 shrink-0">{TONE_ICON[tone]}</span>
                <span className="min-w-0 flex-1">{title}</span>
            </div>
            <p className="m-0 pl-[21px] text-[11.5px] leading-[17px] text-muted" data-testid="armed-merge-body">
                {armedBody(armed)}
            </p>
            {hasQuote && (
                <blockquote className="m-0 ml-[21px] rounded-r-[6px] border-l-[3px] border-hair-strong bg-panel/70 px-2.5 py-1.5 text-[12px] text-body" data-testid="armed-merge-quote">
                    <span className="font-semibold">{detail.author}</span> {armed.reason === 'review' ? 'reviewed' : 'commented'}
                    {(detail.count ?? 1) > 1 ? ` (and ${(detail.count ?? 1) - 1} more)` : ''}
                    <br />
                    {detail.url ? (
                        <a href={detail.url} target="_blank" rel="noreferrer" className="text-body">
                            {detail.excerpt}
                        </a>
                    ) : (
                        detail.excerpt
                    )}
                </blockquote>
            )}
            {(actions.length > 0 || extra !== undefined) && (
                <div className="flex flex-wrap gap-2 pt-0.5 pl-[21px]">
                    {actions.map((action) => (
                        <ActionButton key={action.key} size="sm" variant={action.key === 'address' && primary !== null ? 'primary' : ACTION_VARIANT[action.key]} disabled={busy !== null} onClick={() => run(action.key)} data-testid={`armed-merge-${action.key}`}>
                            {busy === action.key && <Spinner size={12} />}
                            {action.label}
                        </ActionButton>
                    ))}
                    {extra}
                </div>
            )}
        </div>
    );
}
