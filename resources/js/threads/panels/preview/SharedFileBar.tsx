import { Tooltip, cn } from '@geocodio/console-ui';
import { ExternalLink, Link as LinkIcon } from 'lucide-react';
import type { ReactNode } from 'react';
import { copyFileLink } from '@/components/threads/files/SharedFileActions';
import { PersonChip } from '@/components/threads/people/PersonChip';
import { canCompare, currentVersion } from '@/threads/output/outputTargets';
import type { SharedFile } from '@/types/threads';
import { NoteModeToggle } from './NoteModeToggle';

export const BEFORE_UNAVAILABLE = 'Yak did not keep the version before this one, so there is nothing to compare.';

type Props = {
    file: SharedFile;
    isLayerOn: boolean;
    isNoteMode: boolean;
    onNoteModeChange: (on: boolean) => void;
    isBefore: boolean;
    onBeforeChange: (before: boolean) => void;
    /** Whether a Markdown file shows its source; null for a file that has no source view. */
    isSource?: boolean | null;
    onSourceChange?: (source: boolean) => void;
    picker: ReactNode;
    /** The pointer switch; null while nobody else is on the file. */
    pointerToggle?: ReactNode;
    /** The chip that says a teammate is followed; null when nobody is. */
    following?: ReactNode;
};

const SEGMENT = 'h-6 max-sm:h-8 cursor-pointer rounded-control px-2 text-[12px] disabled:cursor-default disabled:opacity-50';

/** The bar over a shared file in Preview: the target picker, the version, who asked, Formatted and Source for Markdown, Before and After, Add note, link and new tab. */
export function SharedFileBar({ file, isLayerOn, isNoteMode, onNoteModeChange, isBefore, onBeforeChange, isSource = null, onSourceChange, picker, pointerToggle = null, following = null }: Props) {
    const version = currentVersion(file);
    const isCompareAvailable = version >= 2;

    return (
        <div className="flex shrink-0 flex-wrap items-center gap-2 max-sm:gap-x-1 border-b border-hair px-3 py-2" data-testid="shared-file-bar" data-follow-bar>
            {picker ?? <span className="min-w-0 truncate text-[12.5px] font-medium text-body">{file.name}</span>}
            {following}
            <span className={cn('inline-flex h-6 items-center rounded-pill bg-panel-2 px-2 text-[11.5px] text-muted', version === 1 && 'max-sm:hidden')} data-testid="shared-file-version-pill">
                {version === 1 ? 'Shared file' : `Shared file · Version ${version}`}
            </span>
            {isLayerOn && file.askedBy.map((person) => <PersonChip key={person.id ?? person.name} person={person} label="asked by" />)}

            <span className="ml-auto" />

            {pointerToggle}

            {isSource !== null && (
                <div className="inline-flex items-center gap-0.5 rounded-control border border-hair bg-panel-2 p-0.5" role="group" aria-label="How the file is shown">
                    {(['Formatted', 'Source'] as const).map((label) => {
                        const isOn = (label === 'Source') === isSource;

                        return (
                            <button key={label} type="button" aria-pressed={isOn} onClick={() => onSourceChange?.(label === 'Source')} className={cn(SEGMENT, isOn ? 'bg-panel text-body shadow-sm' : 'text-muted')} data-testid={`shared-file-${label.toLowerCase()}`}>
                                {label}
                            </button>
                        );
                    })}
                </div>
            )}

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

            <NoteModeToggle isNoteMode={isNoteMode} onChange={onNoteModeChange} isDisabled={isBefore || isSource === true} />

            <span className="inline-flex items-center sm:gap-1">
                <button type="button" onClick={() => copyFileLink(file)} aria-label="Copy link" title="Copy link" className="inline-flex size-7 cursor-pointer items-center max-sm:size-9 justify-center rounded-control text-muted hover:bg-panel-2 hover:text-body" data-testid="shared-file-bar-copy-link">
                    <LinkIcon size={14} aria-hidden />
                </button>
                <a href={file.url} target="_blank" rel="noopener noreferrer" aria-label="Open in a new tab" title="Open in a new tab" className="inline-flex size-7 items-center max-sm:size-9 justify-center rounded-control text-muted hover:bg-panel-2 hover:text-body" data-testid="shared-file-bar-open-tab">
                    <ExternalLink size={14} aria-hidden />
                </a>
            </span>
        </div>
    );
}
