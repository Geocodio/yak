import { PersonAvatar } from '@/components/threads/environment/PersonAvatar';
import type { ThreadEventDataMap } from '@/types/thread-events';

type Action = ThreadEventDataMap['action'];

/** What the actor did, after their name. */
function sentence(action: Action): string {
    const owner = action.forPerson === null ? null : `${action.forPerson.firstName}'s`;

    switch (action.kind) {
        case 'turn.stopped':
            return 'stopped Claude';
        case 'queue.removed':
            return `removed ${owner ?? 'a'} waiting request`;
        case 'queue.steered':
            return `added ${owner ?? 'a'} waiting request to the current work`;
        case 'queue.queued':
            return `moved ${owner ?? 'a'} request back to the queue`;
    }
}

/** Who stopped Claude or changed the queue, as one quiet centred line. */
export function ActionRow({ action, at }: { action: Action; at: string }) {
    const time = new Date(at).toLocaleTimeString([], { hour: 'numeric', minute: '2-digit' });

    return (
        <div className="flex items-center justify-center gap-1.5 text-[12px] text-muted" data-testid="thread-action">
            <PersonAvatar name={action.actor.name} avatarUrl={action.actor.avatarUrl} size={16} colour={action.actor.colour} initials={action.actor.initials} />
            <span>
                <span className="font-semibold">{action.actor.firstName}</span> {sentence(action)}
            </span>
            <span className="text-faint">{time}</span>
        </div>
    );
}
