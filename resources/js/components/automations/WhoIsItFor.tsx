import { Lock, Users } from 'lucide-react';
import { Segmented } from '@/components/connections/Segmented';
import { whoLine } from './automationText';

type Props = {
    isPrivate: boolean;
    onChange: (isPrivate: boolean) => void;
    /** False while Yak has no shared account. */
    canBeTeam: boolean;
    /** False for an automation of somebody else. */
    canBePrivate?: boolean;
    disabled?: boolean;
};

/** "Only me" or "Team", with one line that says what it means. The place it stands in is a wrapping flex row and has the label. */
export function WhoIsItFor({ isPrivate, onChange, canBeTeam, canBePrivate = true, disabled }: Props) {
    return (
        <>
            <Segmented
                label="Who is it for?"
                value={isPrivate ? 'me' : 'team'}
                disabled={disabled}
                options={[
                    { value: 'me', label: 'Only me', icon: <Lock size={14} aria-hidden="true" />, disabled: !isPrivate && !canBePrivate },
                    { value: 'team', label: 'Team', icon: <Users size={14} aria-hidden="true" />, disabled: isPrivate && !canBeTeam },
                ]}
                onChange={(value) => onChange(value === 'me')}
            />
            <span className="min-w-0 text-[12.5px] text-muted" aria-live="polite">{whoLine(isPrivate, canBeTeam, canBePrivate)}</span>
        </>
    );
}
