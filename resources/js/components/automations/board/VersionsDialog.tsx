import { Button, ConfirmDialog, Dialog } from '@geocodio/console-ui';
import { router } from '@inertiajs/react';
import { RotateCcw } from 'lucide-react';
import { useMemo, useState } from 'react';
import { formatWhen } from '@/lib/format';
import { restore } from '@/routes/automations/versions';
import type { BoardVersion } from '@/types/automationBoard';
import { DiffView } from './DiffView';
import { cardDiff } from './cardEdit.ts';
import { Chip } from './parts';

/** The versions of the card, newest first. Each opens to what it changed, and an older one can be made current again as a new version. */
export function VersionsDialog({ automationId, versions, canRestore, onClose }: { automationId: string; versions: BoardVersion[]; canRestore: boolean; onClose: () => void }) {
    const [openNumber, setOpenNumber] = useState<number | null>(versions[0]?.number ?? null);
    const [restoring, setRestoring] = useState<BoardVersion | null>(null);
    const [isRestoring, setIsRestoring] = useState(false);
    const byNumber = useMemo(() => new Map(versions.map((version) => [version.number, version])), [versions]);

    return (
        <>
            <Dialog open onOpenChange={(open) => !open && onClose()} title="Versions" description="Every save that changed the card made one. A run keeps the version it started on." width="w-[min(680px,100vw)]" footer={<Button onClick={onClose}>Close</Button>}>
                <div className="grid" data-testid="versions">
                    {versions.length === 0 && <p className="py-6 text-center text-[13px] text-muted">No version yet.</p>}
                    {versions.map((version) => {
                        const parent = version.parentNumber !== null ? byNumber.get(version.parentNumber) : byNumber.get(version.number - 1);
                        const changes = openNumber === version.number ? cardDiff(parent?.card ?? null, version.card) : [];

                        return (
                            <div key={version.id} className="border-t border-hair first:border-t-0" data-testid={`version-${version.number}`}>
                                <div className="flex flex-wrap items-center gap-x-2 gap-y-1 py-2.5 text-[13px]">
                                    <button type="button" aria-expanded={openNumber === version.number} onClick={() => setOpenNumber(openNumber === version.number ? null : version.number)} className="cursor-pointer font-semibold hover:underline">Version {version.number}</button>
                                    {version.isCurrent && <Chip tone="ok">Current</Chip>}
                                    <span className="text-muted">{version.by ?? (version.sourceRunId !== null ? 'an accepted suggestion' : 'Yak')}, {formatWhen(version.at)}</span>
                                    {canRestore && !version.isCurrent && <Button className="ml-auto" variant="tertiary" icon={<RotateCcw size={12} />} onClick={() => setRestoring(version)}>Restore</Button>}
                                </div>
                                {version.note !== null && <p className="-mt-1 pb-2 text-[12.5px] text-muted">{version.note}</p>}
                                {openNumber === version.number && (
                                    <div className="ab-rise grid gap-2.5 pb-3">
                                        {changes.length === 0 && <p className="text-[12.5px] text-muted">{parent === undefined ? 'The first version of the card.' : 'No setting differs from the version before.'}</p>}
                                        {changes.map((change) => change.isText ? (
                                            <div key={change.key}><div className="mb-1 text-[12px] font-semibold">{change.label}</div><DiffView before={change.before === 'none' ? '' : change.before} after={change.after === 'none' ? '' : change.after} label={`${change.label}, version ${version.number}`} /></div>
                                        ) : (
                                            <div key={change.key} className="grid grid-cols-[minmax(0,9rem)_1fr] gap-x-3 text-[12.5px]"><span className="font-semibold">{change.label}</span><span className="min-w-0 break-words"><span className="text-muted line-through decoration-fail/60">{change.before}</span>{' '}<span aria-hidden>→</span> {change.after}</span></div>
                                        ))}
                                    </div>
                                )}
                            </div>
                        );
                    })}
                </div>
            </Dialog>
            <ConfirmDialog
                open={restoring !== null}
                onOpenChange={(open) => !open && setRestoring(null)}
                title={`Restore version ${restoring?.number ?? ''}?`}
                body="The card goes back to how it was. That saves a new version; nothing is deleted. If it gives the automation more room than it has, it switches off until the person who turned it on agrees."
                confirmLabel="Restore"
                busy={isRestoring}
                onConfirm={() => {
                    if (restoring === null) {
                        return;
                    }
                    setIsRestoring(true);
                    router.post(restore.url({ automation: automationId, version: restoring.id }), {}, { preserveScroll: true, onFinish: () => { setIsRestoring(false); setRestoring(null); onClose(); } });
                }}
            />
        </>
    );
}
