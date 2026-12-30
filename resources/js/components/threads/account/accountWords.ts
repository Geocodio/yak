import type { AccountOption } from '@/types/threads';
import { resetLabel } from '../conversation/usageReset.ts';

/** From this share of a limit on, the account counts as almost out. */
const NEAR_LIMIT_PERCENT = 90;

/** The limit the account is closest to, once it is almost out; null while there is enough left. */
export function nearLimit(option: Pick<AccountOption, 'fiveHour' | 'week'>): string | null {
    const [percent, name] = (option.week ?? 0) > (option.fiveHour ?? 0) ? [option.week ?? 0, 'weekly'] : [option.fiveHour ?? 0, '5-hour'];

    return percent >= NEAR_LIMIT_PERCENT ? `${percent}% of the ${name} limit used` : null;
}

/** The line under an account in the menu: what it has used, or why it cannot be picked. */
export function usageLine(option: AccountOption, now: Date = new Date()): string {
    if (option.state === 'unusable') {
        return 'Needs a new secret';
    }

    if (option.state === 'at_limit') {
        return option.resetsAt === null ? 'At its limit' : `At its limit. ${resetLabel(option.resetsAt, now)}`;
    }

    if (!option.hasLimit) {
        return 'API key, no usage limit';
    }

    const parts = [option.fiveHour === null ? null : `5-hour ${option.fiveHour}%`, option.week === null ? null : `week ${option.week}%`].filter((part) => part !== null);

    return parts.length === 0 ? 'No usage read yet' : `${parts.join(' · ')} used`;
}

/** The other account whose limit resets first, when every one of them that works is at its limit. */
export function firstToReset(options: AccountOption[]): AccountOption | null {
    const others = options.filter((option) => !option.isCurrent && option.state !== 'unusable');

    return others.some((option) => option.state === 'ready') ? null : (others.filter((option) => option.resetsAt !== null).sort((one, other) => Date.parse(one.resetsAt!) - Date.parse(other.resetsAt!))[0] ?? null);
}
