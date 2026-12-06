import { Tooltip, cn } from '@geocodio/console-ui';
import { ExternalLink, Link as LinkIcon } from 'lucide-react';
import type { ReactNode } from 'react';
import { copyFileLink } from '@/components/threads/files/SharedFileActions';
import { PersonChip } from '@/components/threads/people/PersonChip';
import { canCompare, currentVersion } from '@/threads/output/outputTargets';
import type { SharedFile } from '@/types/threads';

export const BEFORE_UNAVAILABLE = 'Yak did not keep the version before this one, so there is nothing to compare.';

type Props = {
    file: SharedFile;
    isLayerOn: boolean;
    isNoteMode: boolean;
    onNoteModeChange: (on: boolean) => void;
    isBefore: boolean;
    onBeforeChange: (before: boolean) => void;
    picker: ReactNode;
    /** The pointer switch; null while nobody else is on the file. */
    pointerToggle?: ReactNode;
    /** The chip that says a teammate is followed; null when nobody is. */
    following?: ReactNode;
};

const SEGMENT = 'h-6 cursor-pointer rounded-control px-2 text-[12px] disabled:cursor-default disabled:opacity-50';

/** The bar over a shared file in Preview: the target picker, the version, who asked, Before and After, Add note, link and new tab. */
export function SharedFileBar({ file, isLayerOn, isNoteMode, onNoteModeChange, isBefore, onBeforeChange, picker, pointerToggle = null, following = null }: Props) {
    const version = currentVersion(file);
    const isCompareAvailable = version >= 2;

    return (
        <div className="flex shrink-0 flex-wrap items-center gap-2 border-b border-hair px-3 py-2" data-testid="shared-file-bar" data-follow-bar>
            {picker}
            {following}
            <span className="inline-flex h-6 items-center rounded-pill bg-panel-2 px-2 text-[11.5px] text-muted" data-testid="shared-file-version-pill">
                {version === 1 ? 'Shared file' : `Shared file · Version ${version}`}
            </span>
            {isLayerOn && file.askedBy.map((person) => <PersonChip key={person.id ?? person.name} person={person} label="asked by" />)}

            <span className="ml-auto" />

            {pointerToggle}

            {isCompareAvailable && (
                <div className="inline-flex items-center gap-0.5 rounded-control border border-hair bg-panel-2 p-0.5" role="group" aria-label="Version shown">
                    <Tooltip label={canCompare(file) ? '' : BEFORE_UNAVAILABLE}>
                        <span className="inline-flex" data-testid="shared-file-before-wrap">
                            <button
                                type="button"
                                disabled={!canCompare(file)}
                                aria-pressed={isBefore}
                                onClick={() => onBeforeChange(true)}
                                className={cn(SEGMENT, isBefore ? 'bg-panel text-body shadow-sm' : 'text-muted', !canCompare(file) && 'pointer-events-none')}
                                data-testid="shared-file-before"
                            >
                                Before
                            </button>
                        </span>
                    </Tooltip>
                    <button type="button" aria-pressed={!isBefore} onClick={() => onBeforeChange(false)} className={cn(SEGMENT, !isBefore ? 'bg-panel text-body shadow-sm' : 'text-muted')} data-testid="shared-file-after">
                        After
                    </button>
                </div>
            )}

            <button
                type="button"
                aria-pressed={isNoteMode}
                disabled={isBefore}
                title="Add note (N)"
                onClick={() => onNoteModeChange(!isNoteMode)}
                className={cn(
                    'inline-flex h-7 cursor-pointer items-center gap-1.5 rounded-control border px-2.5 text-[12.5px] disabled:cursor-default disabled:opacity-50',
                    isNoteMode ? 'border-[var(--text)] bg-[var(--text)] text-[var(--panel)]' : 'border-hair bg-panel text-body hover:bg-panel-2',
                )}
                data-testid="note-mode-toggle"
            >
                Add note
                <kbd className={cn('rounded-[4px] border px-1 font-sans text-[10.5px] leading-[16px]', isNoteMode ? 'border-current opacity-70' : 'border-hair text-muted')}>N</kbd>
            </button>

            <button type="button" onClick={() => copyFileLink(file)} aria-label="Copy link" title="Copy link" className="inline-flex size-7 cursor-pointer items-center justify-center rounded-control text-muted hover:bg-panel-2 hover:text-body" data-testid="shared-file-bar-copy-link">
                <LinkIcon size={14} aria-hidden />
            </button>
            <a href={file.url} target="_blank" rel="noopener noreferrer" aria-label="Open in a new tab" title="Open in a new tab" className="inline-flex size-7 items-center justify-center rounded-control text-muted hover:bg-panel-2 hover:text-body" data-testid="shared-file-bar-open-tab">
                <ExternalLink size={14} aria-hidden />
            </a>
        </div>
    );
}
