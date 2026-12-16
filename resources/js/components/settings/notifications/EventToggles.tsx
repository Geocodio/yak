import { router } from '@inertiajs/react';
import { Toggle } from '@geocodio/console-ui';
import { useState } from 'react';
import { Card } from '@/components/accounts/AccountsSection';
import { preferences } from '@/routes/settings/notifications';
import type { PushEventKey } from '@/types/notifications';

const EVENTS: { key: PushEventKey; title: string; body: string }[] = [
    { key: 'needs_you', title: 'Needs you', body: 'Yak asks you something, or a thread cannot go on without you.' },
    { key: 'turn_finished', title: 'Turn finished', body: 'Yak finished while you were looking at something else.' },
    { key: 'stack_usage', title: 'High usage', body: 'One of your main threads used many turns, hours or sub-threads.' },
    { key: 'request_started', title: 'Your request started', body: 'Yak began something you had waiting in a thread with other people.' },
    { key: 'mention', title: 'Mentions', body: 'A teammate mentioned you in a comment.' },
    { key: 'decision', title: 'Decisions', body: 'Your work waits for a decision, or the team made one about it.' },
    { key: 'pull_request', title: 'Pull requests and checks', body: 'A pull request opened in a thread of yours, or its checks failed.' },
    { key: 'review_for_you', title: 'Review for you', body: 'A pull request is ready for your review.' },
    { key: 'ready_to_merge', title: 'Ready to merge', body: 'A pull request you own is approved and can merge.' },
    { key: 'merged', title: 'Merged', body: 'A pull request in one of your threads merged.' },
    { key: 'collecting_dust', title: 'Collecting dust', body: 'A thread of yours has gone quiet.' },
];

export function EventToggles({ events, isDisabled }: { events: Record<PushEventKey, boolean>; isDisabled: boolean }) {
    const [optimistic, setOptimistic] = useState<Record<PushEventKey, boolean>>(events);

    const change = (key: PushEventKey, value: boolean) => {
        const next = { ...optimistic, [key]: value };
        setOptimistic(next);
        router.put(preferences.url(), next, { preserveScroll: true, onError: () => setOptimistic(events) });
    };

    return (
        <Card className="divide-y divide-hair" data-testid="event-toggles">
            {EVENTS.map((event) => (
                <div key={event.key} className="flex items-start justify-between gap-4 px-4 py-3.5">
                    <div className="min-w-0">
                        <div className="text-[13px] font-medium">{event.title}</div>
                        <p className="mt-0.5 max-w-[520px] text-[12px] leading-snug text-muted">{event.body}</p>
                    </div>
                    <Toggle checked={optimistic[event.key]} onCheckedChange={(value) => change(event.key, value)} label={event.title} disabled={isDisabled} data-testid={`event-toggle-${event.key}`} />
                </div>
            ))}
        </Card>
    );
}
