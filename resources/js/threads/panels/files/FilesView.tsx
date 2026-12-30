import { cn } from '@geocodio/console-ui';
import { useRef, useState } from 'react';
import { useElementWidth } from '@/lib/useElementWidth';
import type { PanelProps } from '@/threads/panels';
import { ChangesPanel } from '../changes/ChangesPanel';
import { useContentEntrance } from '@/lib/useContentEntrance';
import { ChangesSkeleton } from '../changes/ChangesSkeleton';
import { ReviewRangeView } from '../review/ReviewRangeView';
import FilesPanel from './FilesPanel';
import { FilesModeSwitch } from './FilesModeSwitch';
import { resolveFilesMode, type FilesMode } from './filesMode';

/** Below this panel width the file tree leaves no room for the files beside it. */
const TREE_MIN_WIDTH = 640;

/**
 * The Files view: one file tree with a Changed / Everything switch. Changed
 * shows the changed files and their diffs; Everything shows the whole
 * repository and sandbox with the editor. Each side mounts the first time it
 * is shown and then stays, so open editor tabs and diff state survive a switch.
 */
export default function FilesView(props: PanelProps) {
    const { diff = null, isDiffLoading = false, filesMode = null, onFilesModeChange, reviewFocus = null, thread } = props;
    const [ref, width] = useElementWidth<HTMLDivElement>();
    const isNarrow = width !== null && width < TREE_MIN_WIDTH;
    const mode = resolveFilesMode(filesMode, diff, isDiffLoading);
    const shown = useRef(new Set<FilesMode>());
    // The commits since a review replace the file views until the person goes back; a new request shows them again.
    const [leftRangeId, setLeftRangeId] = useState<number | null>(null);
    const isRange = reviewFocus?.view === 'range' && reviewFocus.id !== leftRangeId;

    const entrance = useContentEntrance(mode === null);

    if (mode === null) {
        return (
            <div ref={ref} className="flex min-h-0 flex-1 flex-col" data-testid="files-view-loading">
                <ChangesSkeleton isNarrow={isNarrow} />
            </div>
        );
    }

    shown.current.add(mode);
    const modeSwitch = <FilesModeSwitch mode={mode} changedCount={diff?.filesCount ?? 0} onChange={(next) => onFilesModeChange?.(next)} />;
    const treeSwitch = isNarrow ? undefined : modeSwitch;

    return (
        <div ref={ref} className={cn('flex min-h-0 flex-1 flex-col', entrance)} data-testid="files-view" data-mode={mode}>
            {isNarrow && !isRange && <div className="shrink-0 border-b border-hair px-4 py-2">{modeSwitch}</div>}
            {isRange && reviewFocus !== null && (
                <div className="flex min-h-0 flex-1 flex-col">
                    <ReviewRangeView thread={thread} pullRequest={reviewFocus.pullRequest} isNarrow={isNarrow} onBack={() => setLeftRangeId(reviewFocus.id)} />
                </div>
            )}
            {shown.current.has('changed') && (
                <div className={cn('min-h-0 flex-1 flex-col', mode === 'changed' && !isRange ? 'flex' : 'hidden')}>
                    <ChangesPanel {...props} isNarrow={isNarrow} isShown={mode === 'changed' && !isRange} modeSwitch={mode === 'changed' ? treeSwitch : undefined} />
                </div>
            )}
            {shown.current.has('everything') && (
                <div className={cn('min-h-0 flex-1', mode === 'everything' && !isRange ? 'flex' : 'hidden')}>
                    <FilesPanel {...props} isShown={mode === 'everything' && !isRange} modeSwitch={mode === 'everything' ? treeSwitch : undefined} />
                </div>
            )}
        </div>
    );
}
