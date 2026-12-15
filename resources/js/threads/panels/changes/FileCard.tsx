import { cn } from '@geocodio/console-ui';
import type { ComponentProps } from 'react';
import { prefetchJson } from '../useJson';
import type { ThreadDiffFile } from '@/types/thread-changes';
import type { FileMark } from './compareDiffs';
import { DiffViewer } from './DiffViewer';
import { FileHeader } from './FileHeader';
import { patchUrl } from './useThreadDiff';
import type { ThreadNotesHandle } from '@/threads/notes/useThreadNotes';

type Props = {
    file: ThreadDiffFile;
    label: string;
    fileKey: string;
    threadId: string;
    mode: 'unified' | 'split';
    isCollapsed: boolean;
    isActive: boolean;
    isViewed: boolean;
    canExpand: boolean;
    isNarrow: boolean;
    onToggleCollapsed: () => void;
    onToggleViewed: () => void;
    onEditFile?: () => void;
    mark?: FileMark;
    notes?: ThreadNotesHandle;
    isLayerOn?: boolean;
    canAddNotes?: boolean;
    live?: ComponentProps<typeof DiffViewer>['live'];
};

/** One changed file: its header over its diff, collapsible. */
export function FileCard({ file, label, fileKey, threadId, mode, isCollapsed, isActive, isViewed, canExpand, isNarrow, onToggleCollapsed, onToggleViewed, onEditFile, mark, notes, isLayerOn, canAddNotes, live }: Props) {
    return (
        <article className={cn('scroll-mt-3 overflow-hidden rounded-[10px] border bg-panel', isActive ? 'border-(--accent-edge)' : 'border-hair', mark !== undefined && 'row-arrive')} data-testid="changes-file-card" data-file-key={fileKey}>
            <FileHeader file={file} label={label} isCollapsed={isCollapsed} onToggleCollapsed={onToggleCollapsed} isViewed={isViewed} onToggleViewed={onToggleViewed} onEditFile={onEditFile} isNarrow={isNarrow} mark={mark} onHoverPrefetch={isCollapsed ? () => void prefetchJson(patchUrl(threadId, file.id)) : undefined} />
            {!isCollapsed && <DiffViewer key={file.id} threadId={threadId} file={file} mode={mode} canExpand={canExpand} notes={notes} isLayerOn={isLayerOn} canAddNotes={canAddNotes} live={live} />}
        </article>
    );
}
