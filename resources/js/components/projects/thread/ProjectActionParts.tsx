import { Button } from '@geocodio/console-ui';
import { FileText } from 'lucide-react';
import { ProjectFilePicture } from '@/components/projects/ProjectFiles';
import { ProjectMark } from '@/components/projects/ProjectMark';
import { usedBy } from '@/components/projects/thread/usedBy';
import { useThreadProjectData } from '@/components/projects/thread/useThreadProject';
import { useEmbed } from '@/embed/useEmbed';
import { refreshThreadList } from '@/lib/threadStar';
import { useRouterAction } from '@/lib/useRouterAction';
import { destroy } from '@/routes/projects/files';
import { undo } from '@/routes/projects/moves';
import type { ThreadEventDataMap } from '@/types/thread-events';

/** "Undo" on the line of the newest move, while the server can still take it back. */
export function UndoMove() {
    const lastMoveId = useThreadProjectData()?.lastMoveId ?? null;
    const { run, busy } = useRouterAction();
    const isEmbed = useEmbed() !== null;

    return lastMoveId === null || isEmbed ? null : (
        <button type="button" disabled={busy} onClick={() => run('undo', 'post', undo.url(lastMoveId), {}, { onSuccess: refreshThreadList })} className="cursor-pointer rounded-control px-1 font-medium text-accent-text hover:underline disabled:opacity-60 pointer-coarse:min-h-9" data-testid="thread-project-undo">Undo</button>
    );
}

/** Claude put a file of the thread into the project. While it is there, a person can take it out again. */
export function ProjectFileAddedCard({ action, at }: { action: ThreadEventDataMap['action']; at: string }) {
    const data = useThreadProjectData();
    const { run, isPending } = useRouterAction();
    const isEmbed = useEmbed() !== null;
    const project = data?.current?.name === action.from ? data?.current : null;
    const file = project == null ? undefined : data?.gave?.find((given) => given.name === action.text);

    if (project == null || file === undefined) {
        return (
            <p className="m-0 flex items-center justify-center gap-1.5 text-[12px] text-muted" data-testid="thread-action">
                <FileText size={13} className="shrink-0" aria-hidden />{action.actor.firstName} added {action.text ?? 'a file'} to {action.from ?? 'the project'}
            </p>
        );
    }

    return (
        <section aria-label={`${file.name} is in ${project.name}`} className="rounded-card border border-hair bg-panel px-3.5 py-3 @min-[34rem]:ml-9" data-testid="project-file-added" data-at={at}>
            <p className="m-0 mb-2.5 flex items-center gap-2 text-[13px] font-medium text-muted"><ProjectMark tone={project.tone} size={15} />Now in {project.name}</p>
            <div className="flex items-center gap-3">
                <ProjectFilePicture file={file} width={56} className="rounded-[6px]" />
                <div className="min-w-0 flex-1">
                    <a href={file.url} target="_blank" rel="noreferrer" className="block truncate text-[13.5px] font-medium text-body hover:underline">{file.name}</a>
                    <span className="block truncate text-[12.5px] text-muted">{usedBy(file)}</span>
                </div>
                {!isEmbed && <Button variant="tertiary" pending={isPending('out')} onClick={() => run('out', 'delete', destroy.url({ project: project.id, file: file.id }))} aria-label={`Take ${file.name} out of ${project.name}`} className="shrink-0 max-sm:h-11" data-testid="project-file-take-out">Take out</Button>}
            </div>
        </section>
    );
}
