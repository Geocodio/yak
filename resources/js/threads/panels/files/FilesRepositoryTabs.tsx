import { cn } from '@geocodio/console-ui';
import type { KeyboardEvent } from 'react';
import { RepositoryAvatar } from '@/components/threads/RepositoryAvatar';
import type { ThreadRepositoryData } from '@/types/threads';

/** One tab for each repository of the thread; the primary one is `null`. Arrow keys move between tabs. */
export function FilesRepositoryTabs({ repositories, primary, selected, onSelect }: { repositories: ThreadRepositoryData[]; primary: string; selected: string | null; onSelect: (repo: string | null) => void }) {
    const current = selected ?? primary;
    const move = (event: KeyboardEvent<HTMLDivElement>) => {
        const step = event.key === 'ArrowRight' ? 1 : event.key === 'ArrowLeft' ? -1 : 0;
        if (step === 0) {
            return;
        }
        event.preventDefault();
        const index = repositories.findIndex((entry) => entry.repo === current);
        const next = repositories[(index + step + repositories.length) % repositories.length];
        onSelect(next.repo === primary ? null : next.repo);
        // The panel builds its tabs again for another repository, so the new tab is looked up in the page.
        requestAnimationFrame(() => document.querySelector<HTMLElement>(`[role="tab"][data-repo="${CSS.escape(next.repo)}"]`)?.focus());
    };

    return (
        <div role="tablist" aria-label="Repository" onKeyDown={move} className="flex shrink-0 gap-1 overflow-x-auto border-b border-hair bg-app px-3 py-2 [scrollbar-width:thin]" data-testid="files-repository-tabs">
            {repositories.map((entry) => {
                const isSelected = entry.repo === current;

                return (
                    <button
                        key={entry.repo}
                        type="button"
                        role="tab"
                        aria-selected={isSelected}
                        tabIndex={isSelected ? 0 : -1}
                        data-repo={entry.repo}
                        data-testid={`files-tab-${entry.repo}`}
                        title={entry.repo}
                        onClick={() => onSelect(entry.repo === primary ? null : entry.repo)}
                        className={cn(
                            'inline-flex max-w-[14rem] shrink-0 cursor-pointer items-center gap-1.5 rounded-chip border px-2.5 py-1 text-[12px] transition-colors duration-150 motion-reduce:transition-none',
                            entry.role === 'context' ? 'border-dashed border-hair' : 'border-hair',
                            isSelected ? 'bg-panel font-medium text-body' : 'text-muted hover:text-body',
                        )}
                    >
                        <RepositoryAvatar repo={entry.repo} size="sm" />
                        <span className="truncate">{entry.repo.split('/').pop()}</span>
                    </button>
                );
            })}
        </div>
    );
}
