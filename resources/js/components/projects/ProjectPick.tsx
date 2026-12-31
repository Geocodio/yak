import { Popover } from '@base-ui/react/popover';
import { usePage } from '@inertiajs/react';
import { ChevronDown, X } from 'lucide-react';
import { useState } from 'react';
import { ProjectMark } from '@/components/projects/ProjectMark';
import { ProjectMenu } from '@/components/projects/ProjectMenu';
import { shownThreadList } from '@/components/shell/useThreadList';
import type { ProjectRef } from '@/types/projects';
import type { SharedProps } from '@/types/shared';
import { CHIP_TRIGGER } from '@/components/threads/start/chipStyles';

/** The project that a new thread starts in. It stays out of the form until the team has a project. */
export function ProjectPick({ value, onChange, disabled }: { value: ProjectRef | null; onChange: (project: ProjectRef | null) => void; disabled: boolean }) {
    const { threadList } = usePage<SharedProps>().props;
    const projects = (shownThreadList() ?? threadList)?.projects;
    const [isOpen, setIsOpen] = useState(false);

    if (value === null && (projects?.openCount ?? 0) === 0) {
        return null;
    }

    return (
        <div className="flex flex-wrap items-center gap-2 border-t border-hair px-3.5 py-2 text-[12.5px] text-muted" data-testid="start-project">
            <span>Project</span>
            <ProjectMenu
                label="Pick a project"
                open={isOpen}
                onOpenChange={setIsOpen}
                currentId={value?.id ?? null}
                yourIds={(projects?.yours ?? []).map(({ id }) => id)}
                onPick={({ id, name, tone, isClosed }) => onChange({ id, name, tone, isClosed })}
                actions={value === null ? [] : [{ key: 'none', label: 'No project', icon: X, onSelect: () => onChange(null) }]}
                trigger={
                    <Popover.Trigger disabled={disabled} aria-label={value === null ? 'Project: none' : `Project: ${value.name}`} className={`${CHIP_TRIGGER} pl-2 max-sm:h-10`} data-testid="start-project-pick">
                        {value !== null && <ProjectMark tone={value.tone} size={14} />}
                        <span className="truncate">{value?.name ?? 'None'}</span>
                        <ChevronDown size={13} className="shrink-0 text-muted" aria-hidden />
                    </Popover.Trigger>
                }
            />
            {value !== null && <span data-testid="start-project-note">{value.isClosed ? 'Your thread opens it again.' : 'It gets the files, the instructions and the decisions.'} The whole team sees it.</span>}
        </div>
    );
}
