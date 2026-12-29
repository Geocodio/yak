import { Popover } from '@base-ui/react/popover';
import { cn } from '@geocodio/console-ui';
import { Link } from '@inertiajs/react';
import { ArrowDown, ArrowUp, ChevronDown, FolderInput } from 'lucide-react';
import { useState, type ReactNode } from 'react';
import { ProjectLink } from '@/components/projects/ProjectLink';
import { ProjectMark } from '@/components/projects/ProjectMark';
import { ThreadProjectMenu } from '@/components/projects/thread/ThreadProjectMenu';
import { useThreadProjectData } from '@/components/projects/thread/useThreadProject';
import { show } from '@/routes/threads';

const BUTTON = 'inline-flex h-6 shrink-0 cursor-pointer items-center justify-center rounded-control text-muted hover:bg-panel-2 hover:text-body data-[popup-open]:bg-panel-2 data-[popup-open]:text-body max-sm:h-9';

function Step({ to, label, icon: Icon }: { to: string | null; label: string; icon: typeof ArrowUp }) {
    return to === null
        ? <span className="inline-flex size-6 items-center justify-center text-muted opacity-40" aria-hidden><Icon size={14} /></span>
        : <Link href={show.url(to)} aria-label={label} title={label} className={cn(BUTTON, 'w-6')} data-testid={`thread-project-${label.startsWith('Next') ? 'next' : 'previous'}`}><Icon size={14} aria-hidden /></Link>;
}

/** The project above the title of the thread: its page, the menu that moves the thread, and the threads beside it. */
export function ThreadProjectLine({ threadId, title }: { threadId: string; title: string }) {
    const data = useThreadProjectData();
    const [isOpen, setIsOpen] = useState(false);

    if (data === null || (data.current === null && !data.canMove)) {
        return null;
    }

    const { current, canMove, position } = data;
    const menu = (trigger: ReactNode) => <ThreadProjectMenu threadId={threadId} title={title} current={current} open={isOpen} onOpenChange={setIsOpen} trigger={trigger} align="start" />;

    if (current === null) {
        return (
            <div className="flex shrink-0" data-testid="thread-project">
                {menu(<Popover.Trigger className={cn(BUTTON, '-ml-1.5 gap-1.5 px-1.5 text-[12.5px]')} data-testid="thread-project-add"><FolderInput size={14} aria-hidden />Add to a project</Popover.Trigger>)}
            </div>
        );
    }

    return (
        <nav aria-label="Project" className="flex min-w-0 items-center gap-0.5 text-[12.5px] sm:[@media(max-height:500px)]:max-w-1/2" data-testid="thread-project">
            <ProjectLink project={current} className="-ml-1 inline-flex h-6 min-w-0 items-center gap-1.5 rounded-control px-1 font-medium text-muted hover:text-body hover:underline max-sm:h-9" data-testid="thread-project-link">
                <ProjectMark tone={current.tone} size={14} />
                <span className="truncate">{current.name}</span>
                {current.isClosed && <span className="shrink-0 font-normal">(closed)</span>}
            </ProjectLink>
            {canMove && menu(<Popover.Trigger aria-label="Move to another project" title="Move to another project" className={cn(BUTTON, 'w-6 max-sm:w-9')} data-testid="thread-project-menu"><ChevronDown size={14} aria-hidden /></Popover.Trigger>)}
            {position != null && position.total > 1 && (
                <span className="flex shrink-0 items-center max-sm:hidden [@media(max-height:500px)]:hidden">
                    <Step to={position.previousId} label="Previous thread of the project" icon={ArrowUp} />
                    <Step to={position.nextId} label="Next thread of the project" icon={ArrowDown} />
                    <span className="tnum ml-1 text-[12px] text-muted">{position.index} of {position.total}</span>
                </span>
            )}
        </nav>
    );
}
