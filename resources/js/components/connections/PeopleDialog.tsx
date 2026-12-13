import { Button, Checkbox, Dialog, TextInput } from '@geocodio/console-ui';
import { useEffect, useMemo, useState } from 'react';
import type { ConnectionPerson } from '@/types/connections';

/** A list of checkboxes for the people who may use a connection. It filters itself once it is longer than a handful. */
export function PeopleChecklist({ people, ids, onChange }: { people: ConnectionPerson[]; ids: number[]; onChange: (ids: number[]) => void }) {
    const [query, setQuery] = useState('');
    const shown = useMemo(() => people.filter((person) => person.name.toLowerCase().includes(query.trim().toLowerCase())), [people, query]);
    const toggle = (id: number, checked: boolean) => onChange(checked ? [...ids, id] : ids.filter((candidate) => candidate !== id));

    return (
        <div>
            {people.length > 7 && <TextInput aria-label="Search people" placeholder="Search people" value={query} onChange={(event) => setQuery(event.target.value)} className="mb-3" />}
            <ul className="flex max-h-[40dvh] flex-col gap-1 overflow-y-auto" aria-label="People">
                {shown.map((person) => (
                    <li key={person.id}>
                        <Checkbox label={person.name} checked={ids.includes(person.id)} onCheckedChange={(checked) => toggle(person.id, checked)} />
                    </li>
                ))}
                {shown.length === 0 && <li className="py-2 text-[13px] text-muted">{people.length === 0 ? 'Nobody else has signed in to Yak yet.' : `Nobody matches "${query}".`}</li>}
            </ul>
            <p className="mt-3 text-[12px] text-faint" aria-live="polite">{ids.length === 1 ? '1 person chosen' : `${ids.length} people chosen`}</p>
        </div>
    );
}

/** Picks the people who may use a connection and saves them in one go. */
export function PeopleDialog({ open, onOpenChange, title, people, selectedIds, isSaving, onSave }: { open: boolean; onOpenChange: (open: boolean) => void; title: string; people: ConnectionPerson[]; selectedIds: number[]; isSaving: boolean; onSave: (ids: number[]) => void }) {
    const [ids, setIds] = useState<number[]>(selectedIds);

    useEffect(() => {
        if (open) {
            setIds(selectedIds);
        }
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [open]);

    return (
        <Dialog
            open={open}
            onOpenChange={onOpenChange}
            title={title}
            description="Only these people, and automations they turned on, can use it."
            footer={
                <>
                    <Button variant="tertiary" onClick={() => onOpenChange(false)}>Cancel</Button>
                    <Button variant="primary" pending={isSaving} pendingLabel="Saving…" onClick={() => onSave(ids)} data-testid="connection-people-save">Save</Button>
                </>
            }
        >
            <PeopleChecklist people={people} ids={ids} onChange={setIds} />
        </Dialog>
    );
}
