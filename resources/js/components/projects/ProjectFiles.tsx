import { Badge, Button, Menu, Spinner, cn } from '@geocodio/console-ui';
import { router, usePage } from '@inertiajs/react';
import { Download, Ellipsis, File as FileIcon, FileSpreadsheet, FileText, FileVideo, Map as MapIcon, Plus, Trash2, Upload } from 'lucide-react';
import { useEffect, useRef, useState, type DragEvent } from 'react';
import { dayOf } from '@/components/projects/threadsOfProject';
import { formatBytes } from '@/lib/format';
import { refreshThreadList } from '@/lib/threadStar';
import { useRouterAction } from '@/lib/useRouterAction';
import { roadmap } from '@/routes/projects';
import { destroy, store } from '@/routes/projects/files';
import type { ProjectFile, ProjectFileRef, ProjectPage } from '@/types/projects';
import type { SharedProps } from '@/types/shared';

/** The page is drawn at this size and scaled down, so the small picture looks like the page. */
const PAGE = { width: 1200, height: 750 };

/** The small picture of a project file: the picture or the page itself in a frame that may do nothing, else an icon. */
export function ProjectFilePicture({ file, width, className }: { file: ProjectFileRef; width: number; className?: string }) {
    const box = useRef<HTMLSpanElement>(null);
    const [isSeen, setIsSeen] = useState(false);
    const Icon = file.kind === 'csv' ? FileSpreadsheet : file.kind === 'video' ? FileVideo : file.kind === 'file' ? FileIcon : FileText;

    useEffect(() => {
        const observer = new IntersectionObserver(([entry]) => setIsSeen(entry.isIntersecting));
        observer.observe(box.current!);

        return () => observer.disconnect();
    }, []);

    return (
        <span ref={box} aria-hidden inert className={cn('pointer-events-none relative flex aspect-[8/5] shrink-0 items-center justify-center overflow-hidden rounded-[8px] border border-hair bg-panel-2 text-muted', className)} style={{ width }}>
            {file.kind === 'image' ? (
                <img src={file.url} alt="" loading="lazy" className="size-full object-cover" />
            ) : file.kind === 'report' && isSeen ? (
                <iframe src={file.url} sandbox="" loading="lazy" tabIndex={-1} title="" className="absolute top-0 left-0 origin-top-left border-0 bg-white" style={{ ...PAGE, transform: `scale(${width / PAGE.width})` }} />
            ) : (
                <Icon size={width > 60 ? 20 : 14} />
            )}
        </span>
    );
}

function FileCard({ file, projectId }: { file: ProjectFile; projectId: string }) {
    const { run, isPending } = useRouterAction();
    const remove = () => run('remove', 'delete', destroy.url({ project: projectId, file: file.id }), {}, { onSuccess: refreshThreadList });

    return (
        <li className={cn('group/file relative min-w-0', isPending('remove') && 'opacity-50')} data-testid={`project-file-${file.id}`}>
            <a href={file.url} target="_blank" rel="noreferrer" className="block rounded-[8px] text-body" title={file.fromTitle === null ? file.name : `${file.name}, from ${file.fromTitle}`}>
                <ProjectFilePicture file={file} width={131} className="!w-full" />
                <span className="mt-1.5 block truncate text-[13px] font-medium">{file.name}</span>
                <span className="flex items-center gap-1.5 text-[12px] text-muted">{dayOf(file.updatedAt)}{file.isSecondVersion && <Badge tone="warn">Second version</Badge>}</span>
            </a>
            <Menu
                trigger={<Ellipsis size={14} aria-hidden />}
                aria-label={`More for ${file.name}`}
                align="end"
                className="absolute top-1.5 right-1.5 flex size-7 cursor-pointer items-center justify-center rounded-control border border-hair bg-panel text-muted opacity-0 group-hover/file:opacity-100 hover:text-body focus-visible:opacity-100 data-[popup-open]:opacity-100 pointer-coarse:size-9 pointer-coarse:opacity-100"
                items={[
                    { key: 'download', label: 'Download', icon: <Download size={14} />, onSelect: () => window.location.assign(`${file.url}${file.url.includes('?') ? '&' : '?'}download=1`), testId: 'project-file-download' },
                    { key: 'remove', label: 'Take out of the project', icon: <Trash2 size={14} />, danger: true, onSelect: remove, testId: 'project-file-remove' },
                ]}
            />
        </li>
    );
}

const isRoadmap = (file: ProjectFile): boolean => /^roadmap.*\.html$/i.test(file.name);

/** The files that every thread of the project can read. A person adds one here; Claude adds one when the others need it. */
export function ProjectFiles({ page, isEmpty }: { page: ProjectPage; isEmpty: boolean }) {
    const { project, files, hiddenFileCount } = page;
    const { attachmentLimits } = usePage<SharedProps>().props;
    const { run, isPending } = useRouterAction();
    const input = useRef<HTMLInputElement>(null);
    const [isDropping, setIsDropping] = useState(false);
    const [isUploading, setIsUploading] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const canAdd = !project.isClosed;

    const add = (list: FileList | null) => {
        const picked = Array.from(list ?? []);
        const tooLarge = picked.find((file) => file.size > attachmentLimits.maxFileBytes);
        setError(null);
        if (picked.length === 0 || isUploading) {
            return;
        }
        if (picked.length > attachmentLimits.maxFiles || tooLarge !== undefined) {
            setError(tooLarge === undefined ? `Add up to ${attachmentLimits.maxFiles} files at a time.` : `${tooLarge.name} is larger than ${formatBytes(attachmentLimits.maxFileBytes)}.`);

            return;
        }
        router.post(store.url(project.id), { files: picked }, {
            forceFormData: true,
            preserveScroll: true,
            onStart: () => setIsUploading(true),
            onError: (errors) => setError(Object.values(errors)[0] ?? 'The files did not arrive. Try again.'),
            onFinish: () => setIsUploading(false),
        });
    };
    const isDraggingFiles = (event: DragEvent) => canAdd && event.dataTransfer.types.includes('Files');
    const pick = () => input.current?.click();
    const hasRoadmap = files.some(isRoadmap);

    return (
        <section
            aria-label="Files"
            className={cn('relative rounded-card', isDropping && 'outline-2 outline-offset-8 outline-accent outline-dashed')}
            onDragOver={(event) => { if (isDraggingFiles(event)) { event.preventDefault(); setIsDropping(true); } }}
            onDragLeave={(event) => { if (!event.currentTarget.contains(event.relatedTarget as Node | null)) { setIsDropping(false); } }}
            onDrop={(event) => { if (isDraggingFiles(event)) { event.preventDefault(); setIsDropping(false); add(event.dataTransfer.files); } }}
            data-testid="project-files"
        >
            <div className="mb-2 flex min-h-7 items-center justify-between gap-2">
                <h2 className="m-0 text-[14.5px] font-semibold text-body">{isEmpty && files.length === 0 ? 'Add what they need' : 'Files'}</h2>
                {canAdd && files.length > 0 && <Button variant="tertiary" icon={<Plus size={13} aria-hidden />} pending={isUploading} onClick={pick} className="-mr-2 max-sm:h-11" data-testid="project-file-add">Add</Button>}
            </div>
            <input ref={input} type="file" multiple className="hidden" onChange={(event) => { add(event.target.files); event.target.value = ''; }} aria-label="Add files to the project" data-testid="project-file-input" />
            {files.length > 0 ? (
                <ul className="m-0 grid list-none grid-cols-2 gap-x-3 gap-y-3.5 p-0 max-lg:grid-cols-[repeat(auto-fill,minmax(131px,1fr))]">{files.map((file) => <FileCard key={file.id} file={file} projectId={project.id} />)}</ul>
            ) : canAdd ? (
                <button type="button" onClick={pick} disabled={isUploading} className="flex h-[76px] w-full cursor-pointer items-center justify-center gap-2.5 rounded-card border border-dashed border-hair-strong text-[13px] text-muted hover:bg-panel-2 hover:text-body" data-testid="project-file-drop">
                    {isUploading ? <><Spinner size="sm" />Adding</> : <><Upload size={16} aria-hidden />Drop files here</>}
                </button>
            ) : (
                <p className="m-0 text-[13px] text-muted">No files.</p>
            )}
            {error !== null && <p role="alert" className="mt-2 mb-0 text-[12.5px] text-fail" data-testid="project-file-error">{error}</p>}
            {hiddenFileCount > 0 && <p className="mt-2.5 mb-0 text-[12.5px] text-muted" data-testid="project-hidden-files">{hiddenFileCount === 1 ? '1 more file comes from a thread' : `${hiddenFileCount} more files come from threads`} that you cannot open.</p>}
            {canAdd && !isEmpty && (
                <button type="button" disabled={isPending('roadmap')} onClick={() => run('roadmap', 'post', roadmap.url(project.id), {}, { onSuccess: refreshThreadList })} className="mt-2.5 inline-flex min-h-8 cursor-pointer items-center gap-2 rounded-control text-[13px] text-muted hover:text-body disabled:opacity-60 max-sm:min-h-11" data-testid="project-roadmap">
                    <MapIcon size={14} aria-hidden />{hasRoadmap ? 'Bring the roadmap up to date' : 'Ask for a roadmap'}
                </button>
            )}
        </section>
    );
}
