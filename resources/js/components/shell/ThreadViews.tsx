import { router } from '@inertiajs/react';
import { Button, Checkbox, ConfirmDialog, Dialog, Field, Menu, TextInput, cn } from '@geocodio/console-ui';
import type { MenuItemSpec } from '@geocodio/console-ui';
import { EyeOff, MoreHorizontal, Pencil, Plus, RefreshCw, Trash2, Users } from 'lucide-react';
import { useRef, useState } from 'react';
import { isShowing, splitViews, type ListState } from '@/components/shell/savedViews';
import { refreshThreadList } from '@/lib/threadStar';
import { destroy, hidden, store, update } from '@/routes/threads/views';
import type { ThreadListView } from '@/types/shell';

const REQUEST = { preserveScroll: true, preserveState: true, onSuccess: refreshThreadList } as const;

type Editing = { kind: 'new' } | { kind: 'rename'; view: ThreadListView } | null;

/** Saves a new view of the list, or renames one. A shared view says that the new name is for everyone. */
function ViewNameDialog({ editing, current, hiddenViews, onClose }: { editing: Editing; current: ListState; hiddenViews: ThreadListView[]; onClose: () => void }) {
    const renaming = editing?.kind === 'rename' ? editing.view : null;
    const [name, setName] = useState(renaming?.name ?? '');
    const [isShared, setIsShared] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const [isSaving, setIsSaving] = useState(false);
    // The state updates on the next render; the ref stops a second Enter pressed before that.
    const isSendingRef = useRef(false);

    const save = () => {
        if (isSendingRef.current || name.trim() === '') {
            return;
        }
        isSendingRef.current = true;
        const options = {
            ...REQUEST,
            onStart: () => setIsSaving(true),
            onFinish: () => {
                isSendingRef.current = false;
                setIsSaving(false);
            },
            onSuccess: () => {
                refreshThreadList();
                onClose();
            },
            onError: (errors: Record<string, string>) => setError(errors.name ?? errors.filter ?? 'The view could not be saved.'),
        };

        if (renaming) {
            router.patch(update.url(renaming.id), { name }, options);
        } else {
            router.post(store.url(), { name, ...current, is_shared: isShared }, options);
        }
    };

    return (
        <Dialog
            open={editing !== null}
            onOpenChange={(open) => !open && onClose()}
            title={renaming ? 'Rename view' : 'Save view'}
            description={renaming?.isShared ? 'Shared with the team: the new name is for everyone.' : undefined}
            footer={
                <>
                    <Button variant="secondary" onClick={onClose}>Cancel</Button>
                    <Button variant="primary" onClick={save} disabled={isSaving || name.trim() === ''} data-testid="thread-view-save">
                        {renaming ? 'Rename' : 'Save view'}
                    </Button>
                </>
            }
        >
            <form
                className="flex flex-col gap-3"
                onSubmit={(event) => {
                    event.preventDefault();
                    save();
                }}
            >
                <Field label="Name" error={error ?? undefined}>
                    <TextInput value={name} maxLength={60} autoFocus onChange={(event) => setName(event.target.value)} data-testid="thread-view-name" />
                </Field>
                {renaming ? null : (
                    <div className="flex flex-col gap-0.5">
                        <Checkbox checked={isShared} onCheckedChange={setIsShared} label="Share with the team" data-testid="thread-view-share" />
                        <p className="pl-6 text-[12px] text-muted">Everyone sees it, and anyone can rename, change or delete it.</p>
                    </div>
                )}
            </form>
            {renaming === null && hiddenViews.length > 0 ? (
                <div className="mt-4 border-t border-hair pt-3" data-testid="thread-views-hidden">
                    <div className="pb-1 text-[11px] font-medium text-muted">Shared views you hid</div>
                    {hiddenViews.map((view) => (
                        <div key={view.id} className="flex items-center justify-between gap-2 py-1 text-[13px]">
                            <span className="min-w-0 truncate">
                                {view.name} <span className="text-muted">by {view.ownerName}</span>
                            </span>
                            <Button variant="secondary" onClick={() => router.post(hidden.url(view.id), {}, REQUEST)} data-testid={`thread-view-unhide-${view.id}`}>
                                Show
                            </Button>
                        </div>
                    ))}
                </div>
            ) : null}
        </Dialog>
    );
}

function menuItems(view: ThreadListView, isCurrent: boolean, current: ListState, onRename: () => void, onDelete: () => void): MenuItemSpec[] {
    const forEveryone = view.isShared ? ' for everyone' : '';
    const items: MenuItemSpec[] = [
        { key: 'update', label: `Update to the current filters${forEveryone}`, icon: <RefreshCw size={13} />, disabled: isCurrent, onSelect: () => router.patch(update.url(view.id), { ...current }, REQUEST), testId: `thread-view-update-${view.id}` },
        { key: 'rename', label: 'Rename…', icon: <Pencil size={13} />, onSelect: onRename, testId: `thread-view-rename-${view.id}` },
    ];

    if (view.isMine) {
        items.push({ key: 'share', label: view.isShared ? 'Stop sharing' : 'Share with the team', icon: <Users size={13} />, onSelect: () => router.patch(update.url(view.id), { is_shared: !view.isShared }, REQUEST), testId: `thread-view-share-${view.id}` });
    } else {
        items.push({ key: 'hide', label: 'Hide for me', icon: <EyeOff size={13} />, onSelect: () => router.post(hidden.url(view.id), {}, REQUEST), testId: `thread-view-hide-${view.id}` });
    }

    items.push({ key: 'delete', label: view.isShared ? 'Delete for everyone…' : 'Delete view…', icon: <Trash2 size={13} />, danger: true, dividerAbove: true, onSelect: onDelete, testId: `thread-view-delete-${view.id}` });

    return items;
}

/**
 * The saved views under the tabs: a pill per view shows its tab and filters, and a second click on the
 * showing view clears the filters again. A shared view carries a people icon, and its menu says that a
 * change is for everyone.
 */
export function ThreadViews({ views, current, onApply, onClear, canSave }: { views: ThreadListView[]; current: ListState; onApply: (view: ThreadListView) => void; onClear: () => void; canSave: boolean }) {
    const [editing, setEditing] = useState<Editing>(null);
    const [deleting, setDeleting] = useState<ThreadListView | null>(null);
    const { shown, hidden: hiddenViews } = splitViews(views);

    if (views.length === 0 && !canSave) {
        return null;
    }

    return (
        <>
            <div role="group" aria-label="Saved views" className="flex flex-wrap items-center gap-1" data-testid="thread-views">
                {shown.map((view) => {
                    const isCurrent = isShowing(view, current);

                    return (
                        <span key={view.id} className="group/view relative inline-flex" data-testid={`thread-view-${view.id}`}>
                            <button
                                type="button"
                                aria-pressed={isCurrent}
                                onClick={() => (isCurrent ? onClear() : onApply(view))}
                                title={view.isShared ? `Shared by ${view.ownerName}` : undefined}
                                className={cn(
                                    'inline-flex h-6 max-w-[160px] items-center gap-1 rounded-pill border pr-6 pl-2 text-[12px]',
                                    isCurrent ? 'border-accent bg-accent text-accent-ink' : 'border-hair bg-panel text-body hover:bg-panel-2',
                                )}
                                data-testid={`thread-view-pick-${view.id}`}
                            >
                                {view.isShared ? <Users size={11} className="shrink-0" aria-hidden /> : null}
                                <span className="truncate">{view.name}</span>
                                {view.isShared ? <span className="sr-only">, shared with the team</span> : null}
                            </button>
                            <Menu
                                trigger={<MoreHorizontal size={12} />}
                                aria-label={`More for view ${view.name}`}
                                align="start"
                                header={view.isShared ? 'Shared with the team' : 'Only you see this'}
                                className={cn('absolute top-0.5 right-0.5 h-5 w-5 rounded-pill border-0 bg-transparent px-0', isCurrent ? 'text-accent-ink hover:bg-white/20' : 'text-muted hover:bg-panel')}
                                items={menuItems(view, isCurrent, current, () => setEditing({ kind: 'rename', view }), () => setDeleting(view))}
                                data-testid={`thread-view-menu-${view.id}`}
                            />
                        </span>
                    );
                })}
                <button
                    type="button"
                    aria-label="Save view"
                    title="Save view"
                    onClick={() => setEditing({ kind: 'new' })}
                    className="inline-flex h-6 items-center gap-1 rounded-pill border border-dashed border-hair-strong px-1.5 text-[12px] text-muted hover:text-body"
                    data-testid="thread-view-new"
                >
                    <Plus size={12} aria-hidden />
                    {shown.length === 0 ? <span>Save view</span> : null}
                </button>
            </div>
            {editing !== null ? <ViewNameDialog key={editing.kind === 'rename' ? editing.view.id : 'new'} editing={editing} current={current} hiddenViews={hiddenViews} onClose={() => setEditing(null)} /> : null}
            <ConfirmDialog
                open={deleting !== null}
                onOpenChange={(open) => !open && setDeleting(null)}
                title={deleting?.isShared ? `Delete “${deleting.name}” for everyone?` : `Delete “${deleting?.name ?? ''}”?`}
                body={deleting?.isShared ? 'This view is shared with the team. It goes away for everyone. The threads stay.' : 'The view goes away. The threads stay.'}
                confirmLabel={deleting?.isShared ? 'Delete for everyone' : 'Delete view'}
                confirmTestId="thread-view-delete-confirm"
                onConfirm={() => {
                    if (deleting) {
                        router.delete(destroy.url(deleting.id), REQUEST);
                    }
                    setDeleting(null);
                }}
            />
        </>
    );
}
