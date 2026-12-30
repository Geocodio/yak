import { Badge, Button } from '@geocodio/console-ui';
import { Link, router } from '@inertiajs/react';
import { Bookmark, ChevronRight, Files, X } from 'lucide-react';
import type { ReactNode } from 'react';
import { ProjectFilePicture } from '@/components/projects/ProjectFiles';
import { usedBy } from '@/components/projects/thread/usedBy';
import { useThreadProjectData } from '@/components/projects/thread/useThreadProject';
import { LinearDown } from '@/components/projects/LinearDown';
import { refreshThreadList } from '@/lib/threadStar';
import { useRouterAction } from '@/lib/useRouterAction';
import { show } from '@/routes/projects';
import { destroy } from '@/routes/projects/decisions';
import { linear as takeOverLinear } from '@/routes/threads/project';
import type { PanelProps } from '@/threads/panels';
import { OverviewGroup } from '@/threads/panels/environment/OverviewRow';
import type { ProjectDecision, ProjectFileRef } from '@/types/projects';

function FileRow({ file, children }: { file: ProjectFileRef; children: ReactNode }) {
    return (
        <li>
            <a href={file.url} target="_blank" rel="noreferrer" className="-mx-1.5 flex items-center gap-2.5 rounded-control px-1.5 py-1.5 hover:bg-panel-2" data-testid={`thread-project-file-${file.id}`}>
                <ProjectFilePicture file={file} width={44} className="rounded-[5px]" />
                <span className="min-w-0 flex-1">
                    <span className="block truncate text-[13px] text-body" title={file.name}>{file.name}</span>
                    <span className="block truncate text-[12px] text-muted">{children}</span>
                </span>
            </a>
        </li>
    );
}

/** The decisions that Claude follows in this thread, folded under their number. */
function Decisions({ decisions }: { decisions: ProjectDecision[] }) {
    return (
        <details className="group/decisions" data-testid="thread-project-decisions">
            <summary className="-mx-1.5 flex min-h-8 cursor-pointer list-none items-center gap-2.5 rounded-control px-1.5 text-[13px] text-body hover:bg-panel-2 max-sm:min-h-11 [&::-webkit-details-marker]:hidden">
                <Bookmark size={14} className="shrink-0 text-muted" aria-hidden />
                <span className="flex-1">{decisions.length} {decisions.length === 1 ? 'decision' : 'decisions'}</span>
                <ChevronRight size={14} className="shrink-0 text-muted transition-transform group-open/decisions:rotate-90 motion-reduce:transition-none" aria-hidden />
            </summary>
            <ul className="mt-1 mb-1 list-none space-y-1.5 pl-6 text-[12.5px] leading-[1.45] text-muted">{decisions.map((decision) => <li key={decision.id} className="break-words whitespace-pre-wrap">{decision.text}</li>)}</ul>
        </details>
    );
}

/** What the thread has from its project and what it gave to it, on top of the Overview rail. */
export function ThreadProjectGroup({ thread, canDrive }: PanelProps) {
    const data = useThreadProjectData();
    const { run, isPending } = useRouterAction();

    if (data === null) {
        return null;
    }

    const { current, offer, uses = [], gave = [], decisions = [], otherFileCount = 0, linearFailingSince = null } = data;

    if (current === null) {
        return offer === null ? null : (
            <OverviewGroup title="Project" testId="thread-project-offer">
                <p className="mt-0 mb-2 text-[13px] leading-[1.5] text-muted">{offer.issueKey} is in <strong className="font-semibold text-body">{offer.name}</strong> in Linear. Yak does not have that project yet.</p>
                <Button variant="secondary" pending={isPending('use')} onClick={() => run('use', 'post', takeOverLinear.url(thread.id), {}, { onSuccess: refreshThreadList })} className="max-sm:h-11" data-testid="thread-project-use-linear">Use it in Yak</Button>
            </OverviewGroup>
        );
    }

    const own = decisions.filter((decision) => decision.thread?.id === thread.id);
    const remove = (decision: ProjectDecision) => router.delete(destroy.url({ project: current.id, decision: decision.id }), { preserveScroll: true });

    return (
        <>
            {linearFailingSince !== null && <OverviewGroup testId="thread-project-linear-down"><LinearDown since={linearFailingSince} /></OverviewGroup>}
            {(uses.length > 0 || decisions.length > 0) && (
                <OverviewGroup title="Uses" testId="thread-project-uses">
                    {uses.length > 0 && (
                        <ul className="m-0 mb-1 list-none p-0">
                            {uses.map((file) => (
                                <FileRow key={file.id} file={file}>
                                    {file.hasFailed ? <span className="text-fail">Did not open</span> : file.hasNewVersion ? <><strong className="font-semibold text-accent-text">New version</strong>{file.fromTitle !== null && ` from ${file.fromTitle}`}</> : file.fromTitle === null ? 'From the project' : `From ${file.fromTitle}`}
                                </FileRow>
                            ))}
                        </ul>
                    )}
                    {decisions.length > 0 && <Decisions decisions={decisions} />}
                </OverviewGroup>
            )}
            {(gave.length > 0 || own.length > 0) && (
                <OverviewGroup title="Gave to the project" testId="thread-project-gave">
                    <ul className="m-0 list-none p-0">
                        {gave.map((file) => <FileRow key={file.id} file={file}>{usedBy(file)}</FileRow>)}
                        {own.map((decision) => (
                            <li key={decision.id} className="flex items-start gap-2.5 py-1 text-[13px] text-body">
                                <Bookmark size={14} className="mt-[3px] shrink-0 text-muted" aria-hidden />
                                <span className="min-w-0 flex-1 leading-5 break-words whitespace-pre-wrap">{decision.text}</span>
                                {canDrive && <button type="button" onClick={() => remove(decision)} aria-label={`Remove "${decision.text.slice(0, 80)}"`} title="Remove" className="-my-0.5 flex size-6 shrink-0 cursor-pointer items-center justify-center rounded-control text-muted hover:bg-panel-2 hover:text-body pointer-coarse:size-9" data-testid={`thread-decision-remove-${decision.id}`}><X size={13} aria-hidden /></button>}
                            </li>
                        ))}
                    </ul>
                </OverviewGroup>
            )}
            {otherFileCount > 0 && (
                <OverviewGroup testId="thread-project-more-files">
                    <Link href={show.url(current.id)} className="-mx-1.5 -my-1 flex min-h-8 items-center gap-2.5 rounded-control px-1.5 text-[13px] text-body hover:bg-panel-2 max-sm:min-h-11">
                        <Files size={14} className="shrink-0 text-muted" aria-hidden />
                        <span className="flex-1">{otherFileCount} {uses.length + gave.length > 0 ? 'more ' : ''}{otherFileCount === 1 ? 'file' : 'files'} in the project</span>
                        <ChevronRight size={14} className="shrink-0 text-muted" aria-hidden />
                    </Link>
                </OverviewGroup>
            )}
            {current.isClosed && <OverviewGroup testId="thread-project-closed"><p className="m-0 flex items-center gap-2 text-[13px] text-muted"><Badge tone="neutral">Closed</Badge>{current.name} is closed. This thread goes on.</p></OverviewGroup>}
        </>
    );
}
