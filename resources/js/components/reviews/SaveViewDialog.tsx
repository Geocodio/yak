import { router } from '@inertiajs/react';
import { Button, Dialog, Field, TextInput } from '@geocodio/console-ui';
import { useState } from 'react';
import { store } from '@/routes/reviews/views';
import type { ReviewArrangement, SavedReviewView } from '@/types/reviewList';

export function SaveViewDialog({ arrangement, onSaved, onClose }: { arrangement: ReviewArrangement; onSaved: (view: SavedReviewView) => void; onClose: () => void }) {
    const [name, setName] = useState('');
    const [error, setError] = useState<string | null>(null);
    const [isSaving, setIsSaving] = useState(false);
    const save = () => {
        if (isSaving || name.trim() === '') {
            return;
        }
        router.post(store.url(), { ...arrangement, name: name.trim() }, {
            preserveState: true,
            preserveScroll: true,
            onStart: () => setIsSaving(true),
            onFinish: () => setIsSaving(false),
            onSuccess: (page) => {
                const saved = (page.props as unknown as { savedViews: SavedReviewView[] }).savedViews.at(-1);
                if (saved !== undefined) {
                    onSaved(saved);
                }
                onClose();
            },
            onError: (errors) => setError(errors.name ?? 'The view could not be saved.'),
        });
    };

    return (
        <Dialog
            open
            onOpenChange={(open) => !open && onClose()}
            title="Save view"
            footer={
                <>
                    <Button variant="secondary" onClick={onClose}>Cancel</Button>
                    <Button variant="primary" onClick={save} disabled={isSaving || name.trim() === ''} data-testid="review-view-save">Save view</Button>
                </>
            }
        >
            <form
                onSubmit={(event) => {
                    event.preventDefault();
                    save();
                }}
            >
                <Field label="Name" error={error ?? undefined}>
                    <TextInput value={name} maxLength={60} autoFocus onChange={(event) => setName(event.target.value)} data-testid="review-view-name" />
                </Field>
            </form>
        </Dialog>
    );
}
