import { cn } from '@geocodio/console-ui';
import { usePage } from '@inertiajs/react';
import { Clock, Globe, TriangleAlert } from 'lucide-react';
import { useEffect, useRef, useState, type ReactNode } from 'react';
import { Elapsed } from '@/components/activity/Elapsed';
import { MediaLightbox } from '@/components/tasks/MediaLightbox';
import { isViewable } from '@/components/threads/files/sharedFiles';
import { appWords, currentVersion, type OutputTarget } from '@/threads/output/outputTargets';
import { agentTitle, isRunning } from '@/threads/panels/agents/agentsState';
import { useAgents } from '@/threads/panels/agents/AgentsContext';
import type { PageProps } from '@/types/shared';
import type { SharedFile, ThreadPageData } from '@/types/threads';
import { pageDetail, pageName, rowFiles } from './ideaScreen';
import { PageThumb } from './PageThumb';
import { TryAgainButton } from './TryAgainButton';

const CARD = 'flex w-36 shrink-0 flex-col gap-1.5 rounded-card text-left';
const TILE = 'flex aspect-[8/5] w-full items-center justify-center rounded-[6px] border border-hair bg-panel-2 text-muted';

function Words({ name, detail }: { name: string; detail: ReactNode }) {
    return (
        <span className="min-w-0 px-0.5">
            <span className="block truncate text-[12.5px] font-medium text-body">{name}</span>
            <span className="block truncate text-[12px] text-muted">{detail}</span>
        </span>
    );
}

/** What runs now, and what failed in the newest turn. The pages do not wait for it. */
function WorkItems({ onAskYak }: { onAskYak?: (text: string) => void }) {
    const { composer, runs, stopped } = usePage<PageProps<ThreadPageData>>().props;
    const agents = useAgents()?.rows ?? [];
    const running = agents.filter(isRunning);
    const newestTurn = runs.find((run) => run.isLatestRun)?.runId;
    const failed = agents.filter((agent) => agent.status === 'failed' && [agent.startedByTurnId, agent.followUpTurnId].some((turnId) => String(turnId) === newestTurn));
    const isWorking = composer.state === 'working';
    const now = running.length > 0
        ? running.map((agent) => ({ key: agent.id, name: agentTitle(agent), since: agent.startedAt }))
        : isWorking ? [{ key: 'turn', name: 'Yak is working', since: runs.find((run) => run.isActive)?.startedAt ?? null }] : [];

    return (
        <>
            {now.map(({ key, name, since }) => (
                <li key={key} className={CARD} title={name} data-testid="idea-work-running">
                    <span className={TILE}><Clock size={18} aria-hidden /></span>
                    <Words name={name} detail={since === null ? 'Working' : <Elapsed since={since} className="tnum" />} />
                </li>
            ))}
            {!isWorking && failed.map((agent) => (
                <li key={agent.id} className={CARD} title={agentTitle(agent)} data-testid="idea-work-failed">
                    <span className={TILE}><TriangleAlert size={18} aria-hidden /></span>
                    <Words name={agentTitle(agent)} detail="This did not work" />
                    {onAskYak !== undefined && <button type="button" onClick={() => onAskYak(`Try this again: ${agentTitle(agent)}`)} aria-label={`Try again: ${agentTitle(agent)}`} className="w-fit cursor-pointer px-0.5 text-[12.5px] text-accent-text underline underline-offset-2 max-lg:min-h-11">Try again</button>}
                </li>
            ))}
            {stopped !== null && !isWorking && (
                <li className={CARD} data-testid="idea-work-stopped">
                    <span className={TILE}><TriangleAlert size={18} aria-hidden /></span>
                    <Words name="The last work stopped" detail={<span title={stopped.summary}>{stopped.summary}</span>} />
                    <TryAgainButton className="h-7 w-fit px-2.5 text-[12.5px] max-lg:h-10" />
                </li>
            )}
        </>
    );
}

/** Every page and file of the idea in one row under the picture, then the work that runs. */
export function EverythingSoFar({ files, targets, selectedId, onSelect, onAskYak }: { files: SharedFile[]; targets: OutputTarget[]; selectedId: string | null; onSelect: (targetId: string) => void; onAskYak?: (text: string) => void }) {
    const row = useRef<HTMLUListElement>(null);
    const [viewed, setViewed] = useState<SharedFile | null>(null);
    const apps = targets.filter((target) => target.kind === 'app' || target.kind === 'thread');

    useEffect(() => {
        row.current?.querySelector('[aria-current="true"]')?.scrollIntoView({ block: 'nearest', inline: 'nearest' });
    }, [selectedId]);

    const open = (file: SharedFile): void => {
        if (file.kind === 'report') {
            onSelect(`file:${file.id}`);
        } else {
            setViewed(file);
        }
    };

    return (
        <section aria-labelledby="everything-so-far" className="shrink-0 border-t border-hair bg-app pt-2.5" data-testid="everything-so-far">
            <h2 id="everything-so-far" className="m-0 px-4 text-[12.5px] font-semibold text-body">Everything so far</h2>
            <ul ref={row} className="m-0 flex list-none gap-3 overflow-x-auto overscroll-x-contain px-4 pt-2 pb-3">
                {rowFiles(files).map((file) => {
                    const version = currentVersion(file);
                    const isShown = selectedId === `file:${file.id}`;
                    const name = pageName(file);
                    const detail = pageDetail(file, version);
                    const look = cn(CARD, 'cursor-pointer outline-offset-2 hover:opacity-85', isShown && '[&>span:first-child]:outline-2 [&>span:first-child]:outline-offset-1 [&>span:first-child]:outline-accent');

                    return (
                        <li key={file.id} className="flex" data-testid="idea-row-item" data-file-name={file.name}>
                            {file.kind === 'report' || isViewable(file.kind) ? (
                                <button type="button" onClick={() => open(file)} aria-current={isShown || undefined} aria-label={`${name}, ${detail}`} title={name} className={look}>
                                    <PageThumb file={file} version={version} />
                                    <Words name={name} detail={detail} />
                                </button>
                            ) : (
                                <a href={file.url} download={file.name} aria-label={`Download ${name}`} title={name} className={cn(look, 'no-underline')}>
                                    <PageThumb file={file} version={version} />
                                    <Words name={name} detail="Download" />
                                </a>
                            )}
                        </li>
                    );
                })}
                {apps.map((target) => (
                    <li key={target.id} className="flex" data-testid="idea-row-app">
                        <button type="button" onClick={() => onSelect(target.id)} aria-current={selectedId === target.id || undefined} title={target.title} className={cn(CARD, 'cursor-pointer hover:opacity-85', selectedId === target.id && '[&>span:first-child]:outline-2 [&>span:first-child]:outline-accent')}>
                            <span className={TILE}><Globe size={18} aria-hidden /></span>
                            <Words name={appWords(target.state)} detail={target.title} />
                        </button>
                    </li>
                ))}
                <WorkItems onAskYak={onAskYak} />
            </ul>
            <MediaLightbox
                media={viewed !== null && isViewable(viewed.kind) ? [{ id: 0, kind: viewed.kind, url: viewed.url, thumbUrl: null, caption: pageName(viewed), downloadUrl: viewed.url, fileName: viewed.name }] : null}
                index={0}
                onOpenChange={(isOpen) => !isOpen && setViewed(null)}
                onIndexChange={() => undefined}
            />
        </section>
    );
}
