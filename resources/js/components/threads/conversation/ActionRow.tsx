import { PersonAvatar } from '@/components/threads/environment/PersonAvatar';
import type { ThreadEventDataMap } from '@/types/thread-events';
import { actionSentence } from './actionSentence';

type Action = ThreadEventDataMap['action'];

/** Who stopped Claude or changed the queue, as one quiet centred line. */
export function ActionRow({ action, at }: { action: Action; at: string }) {
    const time = new Date(at).toLocaleTimeString([], { hour: 'numeric', minute: '2-digit' });

    return (
        <div className="flex items-center justify-center gap-1.5 text-[12px] text-muted" data-testid="thread-action">
            <PersonAvatar name={action.actor.name} avatarUrl={action.actor.avatarUrl} size={16} colour={action.actor.colour} initials={action.actor.initials} />
            <span>
                <span className="font-semibold">{action.actor.firstName}</span> {actionSentence(action)}
            </span>
            <span className="text-faint">{time}</span>
        </div>
    );
}
