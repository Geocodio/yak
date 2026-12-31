import { usePage } from '@inertiajs/react';
import { PersonAvatar } from '@/components/threads/environment/PersonAvatar';
import { YakMarkFace } from '@/components/brand/YakMark';
import type { SharedProps } from '@/types/shared';
import { usePullRequestFlow } from './PullRequestFlow';
import type { StatusBy } from './statusRows';
import { ActionLink } from './ui';

/** The button to the review page of a pull request. Nothing for a repository whose review page the person cannot open. */
export function ReviewPageLink({ url, label, size, className, wrapperClassName }: { url: string; label: string; size?: 'sm' | 'md'; className?: string; /** The space around the button, which goes away with it. */ wrapperClassName?: string }) {
    const href = usePage<{ reviewPages?: Record<string, string> }>().props.reviewPages?.[url];

    if (href === undefined) {
        return null;
    }

    const link = <ActionLink href={href} size={size} className={className} data-testid="review-page">{label}</ActionLink>;

    return wrapperClassName === undefined ? link : <div className={wrapperClassName}>{link}</div>;
}

/** The yak mark for Yak's work, a person's picture for theirs. */
export function StatusMarkBy({ by }: { by: StatusBy }) {
    const viewer = usePage<SharedProps>().props.auth.user;
    const flow = usePullRequestFlow();

    if (by === 'yak') {
        return <YakMarkFace className="block size-4" />;
    }

    const person = by.login === null ? null : flow.data?.reviewerOptions.find(({ login }) => login.toLowerCase() === by.login?.toLowerCase());

    return <PersonAvatar size={16} name={by.login === null ? (viewer?.name ?? 'You') : (person?.name ?? by.login)} avatarUrl={person?.avatarUrl} />;
}
