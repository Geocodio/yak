import { usePage } from '@inertiajs/react';
import { FolderMinus, FolderPlus } from 'lucide-react';
import { useState, type ReactNode, type RefObject } from 'react';
import { ProjectMenu, type ProjectMenuAction } from '@/components/projects/ProjectMenu';
import { NewProjectDialog } from '@/components/projects/ProjectNameForm';
import { useMoveThread } from '@/components/projects/thread/useThreadProject';
import type { ProjectRef } from '@/types/projects';
import type { SharedProps } from '@/types/shared';

type Props = { threadId: string; title: string; current: ProjectRef | null; open: boolean; onOpenChange: (open: boolean) => void; trigger?: ReactNode; anchor?: RefObject<HTMLElement | null>; align?: 'start' | 'end' };

/** Where the thread can go: the projects of the person, a search over all of them, a new one, or none. */
export function ThreadProjectMenu({ threadId, title, current, open, onOpenChange, trigger, anchor, align }: Props) {
    const { threadList } = usePage<SharedProps>().props;
    const { moveTo, moveToLinear, makeProject } = useMoveThread(threadId, current?.id ?? null);
    const [refused, setRefused] = useState<{ name: string; error: string } | null>(null);
    const make = (name: string) => makeProject(name, (error) => setRefused({ name, error }));
    // A title that is longer than a project's name can be is cut; the person can change it on the page of the project.
    const actions: ProjectMenuAction[] = [
        ...(current === null ? [] : [{ key: 'none', label: 'No project', detail: `Takes the thread out of ${current.name}`, icon: FolderMinus, onSelect: () => moveTo(null) }]),
        { key: 'make', label: 'Make this thread a project', detail: 'A new project with this thread in it', icon: FolderPlus, onSelect: () => make(title.slice(0, 100)) },
    ];

    return (
        <>
            <ProjectMenu
                label={current === null ? 'Add to a project' : 'Move to another project'}
                open={open}
                onOpenChange={onOpenChange}
                trigger={trigger}
                anchor={anchor}
                align={align}
                currentId={current?.id}
                yourIds={threadList?.projects?.yours.map((project) => project.id) ?? []}
                onPick={(project) => moveTo(project.id)}
                onPickLinear={(project) => moveToLinear(project.id)}
                onCreate={make}
                actions={actions}
            />
            {refused !== null && <NewProjectDialog open onOpenChange={(isOpen) => { if (!isOpen) { setRefused(null); } }} threadId={threadId} initialName={refused.name} initialError={refused.error} />}
        </>
    );
}
