import { Menu } from '@geocodio/console-ui';
import { MoreHorizontal } from 'lucide-react';
import { useState } from 'react';
import { copyFileLink, OpenFileButton, ShareDialog, TeamBadge } from '@/components/threads/files/SharedFileActions';
import { VariantTag } from '@/components/threads/conversation/DecisionCard';
import { PersonChip } from '@/components/threads/people/PersonChip';
import { SharedFileThumb } from '@/components/threads/files/SharedFileThumb';
import { railVersions } from '@/components/threads/files/sharedFiles';
import { formatAgo, formatBytes, formatWhen } from '@/lib/format';
import { isVariantShown, waitingDesign } from '@/threads/decisions/decisionWords';
import type { PanelProps } from '@/threads/panels';
import type { SharedFile } from '@/types/threads';
import { OverviewGroup } from '../environment/OverviewRow';

function Row({ design, isShown, file, threadId, canShare, isTeamThread, sharedWorkStartedAt, onOpenSharedFile }: { /** The file is one of two designs that wait for a pick; its letter and title tell the two apart. */ design: ReturnType<typeof waitingDesign>; isShown: boolean; file: SharedFile; threadId: string; canShare: boolean; isTeamThread: boolean; sharedWorkStartedAt: string | null; onOpenSharedFile?: (fileId: string) => void }) {
    const [isSharing, setIsSharing] = useState(false);

    return (
        <li className="rounded-[8px] px-1.5 py-2 hover:bg-panel-2" data-testid="rail-shared-file" data-file-name={file.name}>
            <div className="flex items-center gap-2.5">
                {design === null ? <SharedFileThumb file={file} size="rail" /> : <VariantTag variant={design.variant} person={null} large isActive={isShown} />}
                <div className="min-w-0 flex-1">
                    <div className="truncate text-[13px] text-body" title={design?.title ?? file.name} data-testid="rail-shared-file-name">{design?.title ?? file.name}</div>
                    <div className="flex items-center gap-1.5 text-[12px] text-muted">
                        {design === null ? <span>{formatBytes(file.sizeBytes)} · {formatAgo(file.createdAt)}</span> : <span className="min-w-0 truncate" title={file.name}>{file.name}</span>}
                        {file.sharedWithTeam && <TeamBadge />}
                    </div>
                    {sharedWorkStartedAt === null && file.askedBy.length > 0 && (
                        <div className="mt-0.5 flex flex-wrap items-center gap-1" data-testid="rail-shared-file-asked-by">
                            {file.askedBy.map((person) => <PersonChip key={person.id ?? person.name} person={person} label="asked by" />)}
                        </div>
                    )}
                </div>
                <OpenFileButton file={file} className="!min-h-[26px] !px-2" hasTabLink={false} onOpenInDock={file.kind === 'report' && onOpenSharedFile !== undefined ? () => onOpenSharedFile(file.id) : undefined} />
                <Menu
                    trigger={<MoreHorizontal size={14} aria-hidden />}
                    aria-label={`More for ${file.name}`}
                    align="end"
                    data-testid="rail-shared-file-menu"
                    items={[
                        ...(file.kind === 'report' ? [{ key: 'tab', label: 'Open in a new tab', testId: 'rail-shared-file-open-tab', onSelect: () => window.open(file.url, '_blank', 'noopener') }] : []),
                        { key: 'copy', label: 'Copy link', testId: 'rail-shared-file-copy', onSelect: () => copyFileLink(file) },
                        ...(canShare ? [{ key: 'share', label: 'Share with team', testId: 'rail-shared-file-share', onSelect: () => setIsSharing(true) }] : []),
                    ]}
                />
                {isSharing && <ShareDialog threadId={threadId} file={file} isTeamThread={isTeamThread} onClose={() => setIsSharing(false)} />}
            </div>
            {sharedWorkStartedAt !== null && (
                <ul className="m-0 mt-1.5 flex list-none flex-col gap-0.5 p-0 pl-[42px]" data-testid="rail-shared-file-versions">
                    {railVersions(file, sharedWorkStartedAt).map((entry, index) => (
                        <li key={entry.version} className="grid grid-cols-[22px_minmax(0,1fr)_auto] items-center gap-x-2 text-[12px] text-muted" data-testid="rail-shared-file-version" data-version={entry.version}>
                            <span className={`font-mono text-[11.5px] ${index === 0 ? 'font-semibold text-body' : ''}`}>v{entry.version}</span>
                            {entry.beforeOthersJoined ? (
                                <span className="truncate" data-testid="rail-shared-file-before-joined">Before others joined</span>
                            ) : (
                                <span className="flex min-w-0 flex-wrap items-center gap-1" data-testid="rail-shared-file-asked-by">
                                    {entry.askedBy.map((person) => <PersonChip key={person.id ?? person.name} person={person} label="asked by" />)}
                                </span>
                            )}
                            <span className="whitespace-nowrap text-[11.5px] tabular-nums">{formatWhen(entry.createdAt)}</span>
                        </li>
                    ))}
                </ul>
            )}
        </li>
    );
}

/** Every file Claude made for the person on this thread, newest first. Hidden when there are none. */
export function SharedFilesGroup({ thread, canDrive, sharedFiles = [], decisions = [], shownVariants = null, onOpenSharedFile }: PanelProps) {
    if (sharedFiles.length === 0) {
        return null;
    }

    const newestFirst = [...sharedFiles].reverse().map((file) => ({ file, design: waitingDesign(decisions, file.name) }));
    // Two designs that wait for a pick stand together at the top, A before B.
    const designs = newestFirst.filter(({ design }) => design !== null).sort((one, other) => (one.design?.variant ?? '').localeCompare(other.design?.variant ?? ''));
    const inListOrder = [...designs, ...newestFirst.filter(({ design }) => design === null)];

    return (
        <OverviewGroup title="Files" aside={<span className="ml-auto font-normal" data-testid="rail-shared-files-count">{sharedFiles.length}</span>} testId="overview-shared-files">
            <ul className="m-0 flex list-none flex-col p-0">
                {inListOrder.map(({ file, design }) => (
                    <Row key={file.id} design={design} isShown={design !== null && isVariantShown(shownVariants, design.decision.id, design.variant)} file={file} threadId={thread.id} canShare={canDrive} isTeamThread={thread.visibility === 'team'} sharedWorkStartedAt={thread.sharedWorkStartedAt} onOpenSharedFile={onOpenSharedFile} />
                ))}
            </ul>
        </OverviewGroup>
    );
}
