import { Button } from '@geocodio/console-ui';
import { CloudUpload, Laptop } from 'lucide-react';
import { useState } from 'react';
import { QueuedMessages } from '@/components/shared/QueuedMessages';
import { formatTime } from '@/components/shell/formatTime';
import { ownerFirstName, ownerLabel } from '@/components/threads/teleport/ownerLabel';
import { TeleportFailure } from '@/components/threads/teleport/TeleportStatus';
import { useDocsUrl } from '@/lib/docsUrl';
import { destroy as destroyQueued, update as updateQueued } from '@/routes/threads/queued-messages';
import type { QueuedMessage } from '@/types/tasks';
import type { TeleportData } from '@/types/threads';

/** Stands in place of the message box while a computer has the thread: where it is, what waits for it, and the way back. */
export function TeleportCard({ threadId, teleport, queued, canDrive, onTeleport }: { threadId: string; teleport: TeleportData; queued: QueuedMessage[]; canDrive: boolean; onTeleport: () => void }) {
    const [editingQueuedId, setEditingQueuedId] = useState<number | null>(null);
    const teleportDocs = useDocsUrl('teleport/');
    const since = formatTime(teleport.since);
    const { viewerIsOwner, heldEvents } = teleport;
    const firstName = ownerFirstName(teleport);

    return (
        <div className="shrink-0 bg-app px-4 pt-1 pb-4 max-lg:border-t max-lg:border-hair max-lg:px-3.5 max-lg:pt-2.5 max-lg:pb-[max(1rem,env(safe-area-inset-bottom))] lg:px-8">
            <section aria-labelledby="teleport-card-title" className="mx-auto max-w-[820px] overflow-hidden rounded-card border border-hair bg-panel shadow-card" data-testid="teleport-card">
                <div className="flex flex-wrap items-center gap-x-3.5 gap-y-3 p-4">
                    <span className="grid size-10 shrink-0 place-items-center rounded-[10px] bg-brand-soft text-brand" aria-hidden="true">
                        <Laptop size={20} />
                    </span>
                    <div className="min-w-0 flex-1 basis-56">
                        <h2 id="teleport-card-title" className="text-[14px] font-semibold break-words text-body">
                            {viewerIsOwner ? `This thread is on ${ownerLabel(teleport)}` : `${teleport.ownerName ?? 'Its owner'} has this thread on their computer`}
                        </h2>
                        <p className="mt-0.5 text-[13px] text-muted">
                            {since && `Since ${since}. `}
                            {viewerIsOwner ? 'Keep going in Claude Code there. New work shows here after you teleport it back.' : `Only ${firstName} can teleport it back.`}
                        </p>
                    </div>
                    {viewerIsOwner && (
                        <Button variant="primary" className="max-sm:w-full max-sm:justify-center" icon={<CloudUpload size={14} />} onClick={onTeleport} data-testid="teleport-up-card">Teleport to Yak</Button>
                    )}
                </div>

                {teleport.failure !== null && <div className="px-4 pb-4"><TeleportFailure teleport={teleport} /></div>}

                {queued.length > 0 && (
                    <div className="border-t border-hair">
                        <h3 className="px-4 pt-3 pb-2 text-[12px] font-medium text-muted">Messages for Yak. They wait until the thread is back.</h3>
                        <QueuedMessages
                            messages={queued}
                            updateUrl={(message) => updateQueued.url({ thread: threadId, message: message.id })}
                            removeUrl={(message) => destroyQueued.url({ thread: threadId, message: message.id })}
                            canEdit={canDrive}
                            canSteerNow={false}
                            onEdit={(message) => setEditingQueuedId(message.id)}
                            inlineEditingId={editingQueuedId}
                            onInlineEditEnd={() => setEditingQueuedId(null)}
                            testId="thread-queued-messages"
                            className="max-h-40 overflow-y-auto rounded-none border-t border-b-0"
                        />
                    </div>
                )}

                {heldEvents.length > 0 && (
                    <div className="border-t border-hair" data-testid="held-events">
                        <h3 className="px-4 pt-3 text-[12px] font-medium text-muted">
                            {viewerIsOwner ? 'Waiting for you. Yak does not act on these while the thread is on your computer.' : `Waiting for ${firstName}. Yak does not act on these while the thread is on their computer.`}
                        </h3>
                        <ul className="max-h-[30vh] overflow-y-auto pb-1" tabIndex={0} aria-label="Held events">
                            {heldEvents.map((event) => (
                                <li key={event.id} className="flex items-baseline gap-2.5 px-4 py-2 text-[13px]" data-testid="held-event-card" data-tinted={event.isTinted}>
                                    <span className={`size-1.5 shrink-0 rounded-full ${event.isTinted ? 'bg-warn' : 'bg-idle'}`} aria-hidden="true" />
                                    <div className="min-w-0 flex-1">
                                        <p className="font-medium text-body">{event.title}</p>
                                        <p className="break-words text-muted">{event.summary}</p>
                                        {event.pullRequestUrl && (
                                            <a href={event.pullRequestUrl} className="text-accent-text hover:underline" target="_blank" rel="noreferrer">
                                                Open the pull request
                                            </a>
                                        )}
                                    </div>
                                    <span className="shrink-0 text-[12px] whitespace-nowrap text-muted">{formatTime(event.createdAt)}</span>
                                </li>
                            ))}
                        </ul>
                    </div>
                )}

                <div className="flex flex-wrap justify-between gap-x-4 gap-y-1 border-t border-hair px-4 py-2.5 text-[12px] text-muted">
                    <span>While it is there, you cannot message Yak or open a pull request here.</span>
                    <a href={teleportDocs} className="text-accent-text hover:underline" target="_blank" rel="noreferrer">How teleport works</a>
                </div>
            </section>
        </div>
    );
}
