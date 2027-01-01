import { Lock, Users } from 'lucide-react';
import type { ThreadData } from '@/types/threads';
import { ChoiceSwitch, type Choice } from './ChoiceSwitch';

type Visibility = ThreadData['visibility'];

const OPTIONS: Choice<Visibility>[] = [
    { value: 'team', label: 'Team', icon: Users },
    { value: 'private', label: 'Only me', icon: Lock },
];

/** Who can see the thread that starts: the team, or only the person who starts it. On a phone it takes the next row, so Start stays beside the modes. */
export function VisibilitySwitch({ value, onChange, isLocked, lockedReason = 'A follow-up of a private thread stays private.', className = 'max-sm:order-last' }: { value: Visibility; onChange: (value: Visibility) => void; isLocked: boolean; lockedReason?: string; className?: string }) {
    return <ChoiceSwitch label="Who can see this thread" testId="start-visibility" className={className} value={value} onChange={onChange} choices={OPTIONS.map((option) => (isLocked && option.value !== value ? { ...option, disabledReason: lockedReason } : option))} />;
}
