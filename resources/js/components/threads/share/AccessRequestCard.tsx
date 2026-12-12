import { router } from '@inertiajs/react';
import { Button } from '@geocodio/console-ui';
import { Check, KeyRound } from 'lucide-react';
import { useState } from 'react';
import { PersonAvatar } from '@/components/threads/environment/PersonAvatar';
import { refreshThreadList } from '@/lib/threadStar';
import { approve, decline } from '@/routes/threads/access-requests';
import type { PersonRef } from '@/types/people';
import type { ThreadAccessRequests } from '@/types/thread-share';

type Decision = { id: number; action: 'approve' | 'decline' };

/** The owner's answer to teammates who ask to be let into this private thread. */
export function AccessRequestCard({ threadId, accessRequests }: { threadId: string; accessRequests: ThreadAccessRequests | null }) {
    const [pending, setPending] = useState<Decision | null>(null);
    const [given, setGiven] = useState<{ threadId: string; person: PersonRef } | null>(null);
    const requests = accessRequests?.requests ?? [];
    const secretFiles = accessRequests?.secretFiles ?? [];
    const lastGiven = given?.threadId === threadId ? given.person : null;

    if (requests.length === 0 && lastGiven === null) {
        return null;
    }

    const decide = (decision: Decision, person: PersonRef) => {
        const route = decision.action === 'approve' ? approve : decline;

        router.post(route.url({ thread: threadId, accessRequest: decision.id }), {}, {
            preserveScroll: true,
            preserveState: true,
            onStart: () => setPending(decision),
            onSuccess: () => {
                setGiven(decision.action === 'approve' ? { threadId, person } : null);
                refreshThreadList();
            },
            onFinish: () => setPending(null),
        });
    };

    return (
        <div className="flex max-h-[45dvh] shrink-0 flex-col gap-2 overflow-y-auto px-4 pt-3 sm:px-8" aria-live="polite">
            {lastGiven !== null && (
                <section data-testid="access-given" className="flex gap-3 rounded-card border border-hair-strong bg-panel p-3.5">
                    <span className="grid size-6 shrink-0 place-items-center rounded-pill bg-ok-soft text-ok" aria-hidden="true"><Check size={14} /></span>
                    <div className="min-w-0">
                        <h2 className="text-[13.5px] font-semibold">{lastGiven.name} can now work in this thread</h2>
                        <p className="mt-0.5 text-[12.5px] text-muted">You can remove {lastGiven.firstName} at any time from the list of people in the thread.</p>
                    </div>
                </section>
            )}
            {requests.map(({ id, person }) => (
                <section key={id} data-testid={`access-request-${id}`} className="flex gap-3 rounded-card border border-hair-strong bg-panel p-3.5">
                    <PersonAvatar name={person.name} avatarUrl={person.avatarUrl} size={24} />
                    <div className="min-w-0">
                        <h2 className="text-[13.5px] font-semibold">{person.name} asks for access to this thread</h2>
                        <p className="mt-0.5 max-w-[72ch] text-[12.5px] text-muted">
                            {person.firstName} could work in it like you: read everything, ask Claude, use the terminal, open a pull request, and close or delete it. Requests from {person.firstName} would use your Claude account.
                        </p>
                        {secretFiles.length > 0 && (
                            <p data-testid="access-request-secrets" className="mt-2.5 flex items-start gap-1.5 rounded-control bg-warn-soft px-2.5 py-2 text-[12.5px]">
                                <KeyRound size={14} className="mt-0.5 shrink-0 text-warn" aria-hidden="true" />
                                <span>
                                    Claude opened {secretFiles.map((file) => <code key={file} className="mx-0.5 break-all rounded bg-panel-2 px-1 font-mono text-[12px]">{file}</code>)}, which may hold secrets. {person.firstName} could read what Claude saw.
                                </span>
                            </p>
                        )}
                        <div className="mt-3 flex flex-wrap gap-2">
                            <Button variant="primary" disabled={pending !== null} pending={pending?.id === id && pending.action === 'approve'} onClick={() => decide({ id, action: 'approve' }, person)} data-testid={`access-approve-${id}`}>Give access</Button>
                            <Button variant="secondary" disabled={pending !== null} pending={pending?.id === id && pending.action === 'decline'} onClick={() => decide({ id, action: 'decline' }, person)} data-testid={`access-decline-${id}`}>Decline</Button>
                        </div>
                    </div>
                </section>
            ))}
        </div>
    );
}
