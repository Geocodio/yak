import { Button, Dialog, cn } from '@geocodio/console-ui';
import { Link, usePage } from '@inertiajs/react';
import { ChevronRight, CircleCheck, FolderInput, Lock } from 'lucide-react';
import { useState, type ReactNode } from 'react';
import { dayOf, splitThreads, threadsToBringIn } from '@/components/projects/threadsOfProject';
import { ThreadStateIcon } from '@/components/shell/ThreadStateIcon';
import { threadLine } from '@/components/shell/threadLine';
import { stateOf } from '@/components/shell/threadStates';
import { shownThreadList } from '@/components/shell/useThreadList';
import { StateIcon } from '@/components/threads/board/StateIcon';
import { readableName } from '@/components/threads/conversation/stackLine';
import { refreshThreadList } from '@/lib/threadStar';
import { useRouterAction } from '@/lib/useRouterAction';
import { show } from '@/routes/threads';
import { store as answerQuestion } from '@/routes/threads/clarification-answers';
import { answer as answerReply } from '@/routes/threads/open-questions';
import { update as moveThread } from '@/routes/threads/project';
import type { ProjectAsk, ProjectPage, ProjectThreadRow } from '@/types/projects';
import type { SharedProps } from '@/types/shared';
import type { ThreadListRow } from '@/types/shell';

const FOLD = 'inline-flex min-h-8 cursor-pointer items-center gap-2 rounded-control text-[13px] text-muted hover:text-body max-sm:min-h-11';

/** The answers that a question offers, each one press. */
function Answers({ ask }: { ask: ProjectAsk }) {
    const { run, isPending, busy } = useRouterAction();
    const send = (option: string) => {
        const [url, data] = ask.kind === 'reply'
            ? [answerReply.url(ask.threadId), { answers: [option], id: ask.id }]
            : [answerQuestion.url(ask.threadId), { answers: { [ask.id]: { choices: [option], other: null } } }];
        run(option, 'post', url, data, { onSuccess: refreshThreadList });
    };

    return (
        <div role="group" aria-label={ask.text} className="mt-2 flex flex-wrap gap-2">
            {ask.options.map((option) => (
                <Button key={option} variant="secondary" pending={isPending(option)} disabled={busy} onClick={() => send(option)} className="h-auto min-h-7 max-w-full whitespace-normal text-left max-sm:min-h-11" data-testid="project-answer">{option}</Button>
            ))}
        </div>
    );
}

/** The parts of a thread with a plan board or several pull requests, folded under one line. */
function Parts({ row }: { row: ThreadListRow }) {
    const [isOpen, setIsOpen] = useState(false);
    const count = row.pullRequests.length;
    const parts = row.children.length > 0
        ? row.children.map((child) => ({ key: child.id, href: show.url(child.id), isOutside: false, icon: <StateIcon state={child.state ?? 'waiting'} size={15} />, name: child.name === undefined ? child.title : readableName(child.name), detail: child.stateText, repo: child.repo, number: child.pullRequests[0]?.number }))
        : row.pullRequests.map((pullRequest) => ({ key: pullRequest.url, href: pullRequest.url, isOutside: true, icon: <CircleCheck size={15} className="shrink-0 text-muted" aria-hidden />, name: `Pull request #${pullRequest.number}`, detail: undefined, repo: pullRequest.repo, number: undefined }));

    if (parts.length < 2) {
        return null;
    }

    return (
        <div className="mt-1">
            <button type="button" aria-expanded={isOpen} onClick={() => setIsOpen(!isOpen)} className={FOLD} data-testid={`project-parts-${row.id}`}>
                <ChevronRight size={14} aria-hidden className={cn('transition-transform motion-reduce:transition-none', isOpen && 'rotate-90')} />
                {count > 1 ? `${count} pull requests` : `${row.children.length} sub-threads`}
            </button>
            {isOpen && (
                <ul className="mt-1 mb-1 list-none rounded-card border border-hair bg-panel px-3 py-0.5 [&>li+li]:border-t [&>li+li]:border-hair">
                    {parts.map((part) => {
                        const content = (
                            <>
                                {part.icon}
                                <span className="min-w-0 flex-1 truncate font-medium text-body">{part.name}{part.detail !== undefined && <span className="sr-only">, {part.detail}</span>}</span>
                                <span className="min-w-0 max-w-[45%] truncate font-mono text-[12px] text-muted">{part.repo.split('/').pop()}</span>
                                {part.number !== undefined && <span className="tnum shrink-0 font-mono text-[12px] text-muted">#{part.number}</span>}
                            </>
                        );
                        const className = 'flex min-h-9 items-center gap-2.5 rounded-control text-[13px] hover:underline max-sm:min-h-11';

                        return <li key={part.key}>{part.isOutside ? <a href={part.href} target="_blank" rel="noreferrer" className={className}>{content}</a> : <Link href={part.href} className={className}>{content}</Link>}</li>;
                    })}
                </ul>
            )}
        </div>
    );
}

function ThreadItem({ row, waits }: { row: ProjectThreadRow; waits: boolean }) {
    const state = stateOf(row);
    const line = threadLine(row);
    const hasAnswers = waits && row.ask !== null && row.ask.options.length > 0;
    const at = row.lastActivityAt ?? row.startedAt;

    return (
        <li className="flex gap-3 py-3" data-testid={`project-thread-${row.id}`}>
            <span className="flex h-[22px] items-center"><ThreadStateIcon id={row.id} state={state} isFailed={row.isFailed} isQueued={row.isQueued === true} isDusty={row.isDusty === true} isClaimable={false} /></span>
            <div className="min-w-0 flex-1">
                <div className="flex items-start gap-3">
                    <Link href={show.url(row.id)} className="min-w-0 flex-1 rounded-control text-[14.5px] leading-[22px] font-semibold break-words text-body hover:underline max-sm:-my-2 max-sm:py-2">{row.title}</Link>
                    <span className="flex shrink-0 items-center gap-3 text-[12.5px] leading-[22px] text-muted">
                        {row.pullRequests.length === 1 && <span className="tnum font-mono text-[12px]">#{row.pullRequests[0].number}</span>}
                        {at != null && <span>{dayOf(at)}</span>}
                        {waits && !hasAnswers && <Link href={show.url(row.id)} aria-label={`${state === 'review_for_you' ? 'Review' : 'Look at'} ${row.title}`} className="-my-[3px] inline-flex h-7 items-center rounded-control border border-hair-strong bg-panel px-2.5 text-[12.5px] font-medium text-body hover:bg-panel-2 max-sm:-my-[9px] max-sm:h-10" data-testid="project-thread-open">{state === 'review_for_you' ? 'Review' : 'Look'}</Link>}
                    </span>
                </div>
                {row.ask !== null && waits ? (
                    <p className="m-0 line-clamp-3 text-[13.5px] leading-5 text-muted">{row.ask.text}</p>
                ) : line !== null && (
                    <p className={cn('m-0 truncate text-[13.5px] leading-5', line.tone === 'fail' ? 'text-fail' : state === 'working' ? 'text-info' : 'text-muted')}>{line.number !== null && `#${line.number}, `}{line.text}</p>
                )}
                {hasAnswers && row.ask !== null && <Answers ask={row.ask} />}
                <Parts row={row} />
            </div>
        </li>
    );
}

function BringInRow({ row, projectId, onDone }: { row: ThreadListRow; projectId: string; onDone?: () => void }) {
    const { run, isPending } = useRouterAction();

    return (
        <li className="flex min-h-11 items-center gap-3 py-1.5" data-testid={`bring-in-${row.id}`}>
            <ThreadStateIcon id={`bring-${row.id}`} state={stateOf(row)} isFailed={row.isFailed} isQueued={row.isQueued === true} isDusty={row.isDusty === true} isClaimable={false} />
            <span className="min-w-0 flex-1">
                <span className="block truncate text-[13.5px] text-body">{row.title}</span>
                {row.isPrivate && <span className="flex items-center gap-1 text-[12px] text-muted"><Lock size={11} aria-hidden />Private now. Here the whole team sees it.</span>}
            </span>
            <Button variant="secondary" pending={isPending('bring')} onClick={() => run('bring', 'put', moveThread.url(row.id), { project: projectId, seen: null }, { onSuccess: () => { refreshThreadList(); onDone?.(); } })} aria-label={`Bring in ${row.title}`} className="shrink-0 max-sm:h-11">Bring in</Button>
        </li>
    );
}

function useThreadsToBringIn(): ThreadListRow[] {
    const { threadList, auth } = usePage<SharedProps>().props;

    return threadsToBringIn(threadList ?? shownThreadList(), auth.user === null ? null : `user:${auth.user.id}`);
}

const BRING_IN_SHOWN = 4;

/** What an empty project offers first: the threads the person started already. */
export function BringInList({ projectId }: { projectId: string }) {
    const rows = useThreadsToBringIn();
    const [isAll, setIsAll] = useState(false);

    return rows.length === 0 ? (
        <section aria-label="Threads"><h2 className="m-0 text-[14.5px] font-semibold text-body">Threads</h2><p className="mt-2 text-[13.5px] text-muted">No threads yet. Write the first thing to do above.</p></section>
    ) : (
        <section aria-label="Bring in what you started" data-testid="project-bring-in">
            <h2 className="m-0 mb-2 text-[14.5px] font-semibold text-body">Bring in what you started</h2>
            <ul className="m-0 list-none p-0 [&>li+li]:border-t [&>li+li]:border-hair">{rows.slice(0, isAll ? undefined : BRING_IN_SHOWN).map((row) => <BringInRow key={row.id} row={row} projectId={projectId} />)}</ul>
            {!isAll && rows.length > BRING_IN_SHOWN && <button type="button" className={FOLD} onClick={() => setIsAll(true)}>{rows.length - BRING_IN_SHOWN} more</button>}
        </section>
    );
}

function BringInDialog({ projectId, onClose }: { projectId: string; onClose: () => void }) {
    const rows = useThreadsToBringIn();
    const [search, setSearch] = useState('');
    const found = rows.filter((row) => row.title.toLocaleLowerCase().includes(search.trim().toLocaleLowerCase()));

    return (
        <Dialog open onOpenChange={onClose} title="Bring in a thread" description="It keeps going, and gets the files, the instructions and the decisions." width="w-[480px]" data-testid="bring-in-dialog">
            <input value={search} onChange={(event) => setSearch(event.target.value)} aria-label="Find a thread" placeholder="Find a thread" autoFocus className="h-9 w-full rounded-control border border-hair bg-app px-3 text-[13.5px] text-body outline-none placeholder:text-muted focus:border-hair-strong max-sm:h-11 max-sm:text-[16px]" />
            <ul className="mt-2 mb-0 max-h-[50dvh] list-none overflow-y-auto p-0 [&>li+li]:border-t [&>li+li]:border-hair">{found.map((row) => <BringInRow key={row.id} row={row} projectId={projectId} onDone={onClose} />)}</ul>
            {found.length === 0 && <p className="mt-2 mb-0 text-[13px] text-muted">{rows.length === 0 ? 'Every open thread of yours is in a project already.' : `No thread matches "${search.trim()}".`}</p>}
        </Dialog>
    );
}

function Section({ title, count, children, testId }: { title: string; count: number; children: ReactNode; testId: string }) {
    return (
        <section aria-label={title} data-testid={testId}>
            <h2 className="m-0 mb-1 flex items-baseline gap-2 text-[14.5px] font-semibold text-body">{title}<span className="tnum text-[13px] font-normal text-muted">{count}</span></h2>
            <ul className="m-0 list-none p-0 [&>li+li]:border-t [&>li+li]:border-hair">{children}</ul>
        </section>
    );
}

/** The threads of the project by what they need: what waits for the person, what goes on, and what is done, folded. */
export function ProjectThreads({ page }: { page: ProjectPage }) {
    const { project, threads, closedThreads, closedThreadCount, hiddenThreadCount } = page;
    const { waiting, others } = splitThreads(threads);
    const [isDoneOpen, setIsDoneOpen] = useState(false);
    const [isBringingIn, setIsBringingIn] = useState(false);
    const working = others.filter((row) => stateOf(row) === 'working').length;

    return (
        <div className="grid min-w-0 content-start gap-7">
            {waiting.length > 0 ? (
                <Section title="Waits for you" count={waiting.length} testId="project-waiting">{waiting.map((row) => <ThreadItem key={row.id} row={row} waits />)}</Section>
            ) : (
                <p className="m-0 flex items-center gap-2.5 text-[13.5px] text-muted" data-testid="project-calm">
                    <CircleCheck size={16} className="shrink-0 text-ok" aria-hidden />
                    <span><strong className="font-semibold text-body">Nothing waits for you.</strong>{working > 0 && ` Yak works on ${working} ${working === 1 ? 'thread' : 'threads'}.`}</span>
                </p>
            )}
            {others.length > 0 && <Section title="In progress" count={others.length} testId="project-in-progress">{others.map((row) => <ThreadItem key={row.id} row={row} waits={false} />)}</Section>}
            <div>
                <div className="flex flex-wrap items-center gap-x-5 gap-y-1">
                    {closedThreadCount > 0 && (
                        <button type="button" aria-expanded={isDoneOpen} onClick={() => setIsDoneOpen(!isDoneOpen)} className={FOLD} data-testid="project-done">
                            <ChevronRight size={14} aria-hidden className={cn('transition-transform motion-reduce:transition-none', isDoneOpen && 'rotate-90')} />{closedThreadCount} done
                        </button>
                    )}
                    {!project.isClosed && <button type="button" onClick={() => setIsBringingIn(true)} className={FOLD} data-testid="project-bring-in-open"><FolderInput size={14} aria-hidden />Bring in a thread</button>}
                </div>
                {isDoneOpen && (
                    <ul className="mt-1 mb-0 list-none p-0 [&>li+li]:border-t [&>li+li]:border-hair" data-testid="project-done-list">
                        {closedThreads.map((thread) => (
                            <li key={thread.id}><Link href={show.url(thread.id)} className="flex min-h-10 items-center gap-3 rounded-control text-[13.5px] text-muted hover:text-body hover:underline max-sm:min-h-11"><CircleCheck size={14} className="shrink-0" aria-hidden /><span className="min-w-0 flex-1 truncate">{thread.title}</span>{thread.closedAt !== null && <span className="shrink-0 text-[12.5px]">{dayOf(thread.closedAt)}</span>}</Link></li>
                        ))}
                        {closedThreadCount > closedThreads.length && <li className="py-2 text-[12.5px] text-muted">And {closedThreadCount - closedThreads.length} older ones. The search finds them.</li>}
                    </ul>
                )}
                {hiddenThreadCount > 0 && <p className="mt-3 mb-0 text-[12.5px] text-muted" data-testid="project-hidden-threads">{hiddenThreadCount === 1 ? '1 more thread is' : `${hiddenThreadCount} more threads are`} in a repository that you cannot open on GitHub.</p>}
            </div>
            {isBringingIn && <BringInDialog projectId={project.id} onClose={() => setIsBringingIn(false)} />}
        </div>
    );
}
