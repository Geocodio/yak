import { Files, MessagesSquare } from 'lucide-react';
import { useThreadProjectData } from '@/components/projects/thread/useThreadProject';

/** What of a thread in a project goes to the computer, and what does not. */
export function TeleportProjectFiles() {
    const data = useThreadProjectData();

    if (data?.current == null) {
        return null;
    }

    const others = Math.max((data.position?.total ?? 1) - 1, 0);

    return (
        <dl className="m-0 grid grid-cols-[auto_auto_minmax(0,1fr)] items-start gap-x-3 gap-y-2.5" data-testid="teleport-project">
            <MessagesSquare size={15} className="mt-0.5 text-muted" aria-hidden />
            <dt className="font-medium">Goes along</dt>
            <dd className="m-0 text-muted">The conversation and the branch</dd>
            <Files size={15} className="mt-0.5 text-muted" aria-hidden />
            <dt className="font-medium">Stays on Yak</dt>
            <dd className="m-0 text-muted">The files of {data.current.name}{others > 0 && ` and ${others} other ${others === 1 ? 'thread' : 'threads'}`}</dd>
        </dl>
    );
}
