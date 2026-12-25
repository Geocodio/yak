import { cn } from '@geocodio/console-ui';
import { Image } from 'lucide-react';
import { currentVersion, isVersionKept } from '@/threads/output/outputTargets';
import type { SharedFile } from '@/types/threads';
import { pageName } from './ideaScreen';

/** One saved version of a page in the talk about an idea, as one short line. It opens that version beside the talk. */
export function IdeaPageLine({ file, version, onOpen }: { file: SharedFile; version: number; onOpen: (fileId: string, version: number) => void }) {
    const canOpen = isVersionKept(file, version) && file.page?.isGone !== true;
    const words = <>
        <Image size={14} className="shrink-0 text-muted" aria-hidden />
        <span className="min-w-0 truncate">{pageName(file)}{(file.kind === 'report' || currentVersion(file) > 1) && `, version ${version}`}</span>
        {!canOpen && <span className="shrink-0 text-muted">(not kept)</span>}
    </>;
    const look = 'flex w-fit max-w-full min-w-0 items-center gap-2 rounded-control px-2 py-1 text-left text-[13px] max-lg:min-h-11';

    return (
        <div className="@min-[34rem]:ml-7" data-testid="idea-page-line" data-file-name={file.name} data-version={version}>
            {canOpen ? (
                <button type="button" onClick={() => onOpen(file.id, version)} title={`Show ${pageName(file)}, version ${version}`} className={cn(look, '-ml-2 cursor-pointer font-medium text-body hover:bg-panel-2')}>{words}</button>
            ) : (
                <p className={cn(look, 'm-0 -ml-2 text-body')}>{words}</p>
            )}
        </div>
    );
}
