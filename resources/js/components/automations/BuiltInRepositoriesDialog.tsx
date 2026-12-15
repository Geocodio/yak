import { Button, Checkbox, Dialog, TextInput } from '@geocodio/console-ui';
import { useState } from 'react';
import type { BuiltInAutomationRow } from '@/types/automations';
import { updateBuiltIn } from './automationActions';

/** Picks the repositories a built-in job works in. A repository that is added to Yak later is included. */
export function BuiltInRepositoriesDialog({ row, onClose }: { row: BuiltInAutomationRow; onClose: () => void }) {
    const [excluded, setExcluded] = useState(() => row.repositories.filter((repository) => repository.isExcluded).map((repository) => repository.slug));
    const [query, setQuery] = useState('');
    const [isSaving, setIsSaving] = useState(false);
    const shown = row.repositories.filter(({ slug }) => slug.toLowerCase().includes(query.trim().toLowerCase()));
    const included = row.repositories.length - excluded.length;

    return (
        <Dialog
            open
            onOpenChange={(open) => !open && onClose()}
            title={`Where “${row.name}” works`}
            description="A repository that you add to Yak later is included."
            footer={
                <>
                    <Button variant="tertiary" onClick={onClose}>Cancel</Button>
                    <Button
                        variant="primary"
                        pending={isSaving}
                        pendingLabel="Saving…"
                        onClick={() => {
                            setIsSaving(true);
                            updateBuiltIn(row.id, { excludedRepositories: excluded }, { onSuccess: onClose, onFinish: () => setIsSaving(false) });
                        }}
                        data-testid="built-in-repositories-save"
                    >
                        Save
                    </Button>
                </>
            }
        >
            {row.repositories.length > 7 && <TextInput aria-label="Search repositories" placeholder="Search repositories" value={query} onChange={(event) => setQuery(event.target.value)} className="mb-3" />}
            <ul className="flex max-h-[40dvh] flex-col gap-1 overflow-y-auto" aria-label="Repositories">
                {shown.map(({ slug }) => (
                    <li key={slug}>
                        <Checkbox label={slug} checked={!excluded.includes(slug)} onCheckedChange={(checked) => setExcluded(checked ? excluded.filter((each) => each !== slug) : [...excluded, slug])} />
                    </li>
                ))}
                {shown.length === 0 && <li className="py-2 text-[13px] text-muted">Nothing matches “{query}”.</li>}
            </ul>
            <p className="mt-3 text-[12px] text-faint" aria-live="polite">Works in {included} of {row.repositories.length}</p>
        </Dialog>
    );
}
