import { RefreshCw } from 'lucide-react';
import { useState } from 'react';
import { CopyLinkButton, OpenFileButton, ShareButton, ShareDialog, TeamBadge } from '@/components/threads/files/SharedFileActions';
import { PersonChip } from '@/components/threads/people/PersonChip';
import { SharedFileThumb } from '@/components/threads/files/SharedFileThumb';
import { cardPeople, kindLabel, newestUpdates, type FileUpdate } from '@/components/threads/files/sharedFiles';
import { formatBytes } from '@/lib/format';
import type { SharedFile } from '@/types/threads';

const formatTime = (iso: string): string => new Date(iso).toLocaleTimeString([], { hour: 'numeric', minute: '2-digit' });

function FileRow({ file, threadId, canShare, isTeamThread, onOpenSharedFile }: { file: SharedFile; threadId: string; canShare: boolean; isTeamThread: boolean; onOpenSharedFile?: (fileId: string) => void }) {
    const [isSharing, setIsSharing] = useState(false);

    return (
        <div className="flex flex-wrap items-center gap-3 border-t border-hair px-3 py-2.5 first:border-t-0 max-[520px]:flex-col max-[520px]:items-stretch" data-testid="shared-file-row" data-file-name={file.name}>
            <div className="flex min-w-[140px] flex-1 items-center gap-3">
                <SharedFileThumb file={file} />
                <div className="min-w-0">
                    <div className="break-words text-[13.5px] font-medium text-body" data-testid="shared-file-name">{file.name}</div>
                    <div className="flex flex-wrap items-center gap-x-2 gap-y-1 text-[12px] text-muted">
                        <span>{kindLabel(file)}</span>
                        <span>{formatBytes(file.sizeBytes)}</span>
                        {file.updatedAt !== null && <span data-testid="shared-file-updated">Updated {formatTime(file.updatedAt)}</span>}
                        {file.sharedWithTeam && <TeamBadge />}
                    </div>
                </div>
            </div>
            <div className="flex flex-wrap items-center justify-end gap-1 max-[520px]:justify-start">
                <OpenFileButton file={file} onOpenInDock={file.kind === 'report' && onOpenSharedFile !== undefined ? () => onOpenSharedFile(file.id) : undefined} />
                <CopyLinkButton file={file} />
                <ShareButton file={file} canShare={canShare} onClick={() => setIsSharing(true)} />
            </div>
            {isSharing && <ShareDialog threadId={threadId} file={file} isTeamThread={isTeamThread} onClose={() => setIsSharing(false)} />}
        </div>
    );
}

/** The files one reply produced, under that reply. */
export function SharedFilesCard({ files, threadId, canShare, isTeamThread, onOpenSharedFile }: { files: SharedFile[]; threadId: string; canShare: boolean; isTeamThread: boolean; onOpenSharedFile?: (fileId: string) => void }) {
    const people = cardPeople(files);

    return (
        <div className="min-w-0 overflow-hidden rounded-card border border-hair bg-panel shadow-card @min-[34rem]:ml-9" data-testid="thread-shared-files">
            <div className="flex flex-wrap items-center justify-between gap-2 bg-panel-2 px-3 py-2 text-[12px] text-muted">
                <span>{files.length === 1 ? 'Shared file' : `${files.length} shared files`}</span>
                {people.length > 0 && (
                    <span className="flex flex-wrap items-center gap-1" data-testid="shared-file-asked-by">
                        {people.map((person) => <PersonChip key={person.id ?? person.name} person={person} label="asked by" />)}
                    </span>
                )}
            </div>
            {files.map((file) => (
                <FileRow key={file.id} file={file} threadId={threadId} canShare={canShare} isTeamThread={isTeamThread} onOpenSharedFile={onOpenSharedFile} />
            ))}
        </div>
    );
}

/** More files than this fold behind "Show more". */
const SHOWN_UPDATES = 8;

/** Yak saved shared files again under the same names: one row with a button for each file. The full card stays at version 1. */
export function SharedFileUpdates({ updates, onOpenSharedFile }: { updates: FileUpdate[]; onOpenSharedFile?: (fileId: string) => void }) {
    const [isShowingAll, setIsShowingAll] = useState(false);
    const newest = newestUpdates(updates);
    const people = cardPeople([], updates.flatMap(({ version }) => version.askedBy));

    return (
        <div className="flex min-w-0 flex-wrap items-start gap-2 text-[13px] text-muted @min-[34rem]:ml-9 @min-[34rem]:flex-nowrap" data-testid="shared-file-update">
            <span className="flex min-h-[26px] shrink-0 items-center gap-2">
                <RefreshCw size={14} aria-hidden />
                {newest.length === 1 ? 'Updated' : `Updated ${newest.length} files`}
            </span>
            <div className="flex min-w-0 flex-wrap items-center gap-1.5">
                {(isShowingAll ? newest : newest.slice(0, SHOWN_UPDATES)).map(({ file, version }) => (
                    <span key={file.id} className="flex min-w-0 max-w-full" title={file.name} data-testid="shared-file-update-file" data-file-name={file.name} data-version={version.version}>
                        <OpenFileButton
                            file={file}
                            className="!min-h-[26px] min-w-0 [&>svg]:shrink-0 !px-2 !py-0.5 max-sm:!min-h-[32px]"
                            onOpenInDock={file.kind === 'report' && onOpenSharedFile !== undefined ? () => onOpenSharedFile(file.id) : undefined}
                            label={<><span className="min-w-0 truncate">{file.name}</span><span className="shrink-0 font-normal text-muted">v{version.version}</span></>}
                        />
                    </span>
                ))}
                {newest.length > SHOWN_UPDATES && (
                    <button type="button" aria-expanded={isShowingAll} onClick={() => setIsShowingAll(!isShowingAll)} className="min-h-[26px] cursor-pointer rounded-[8px] px-2 text-[12.5px] underline hover:bg-panel-2 hover:text-body" data-testid="shared-file-update-more">
                        {isShowingAll ? 'Show fewer' : `Show ${newest.length - SHOWN_UPDATES} more`}
                    </button>
                )}
                {people.map((person) => <PersonChip key={person.id ?? person.name} person={person} label="asked by" />)}
            </div>
        </div>
    );
}
