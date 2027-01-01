import { Button } from '@geocodio/console-ui';
import { router } from '@inertiajs/react';
import { RotateCcw } from 'lucide-react';
import { useMemo, useState } from 'react';
import { formatWhen } from '@/lib/format';
import { restore } from '@/routes/automations/memory';
import type { AutomationBoardProps } from '@/types/automationBoard';
import { DiffChip, DiffView } from './DiffView';
import { SectionHead } from './parts';
import { runHeadline } from './runs.ts';
import { Fold } from '@/components/Fold';

type Entry = { key: string; at: string; who: string; text: string; before: string; after: string; restoreId: number | null };

/** Who changed the memory and how, newest first: every run that did, and every save of a person. */
export function MemoryLog({ automation, runs, edits, repository }: Pick<AutomationBoardProps, 'automation' | 'runs'> & { edits: AutomationBoardProps['memoryEdits']; repository: string }) {
    const [openKey, setOpenKey] = useState<string | null>(null);
    const entries = useMemo<Entry[]>(() => [
        ...runs.filter((run) => run.memory !== null && run.memory.before !== run.memory.after && (run.repository ?? repository) === repository).map((run): Entry => ({ key: `run-${run.id}`, at: run.at, who: 'A run', text: runHeadline(run), before: run.memory?.before ?? '', after: run.memory?.after ?? '', restoreId: run.memory?.seenId ?? null })),
        ...edits.filter((edit) => edit.repository === repository).map((edit): Entry => ({ key: `edit-${edit.number}`, at: edit.at, who: edit.by ?? 'A person', text: `${edit.by ?? 'A person'} edited the memory`, before: edit.before, after: edit.after, restoreId: edit.beforeId })),
    ].sort((a, b) => Date.parse(b.at) - Date.parse(a.at)).slice(0, 12), [runs, edits, repository]);

    if (entries.length === 0) {
        return null;
    }

    return (
        <section aria-labelledby="memory-log-title" className="overflow-hidden rounded-card border border-hair-strong bg-panel shadow-card" data-testid="memory-log">
            <div className="border-b border-hair px-4 py-3"><SectionHead id="memory-log-title" title="Changes to the memory">Newest first</SectionHead></div>
            <ul>
                {entries.map((entry) => (
                    <li key={entry.key} className="border-t border-hair px-4 py-2.5 first:border-t-0">
                        <div className="flex flex-wrap items-center gap-x-3 gap-y-1 text-[13px]">
                            <span className="w-24 shrink-0 text-[12px] text-muted">{formatWhen(entry.at)}</span>
                            <span className="min-w-0 flex-1 basis-48 break-words">{entry.text}</span>
                            <button type="button" aria-expanded={openKey === entry.key} onClick={() => setOpenKey(openKey === entry.key ? null : entry.key)} className="cursor-pointer rounded-chip bg-panel-2 px-1.5 py-0.5 text-[12px] font-medium hover:bg-panel-2/70">Memory <DiffChip before={entry.before} after={entry.after} /></button>
                        </div>
                        <Fold isOpen={openKey === entry.key}>
                            {openKey === entry.key && (
                                <div className="mt-2">
                                    <DiffView before={entry.before} after={entry.after} label={`What ${entry.who} changed`} />
                                    {automation.canEdit && entry.restoreId !== null && (
                                        <div className="mt-2 flex justify-end">
                                            <Button variant="tertiary" icon={<RotateCcw size={12} />} onClick={() => router.post(restore.url({ automation: automation.id, repository, memoryVersion: entry.restoreId as number }), {}, { preserveScroll: true })}>Restore the version before it</Button>
                                        </div>
                                    )}
                                </div>
                            )}
                        </Fold>
                    </li>
                ))}
            </ul>
        </section>
    );
}
