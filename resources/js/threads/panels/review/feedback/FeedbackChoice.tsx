import { Button, Textarea, cn } from '@geocodio/console-ui';
import { useId, useState } from 'react';
import { PersonAvatar } from '@/components/threads/environment/PersonAvatar';
import { namesOf } from '@/threads/reviewStatus';
import type { FeedbackItem } from '@/types/feedback';
import { Sentence } from '../ReviewParts';
import { nameIn } from './feedbackWords';

/**
 * Two people want different things: the person picks whose way it is and says why. The others get that reason as a reply,
 * which the person reads before it goes out.
 */
export function FeedbackChoice({ members, onChoose }: { members: FeedbackItem[]; onChoose: (login: string | null, reason: string) => Promise<boolean> }) {
    const id = useId();
    const [picked, setPicked] = useState<string | null | undefined>(undefined);
    const [reason, setReason] = useState('');
    const [isSending, setIsSending] = useState(false);
    const people = members.map(({ author }) => author).filter((author, index, all) => all.findIndex(({ login }) => login === author.login) === index);
    const others = (login: string | null) => namesOf(people.filter((person) => person.login !== login).map(nameIn));
    const option = (login: string | null, title: string, lines: FeedbackItem[]) => {
        const waiting = people.length - (login === null ? 0 : 1);

        return (
            <label key={login ?? ''} className={cn('flex cursor-pointer items-start gap-2.5 rounded-card border p-3 text-[13px] leading-5 text-body has-focus-visible:outline-2 has-focus-visible:outline-accent max-sm:min-h-11', picked === login ? 'border-accent bg-accent-soft' : 'border-hair-strong bg-panel hover:bg-panel-2')} data-testid={`feedback-option-${login ?? 'nobody'}`}>
                <input type="radio" name={id} checked={picked === login} onChange={() => setPicked(login)} className="mt-1 accent-accent outline-none" />
                <span className="min-w-0 flex-1 [overflow-wrap:anywhere]">
                    <span className="flex items-center gap-1.5 font-semibold">{login !== null && <PersonAvatar name={title} avatarUrl={lines[0]?.author.avatarUrl} size={16} />}{title}</span>
                    {lines.map((item) => <span key={item.key} className="block"><Sentence text={item.sentence} /></span>)}
                    <span className="block text-[12.5px] text-muted">{START(others(login))} {waiting === 1 && others(login) !== 'you' ? 'gets' : 'get'} a reply with your reason</span>
                </span>
            </label>
        );
    };

    return (
        <form
            onSubmit={(event) => {
                event.preventDefault();
                setIsSending(true);
                void onChoose(picked ?? null, reason).then(() => setIsSending(false));
            }}
            data-testid="feedback-choice"
        >
            <fieldset disabled={isSending} className="m-0 grid min-w-0 gap-2 border-0 p-0">
                <legend className="mb-2 p-0 text-[13px] font-semibold text-body">Whose way is it?</legend>
                {people.map((person) => option(person.login, person.isViewer ? 'You' : person.name, members.filter(({ author }) => author.login === person.login)))}
                {option(null, 'Neither, keep it as it is', [])}
                <label htmlFor={`${id}-reason`} className="mt-1 text-[13px] text-muted">Why? You read the reply before it goes out.</label>
                <Textarea id={`${id}-reason`} rows={2} maxLength={2000} className="w-full" value={reason} onChange={(event) => setReason(event.target.value)} data-testid="feedback-choice-reason" />
                <div><Button type="submit" variant="primary" className="max-sm:h-11" pending={isSending} disabled={picked === undefined} data-testid="feedback-choose">Choose</Button></div>
            </fieldset>
        </form>
    );
}

const START = (text: string): string => text.charAt(0).toUpperCase() + text.slice(1);
