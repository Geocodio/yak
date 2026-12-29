import { Menu, cn } from '@geocodio/console-ui';
import { ChevronDown, Columns2, ExternalLink, Link as LinkIcon } from 'lucide-react';
import type { ReactNode } from 'react';
import { copyFileLink } from '@/components/threads/files/SharedFileActions';
import { railVersions } from '@/components/threads/files/sharedFiles';
import { pageName } from '@/components/ideas/screen/ideaScreen';
import { PersonChip } from '@/components/threads/people/PersonChip';
import { formatWhen } from '@/lib/format';
import { currentVersion, isVersionKept } from '@/threads/output/outputTargets';
import type { SharedFile } from '@/types/threads';
import { NoteModeToggle } from './NoteModeToggle';

type Props = {
    file: SharedFile;
    isLayerOn: boolean;
    isNoteMode: boolean;
    onNoteModeChange: (on: boolean) => void;
    /** The version on show. */
    version: number;
    onVersionChange: (version: number) => void;
    /** Whether a Markdown file shows its source; null for a file that has no source view. */
    isSource?: boolean | null;
    onSourceChange?: (source: boolean) => void;
    picker: ReactNode;
    /** The pointer switch; null while nobody else is on the file. */
    pointerToggle?: ReactNode;
    /** The switch between fitting a design and its real size; null for any other file. */
    pageSize?: ReactNode;
    /** The chip that says a teammate is followed; null when nobody is. */
    following?: ReactNode;
    /** The screen of an idea: the page's name in words, its version always there, and the comparison with the version before. */
    idea?: { isComparing: boolean; onCompare: ((on: boolean) => void) | null; switches: ReactNode } | null;
};

const SEGMENT = 'h-6 max-sm:h-8 cursor-pointer rounded-control px-2 text-[12px] disabled:cursor-default disabled:opacity-50';

/** The bar over a shared file in Preview: the target picker, the version picker, who asked for that version, Formatted and Source for Markdown, Add note, link and new tab. */
export function SharedFileBar({ file, isLayerOn, isNoteMode, onNoteModeChange, version, onVersionChange, isSource = null, onSourceChange, picker, pointerToggle = null, pageSize = null, following = null, idea = null }: Props) {
    const latest = currentVersion(file);
    const versions = railVersions(file, null);
    const askedBy = version === latest ? file.askedBy : (versions.find((entry) => entry.version === version)?.askedBy ?? []);

    return (
        <div className="flex shrink-0 flex-wrap items-center gap-2 max-sm:gap-x-1 border-b border-hair px-3 py-2" data-testid="shared-file-bar" data-follow-bar>
            {picker ?? (idea !== null ? <h2 className="m-0 min-w-0 truncate text-[14px] font-semibold text-body" title={pageName(file)} data-testid="idea-page-name">{pageName(file)}</h2> : <span className="min-w-0 truncate text-[12.5px] font-medium text-body">{file.name}</span>)}
            {following}
            {latest === 1 ? (
                <span className="inline-flex h-6 items-center rounded-pill bg-panel-2 px-2 text-[11.5px] whitespace-nowrap text-muted max-sm:hidden" data-testid="shared-file-version-pill">
                    {idea !== null ? 'Version 1' : 'Shared file'}
                </span>
            ) : (
                <Menu
                    trigger={
                        <>
                            {version === latest ? `Version ${version}` : `Version ${version} of ${latest}`}
                            <ChevronDown size={12} aria-hidden />
                        </>
                    }
                    title="Choose a version"
                    className={cn('h-6 max-sm:h-9 shrink-0 cursor-pointer gap-1 whitespace-nowrap rounded-pill px-2 text-[11.5px]', version === latest ? 'bg-panel-2 text-muted hover:text-body' : 'bg-warn-soft text-body')}
                    popupClassName="max-h-[min(360px,var(--available-height))] overflow-y-auto"
                    data-testid="shared-file-version-pill"
                    items={versions.map((entry) => ({
                        key: String(entry.version),
                        label: `Version ${entry.version}${entry.version === latest ? ' (latest)' : ''} · ${isVersionKept(file, entry.version) ? formatWhen(entry.createdAt) : 'not kept'}`,
                        checked: entry.version === version,
                        disabled: !isVersionKept(file, entry.version),
                        testId: `shared-file-version-${entry.version}`,
                        onSelect: () => onVersionChange(entry.version),
                    }))}
                />
            )}
            {isLayerOn && askedBy.map((person) => <PersonChip key={person.id ?? person.name} person={person} label="asked by" />)}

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

            {pageSize}
            {idea?.switches}
            <NoteModeToggle isNoteMode={isNoteMode} onChange={onNoteModeChange} isDisabled={version !== latest || isSource === true} label={idea !== null ? 'Point at something' : undefined} />
            {idea !== null && idea.onCompare !== null && (
                <button type="button" aria-pressed={idea.isComparing} onClick={() => idea.onCompare?.(!idea.isComparing)} className={cn('inline-flex h-7 max-sm:h-9 shrink-0 cursor-pointer items-center gap-1.5 whitespace-nowrap rounded-control border px-2.5 text-[12.5px]', idea.isComparing ? 'border-[var(--text)] bg-[var(--text)] text-[var(--panel)]' : 'border-hair bg-panel text-body hover:bg-panel-2')} data-testid="before-and-after-toggle">
                    <Columns2 size={13} className={idea.isComparing ? undefined : 'text-muted'} aria-hidden />
                    Before and after
                </button>
            )}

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
