import { Lock, Users } from 'lucide-react';
import { useState } from 'react';
import type { ThreadData } from '@/types/threads';
import { ShareThreadDialog } from './ShareThreadDialog';
import { SharedPeopleList } from './SharedPeopleList';

/** Who can work in the thread, as one line with the way to change it. */
export function VisibilityRow({ thread }: { thread: ThreadData }) {
    const [isOpen, setIsOpen] = useState(false);

    const isPrivate = thread.visibility === 'private' && thread.sharedWithCount === 0;
    const isTeam = thread.visibility === 'team';
    const label = isPrivate ? 'Private' : isTeam ? 'Shared with the team' : `Shared with ${thread.sharedWithCount} ${thread.sharedWithCount === 1 ? 'person' : 'people'}`;
    const sentence = isPrivate ? 'Only you can read this thread.' : isTeam ? 'Everyone on the team can work in this thread.' : 'The people below can work in this thread like you.';

    return (
        <>
            <div data-testid="environment-visibility">
                <div className="flex items-center gap-2 text-[13px] text-body">
                    {isPrivate ? <Lock size={14} className="shrink-0 text-muted" aria-hidden /> : <Users size={14} className="shrink-0 text-muted" aria-hidden />}
                    <span title={sentence} data-testid="visibility-row-state">{label}</span>
                    <button type="button" onClick={() => setIsOpen(true)} aria-label={isPrivate ? 'Share this thread' : 'Change who can work in this thread'} className="ml-auto cursor-pointer text-[12.5px] text-accent-text hover:underline max-lg:min-h-10" data-testid="visibility-row-share">
                        {isPrivate ? 'Share' : 'Change'}
                    </button>
                </div>
                <SharedPeopleList thread={thread} />
            </div>
            {isOpen && <ShareThreadDialog thread={thread} onClose={() => setIsOpen(false)} />}
        </>
    );
}
