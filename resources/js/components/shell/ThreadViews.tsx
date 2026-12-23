import { router } from '@inertiajs/react';
import { Button, Checkbox, ConfirmDialog, Dialog, Field, TextInput } from '@geocodio/console-ui';
import { useRef, useState, type ReactNode } from 'react';
import { splitViews, viewFields, type ListState } from '@/components/shell/savedViews';
import type { MenuAction, MenuSection } from '@/components/viewMenu/menuSpec';
import { refreshThreadList } from '@/lib/threadStar';
import { destroy, hidden, store, update } from '@/routes/threads/views';
import type { SharedProps } from '@/types/shared';
import type { ThreadListView } from '@/types/shell';

const REQUEST = { preserveScroll: true, preserveState: true, onSuccess: refreshThreadList } as const;

type Editing = { kind: 'new' } | { kind: 'rename'; view: ThreadListView } | null;

/** Saves a new view of the list, or renames one. A shared view says that the new name is for everyone. */
function ViewNameDialog({ editing, current, hiddenViews, onSaved, onClose }: { editing: Editing; current: ListState; hiddenViews: ThreadListView[]; onSaved: (id: number) => void; onClose: () => void }) {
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
            router.post(store.url(), { name, ...viewFields(current), is_shared: isShared }, {
                ...options,
                onSuccess: (page) => {
                    // The list shows what was saved, so it goes on under the new name: the newest view of the person's own.
                    const made = (page.props as unknown as SharedProps).threadList?.views.filter((view) => view.isMine).at(-1);
                    options.onSuccess();
                    if (made?.name === name.trim()) {
                        onSaved(made.id);
                    }
                },
            });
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

/**
 * What a person can do with the saved views, for the bottom of the view menu, and the dialogs those entries open. The
 * entries about a view are about the one that shows. Shared views say that a change is for everyone.
 */
export function useThreadViewActions({ views, active, isEdited, current, onSaved, onLeave }: { views: ThreadListView[]; active: ThreadListView | null; isEdited: boolean; current: ListState; onSaved: (id: number) => void; onLeave: () => void }): { section: MenuSection; dialogs: ReactNode } {
    const [editing, setEditing] = useState<Editing>(null);
    const [deleting, setDeleting] = useState<ThreadListView | null>(null);
    const forEveryone = active?.isShared ? ' for everyone' : '';
    const action = (key: string, label: string, onSelect: () => void, isDanger = false): MenuAction => ({ kind: 'action', key, label, onSelect, isDanger, testId: `thread-view-${key}` });
    const entries: MenuSection['entries'] = [];

    if (active !== null && isEdited) {
        entries.push(action('update', `Update “${active.name}”${forEveryone}`, () => router.patch(update.url(active.id), viewFields(current), REQUEST)));
    }
    entries.push(action('new', 'Save as new view…', () => setEditing({ kind: 'new' })));

    if (active !== null) {
        entries.push({
            kind: 'submenu',
            key: 'manage',
            label: `“${active.name}”`,
            value: active.isShared ? 'Shared' : 'Only you',
            testId: 'thread-view-manage',
            sections: [
                {
                    key: 'manage',
                    title: active.isShared ? 'Shared with the team' : 'Only you see this',
                    entries: [
                        action('rename', 'Rename…', () => setEditing({ kind: 'rename', view: active })),
                        active.isMine
                            ? action('share', active.isShared ? 'Stop sharing' : 'Share with the team', () => router.patch(update.url(active.id), { is_shared: !active.isShared }, REQUEST))
                            : action('hide', 'Hide for me', () => { router.post(hidden.url(active.id), {}, REQUEST); onLeave(); }),
                    ],
                },
                { key: 'delete', entries: [action('delete', active.isShared ? 'Delete for everyone…' : 'Delete view…', () => setDeleting(active), true)] },
            ],
        });
    }

    return {
        section: { key: 'actions', entries },
        dialogs: (
            <>
                {editing !== null ? <ViewNameDialog key={editing.kind === 'rename' ? editing.view.id : 'new'} editing={editing} current={current} hiddenViews={splitViews(views).hidden} onSaved={onSaved} onClose={() => setEditing(null)} /> : null}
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
                            onLeave();
                        }
                        setDeleting(null);
                    }}
                />
            </>
        ),
    };
}
