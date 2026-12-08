import { PersonAvatar } from '@/components/threads/environment/PersonAvatar';
import type { ThreadEventDataMap } from '@/types/thread-events';
import { waitedSentence } from '@/threads/queue/queueLabels';
import { actionSentence } from './actionSentence';
import { Timestamp } from './Timestamp';

type Action = ThreadEventDataMap['action'];

/** Who stopped Claude or changed the queue, as one quiet centred line. */
export function ActionRow({ action, at }: { action: Action; at: string }) {
    const isHandover = action.kind === 'queue.started';

    return (
        <div className="flex items-center justify-center gap-1.5 text-[12px] text-muted" data-testid="thread-action">
            <PersonAvatar name={action.actor.name} avatarUrl={action.actor.avatarUrl} size={16} colour={action.actor.colour} initials={action.actor.initials} />
            {isHandover ? (
                <span data-testid="thread-handover">
                    Now working for <span className="font-semibold">{action.actor.firstName}</span> · {waitedSentence(action.waitedSeconds ?? 0)}
                    {action.text && ` · ${action.text}`}
                </span>
            ) : (
                <span>
                    <span className="font-semibold">{action.actor.firstName}</span> {actionSentence(action)}
                </span>
            )}
            <Timestamp at={at} className="text-faint" />
        </div>
    );
}
