import { Link } from '@inertiajs/react';
import { CircleCheck, FolderInput, Laptop, MessageSquare } from 'lucide-react';
import { ProjectFileAddedCard, UndoMove } from '@/components/projects/thread/ProjectActionParts';
import { PersonAvatar } from '@/components/threads/environment/PersonAvatar';
import type { ThreadEventDataMap } from '@/types/thread-events';
import { show } from '@/routes/threads';
import { waitedSentence } from '@/threads/queue/queueLabels';
import { actionSentence } from './actionSentence';
import { Timestamp } from './Timestamp';

const viaChip = 'inline-flex h-[18px] items-center gap-1 rounded-chip bg-panel-2 px-1.5 text-[11.5px] text-muted';

type Action = ThreadEventDataMap['action'];

/** The outcome of a fix that had nothing left to do: a result, not something a person did. */
function NoConflictsRow({ base, at }: { base: string | null; at: string }) {
    return (
        <div className="flex items-center justify-center gap-1.5 text-[12px] text-muted" data-testid="thread-action">
            <CircleCheck size={13} className="shrink-0 text-ok" aria-hidden />
            <span>No conflicts left with {base ?? 'the base branch'}</span>
            <Timestamp at={at} className="shrink-0 text-faint" />
        </div>
    );
}

/** A settings stop that a person ended: a result with who did it, on its own line. */
function SettingsResolvedRow({ action, at }: { action: Action; at: string }) {
    const isReset = action.kind === 'settings.reset';

    return (
        <div className="row-enter flex items-center gap-2 rounded-card border border-hair bg-panel px-3.5 py-2.5 text-[13px] text-body @min-[34rem]:ml-9" role="status" data-testid="settings-resolved">
            <CircleCheck size={16} className="shrink-0 text-ok" aria-hidden />
            <span className="min-w-0 flex-1 wrap-anywhere">
                {isReset ? 'Settings reset' : 'Settings change accepted'} by {action.actor.firstName}
                {isReset ? ' · fresh session' : action.text !== null && ` · ${action.text} allowed in this thread`}
            </span>
            <Timestamp at={at} className="shrink-0 text-[12px] text-muted" />
        </div>
    );
}

/** Who stopped Claude or changed the queue, as one quiet centred line. */
export function ActionRow({ action, at, isLastMove = false }: { action: Action; at: string; /** The newest move between projects: the one that Undo can take back. */ isLastMove?: boolean }) {
    const isHandover = action.kind === 'queue.started';

    if (action.kind === 'project.file-added') {
        return <ProjectFileAddedCard action={action} at={at} />;
    }

    if (action.kind === 'conflicts.none_left') {
        return <NoConflictsRow base={action.text} at={at} />;
    }

    if (action.kind === 'settings.reset' || action.kind === 'settings.accepted') {
        return <SettingsResolvedRow action={action} at={at} />;
    }

    return (
        <div className="flex items-center justify-center gap-1.5 text-[12px] text-muted" data-testid="thread-action">
            {action.actor.id === null && action.kind.startsWith('project.') ? <FolderInput size={14} className="shrink-0" aria-hidden /> : <PersonAvatar name={action.actor.name} avatarUrl={action.actor.avatarUrl} size={16} colour={action.actor.colour} initials={action.actor.initials} />}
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
            {action.via?.source === 'thread' && action.via.threadId && action.via.title ? (
                <Link href={show.url(action.via.threadId)} className={`${viaChip} hover:text-body`} title={`From the thread ${action.via.title}`} data-testid="action-via">
                    <MessageSquare size={12} aria-hidden="true" />
                    <span className="font-mono text-[11px]">{action.via.title}</span>
                </Link>
            ) : action.via?.source === 'thread' ? (
                <span className={viaChip} data-testid="action-via">
                    <MessageSquare size={12} aria-hidden="true" />
                    Private thread
                </span>
            ) : null}
            {action.via?.source === 'device' && (
                <span className={viaChip} title="Through Yak's tools in Claude Code" data-testid="action-via">
                    <Laptop size={12} aria-hidden="true" />
                    Claude Code
                </span>
            )}
            {isLastMove && <UndoMove />}
            <Timestamp at={at} className="shrink-0 text-faint" />
        </div>
    );
}
