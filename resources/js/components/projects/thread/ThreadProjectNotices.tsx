import { Button, Dialog, cn } from '@geocodio/console-ui';
import { FolderInput, RefreshCw } from 'lucide-react';
import { useState, type ReactNode } from 'react';
import { ProjectFilePicture } from '@/components/projects/ProjectFiles';
import { useThreadProjectData } from '@/components/projects/thread/useThreadProject';
import { useThreadRun } from '@/components/threads/actions/threadActionRuns';
import { refreshThreadList } from '@/lib/threadStar';
import { useRouterAction } from '@/lib/useRouterAction';
import { answer } from '@/routes/projects/moves';
import { store as sendMessage } from '@/routes/threads/messages';
import { retry as deliverAgain } from '@/routes/threads/project/files';
import type { UsedProjectFile } from '@/types/projects';

function Notice({ tone, picture, title, children, actions, testId }: { tone: 'info' | 'fail'; picture: ReactNode; title: ReactNode; children: ReactNode; actions: ReactNode; testId: string }) {
    return (
        <div role="status" className={cn('flex flex-wrap items-center gap-x-3.5 gap-y-2 rounded-card px-3 py-2.5 text-[13px]', tone === 'fail' ? 'bg-fail-soft' : 'bg-info-soft')} data-testid={testId}>
            {picture}
            <div className="min-w-0 flex-1 basis-52">
                <p className="m-0 break-words text-body">{title}</p>
                <p className="m-0 text-[12.5px] text-muted">{children}</p>
            </div>
            <div className="flex shrink-0 items-center gap-1.5 max-sm:[&_button]:h-11">{actions}</div>
        </div>
    );
}

/** The new version of a file, and the one that Claude read, one press apart. */
function WhatChanged({ file, onClose }: { file: UsedProjectFile; onClose: () => void }) {
    const [isNew, setIsNew] = useState(true);
    const url = isNew ? file.url : (file.readUrl ?? file.url);

    return (
        <Dialog open onOpenChange={onClose} title={file.name} width="w-[min(1100px,calc(100vw-32px))]" data-testid="project-file-changed">
            <div role="group" aria-label="Which version" className="mb-3 flex gap-1.5">
                {[true, false].map((isNewOne) => (
                    <button key={String(isNewOne)} type="button" aria-pressed={isNew === isNewOne} onClick={() => setIsNew(isNewOne)} className="h-8 cursor-pointer rounded-control border border-hair px-3 text-[13px] text-muted hover:text-body aria-pressed:border-hair-strong aria-pressed:bg-panel-2 aria-pressed:font-medium aria-pressed:text-body max-sm:h-11">
                        {isNewOne ? 'New version' : 'The one this thread read'}
                    </button>
                ))}
            </div>
            {file.kind === 'image'
                ? <img src={url} alt={file.name} className="mx-auto max-h-[65dvh] max-w-full rounded-control border border-hair" />
                : <iframe key={url} src={url} sandbox="allow-scripts" title={`${file.name}, ${isNew ? 'the new version' : 'the version this thread read'}`} className="h-[65dvh] w-full rounded-control border border-hair bg-white" />}
        </Dialog>
    );
}

/** What the project of the thread asks or tells, above the message box: the owner's question first, then files that failed or changed. */
export function ThreadProjectNotices({ threadId, canSend, canDrive }: { threadId: string; canSend: boolean; canDrive: boolean }) {
    const data = useThreadProjectData();
    const delivery = useThreadRun('project-files.deliver');
    const { run, isPending, busy } = useRouterAction();
    const [comparedId, setComparedId] = useState<string | null>(null);

    if (data === null) {
        return null;
    }

    const { question, uses = [] } = data;
    const failed = uses.filter((file) => file.hasFailed);
    // Claude knows about a version that lies in its sandbox already, so only one that is not there yet needs a word.
    const changed = uses.filter((file) => file.hasNewVersion && !file.isNewVersionDelivered && !file.hasFailed);
    const compared = uses.find((file) => file.id === comparedId);
    const names = (files: UsedProjectFile[]) => files.map((file) => file.name).join(', ');

    if (question === null && failed.length === 0 && changed.length === 0) {
        return null;
    }

    const reply = (allow: boolean) => run(allow ? 'allow' : 'keep', 'post', answer.url(question?.id ?? ''), { allow }, { onSuccess: refreshThreadList });

    return (
        <div className="mx-auto w-full max-w-[884px] shrink-0 px-4 pb-2 max-lg:px-3.5 lg:px-8">
            <div className="grid gap-2">
                {question !== null && (
                    <Notice
                        tone="info"
                        testId="thread-project-question"
                        picture={<FolderInput size={18} className="shrink-0 text-muted" aria-hidden />}
                        title={<><strong className="font-semibold">Move this private thread to {question.projectName}?</strong> {question.byName ?? 'Somebody'} moved {question.issueKey ?? 'its ticket'} there in Linear.</>}
                        actions={<><Button variant="tertiary" pending={isPending('keep')} disabled={busy} onClick={() => reply(false)} data-testid="thread-project-keep-private">Keep it private</Button><Button variant="secondary" pending={isPending('allow')} disabled={busy} onClick={() => reply(true)} data-testid="thread-project-allow">Move it</Button></>}
                    >
                        Everyone on the team sees the threads of a project. The ticket stays in {question.projectName} either way.
                    </Notice>
                )}
                {failed.length > 0 && (
                    <Notice
                        tone="fail"
                        testId="thread-project-file-failed"
                        picture={<ProjectFilePicture file={failed[0]} width={44} className="rounded-[5px]" />}
                        title={<strong className="font-semibold">{failed.length === 1 ? 'The file did not open.' : `${failed.length} files did not open.`}</strong>}
                        actions={canDrive && <Button variant="secondary" icon={<RefreshCw size={13} aria-hidden />} pending={isPending('retry') || delivery?.status === 'pending'} onClick={() => run('retry', 'post', deliverAgain.url(threadId))} data-testid="thread-project-file-retry">Try again</Button>}
                    >
                        {names(failed)}: the project still has {failed.length === 1 ? 'it' : 'them'}. The thread goes on without {failed.length === 1 ? 'it' : 'them'}.
                    </Notice>
                )}
                {changed.length > 0 && (
                    <Notice
                        tone="info"
                        testId="thread-project-file-changed"
                        picture={<ProjectFilePicture file={changed[0]} width={44} className="rounded-[5px]" />}
                        title={changed.length === 1 ? <><strong className="font-semibold">{changed[0].name}</strong> changed{changed[0].fromTitle === null ? ' in the project' : ` in "${changed[0].fromTitle}"`}.</> : <strong className="font-semibold">{changed.length} files of the project changed.</strong>}
                        actions={
                            <>
                                {changed.length === 1 && changed[0].readUrl !== null && <Button variant="tertiary" onClick={() => setComparedId(changed[0].id)} data-testid="thread-project-what-changed">What changed</Button>}
                                {canSend && <Button variant="secondary" pending={isPending('read')} disabled={busy} onClick={() => run('read', 'post', sendMessage.url(threadId), { message: `Read the new version of ${names(changed)} from the project, and go on with it.` })} data-testid="thread-project-read-now">Read it now</Button>}
                            </>
                        }
                    >
                        {changed.length > 1 && `${names(changed)}. `}Yak reads the new version with your next message.
                    </Notice>
                )}
            </div>
            {compared !== undefined && <WhatChanged file={compared} onClose={() => setComparedId(null)} />}
        </div>
    );
}
