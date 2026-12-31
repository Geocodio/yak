import { router } from '@inertiajs/react';
import { Button, Skeleton, TextInput, cn } from '@geocodio/console-ui';
import { ArrowLeft, SearchX, Unplug } from 'lucide-react';
import { useState } from 'react';
import { PersonAvatar } from '@/components/threads/environment/PersonAvatar';
import { useLinearAnswer } from '@/components/threads/linear/useLinearAnswer';
import { linearPeople } from '@/routes/threads';
import { pick } from '@/routes/threads/linear-people';
import type { LinearPerson } from '@/types/linear';
import { PanelMessage } from './PanelMessage';
import { useContentEntrance } from '@/lib/useContentEntrance';

/** "Pick yourself": who the viewer is in Linear, when they have another address there. */
export function LinearPersonPicker({ onClose }: { onClose: () => void }) {
    const { answer, retry } = useLinearAnswer<LinearPerson[]>(linearPeople.url());
    const [search, setSearch] = useState('');
    const [saving, setSaving] = useState<string | null>(null);
    const [error, setError] = useState<string | null>(null);
    const wanted = search.trim().toLowerCase();
    const people = (answer?.data ?? []).filter((person) => `${person.name} ${person.email}`.toLowerCase().includes(wanted));

    const entrance = useContentEntrance(answer?.data == null && answer?.state !== 'unreachable');

    const choose = (email: string) => {
        setSaving(email);
        setError(null);
        router.put(pick.url(), { email }, {
            preserveScroll: true,
            preserveState: true,
            only: ['linearTickets', 'errors'],
            onSuccess: onClose,
            onError: (errors) => setError(errors.email ?? 'Yak could not save that. Try again.'),
            onFinish: () => setSaving(null),
        });
    };

    return (
        <div className="flex min-h-0 flex-1 flex-col" data-testid="linear-person-picker">
            <div className="flex items-center gap-2 border-b border-hair py-2.5 pl-2 pr-3.5">
                <button type="button" onClick={onClose} aria-label="Back to the tickets" className="inline-flex size-8 shrink-0 cursor-pointer items-center justify-center rounded-control text-muted hover:bg-panel-2 hover:text-body">
                    <ArrowLeft size={16} aria-hidden="true" />
                </button>
                <h2 className="text-[14px] font-semibold text-body">Who are you in Linear?</h2>
            </div>
            <div className="px-3.5 py-3">
                <TextInput type="search" className="w-full" value={search} onChange={(event) => setSearch(event.target.value)} placeholder="Search by name or email" aria-label="Search people in Linear" autoFocus />
            </div>
            {error !== null && <p role="alert" className="px-3.5 pb-2 text-[12.5px] text-fail">{error}</p>}
            {answer?.data == null ? (
                answer?.state === 'unreachable' ? (
                    <PanelMessage icon={Unplug} title="Linear did not answer" testId="linear-people-failed" isAlert action={<Button variant="secondary" onClick={retry}>Try again</Button>}>The list of people is not here yet.</PanelMessage>
                ) : (
                    <div role="status" aria-label="Looking for the people in Linear" className="grid gap-4 px-3.5 py-2">
                        {['w-1/2', 'w-2/3', 'w-2/5'].map((width) => <Skeleton key={width} className={`h-4 ${width}`} />)}
                    </div>
                )
            ) : people.length === 0 ? (
                <PanelMessage icon={SearchX} title="Nobody matches" testId="linear-people-none">Search for another name or address.</PanelMessage>
            ) : (
                <ul className={cn('min-h-0 flex-1 overflow-y-auto border-t border-hair', entrance)}>
                    {people.map((person) => (
                        <li key={person.email} className="border-b border-hair last:border-b-0">
                            <button type="button" disabled={saving !== null} onClick={() => choose(person.email)} className="flex w-full cursor-pointer items-center gap-2.5 px-3.5 py-2.5 text-left hover:bg-panel-2 disabled:cursor-wait disabled:opacity-60" data-testid="linear-person">
                                <PersonAvatar name={person.name} size={24} />
                                <span className="min-w-0 flex-1 text-[13px] leading-[1.4]">
                                    <span className="block truncate font-medium text-body">{person.name}</span>
                                    <span className="block truncate text-[12px] text-muted">{person.email}</span>
                                </span>
                            </button>
                        </li>
                    ))}
                </ul>
            )}
        </div>
    );
}
