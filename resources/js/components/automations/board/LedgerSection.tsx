import { Button } from '@geocodio/console-ui';
import { router } from '@inertiajs/react';
import { ClipboardList, Undo2 } from 'lucide-react';
import { useState } from 'react';
import { PendingAction } from '@/components/async/PendingAction';
import { formatAgo } from '@/lib/format';
import { undo } from '@/routes/automations/effects';
import type { BoardEffect } from '@/types/automationBoard';
import { Alert, Chip, SectionHead } from './parts';

/** Everything the automation did outside itself, newest first. What can be undone has a button; a queued undo says it is working. */
export function LedgerSection({ automationId, effects }: { automationId: string; effects: BoardEffect[] }) {
    const [pendingId, setPendingId] = useState<number | null>(null);

    return (
        <section aria-labelledby="ledger-title" className="overflow-hidden rounded-card border border-hair-strong bg-panel shadow-card" data-testid="ledger">
            <div className="border-b border-hair px-4 py-3">
                <SectionHead id="ledger-title" icon={<ClipboardList size={15} aria-hidden />} title="What it did" />
                <p className="mt-0.5 text-[12.5px] text-muted">Every effect of a run outside its own thread is written down here. Merged or pushed work cannot be undone.</p>
            </div>
            {effects.length === 0 ? (
                <p className="px-4 py-6 text-center text-[13px] text-muted" data-testid="ledger-empty">Nothing yet. When a run starts a thread, labels a pull request or calls a connection, it shows here.</p>
            ) : (
                <ul>
                    {effects.map((effect) => {
                        const run = effect.undoRun;
                        const isWorking = run?.status === 'pending' || pendingId === effect.id;

                        return (
                            <li key={effect.id} className="flex flex-wrap items-start gap-x-3 gap-y-1.5 border-t border-hair px-4 py-2.5 first:border-t-0" data-testid="ledger-row">
                                <div className="min-w-0 flex-1 basis-64">
                                    <div className="flex flex-wrap items-center gap-2 text-[13px]">
                                        <span className="font-medium">{effect.label}</span>
                                        <span className="break-all font-mono text-[11.5px] text-muted">{effect.subject}</span>
                                        {effect.undoneAt !== null && <Chip tone="mute">Undone</Chip>}
                                    </div>
                                    {effect.summary !== null && <div className="text-[12.5px] text-muted">{effect.summary}</div>}
                                    <div className="text-[11.5px] text-faint">{formatAgo(effect.at)}</div>
                                    {run?.status === 'pending' && <div className="mt-1.5"><PendingAction run={run} status="Undoing it" /></div>}
                                    {run?.status === 'failed' && effect.undoneAt === null && <div className="mt-1.5"><Alert tone="fail" role="alert" title="It could not be undone">{run.message ?? 'Try again.'}</Alert></div>}
                                </div>
                                {effect.canUndo ? (
                                    <Button icon={<Undo2 size={13} />} pending={isWorking} onClick={() => { setPendingId(effect.id); router.post(undo.url({ automation: automationId, effect: effect.id }), {}, { preserveScroll: true, onFinish: () => setPendingId(null) }); }} data-testid="effect-undo">{run?.status === 'failed' ? 'Try again' : 'Undo'}</Button>
                                ) : effect.undoneAt === null && <span className="self-center text-[12px] text-faint">Cannot be undone</span>}
                            </li>
                        );
                    })}
                </ul>
            )}
        </section>
    );
}
