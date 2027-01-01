import { Check } from 'lucide-react';
import { useMemo } from 'react';
import { PersonAvatar } from '@/components/threads/environment/PersonAvatar';
import { useThreadReviews } from '../reviewFocus';
import { viewsOf } from '../reviewTab';
import { tabMarkOf } from './feedbackWords';

/** On the tab itself: the picture of who waits for the person, and how much is open; a check when it can merge, "!" when Yak stopped. */
export function FeedbackTabBadge() {
    const reviews = useThreadReviews();
    const mark = useMemo(() => tabMarkOf(viewsOf(reviews)), [reviews]);

    switch (mark?.kind) {
        case undefined: return null;
        case 'ready': return <Check size={11} strokeWidth={3} aria-label="Ready to merge" className="text-ok" />;
        case 'alert': return <span className="text-warn">!</span>;
        default: return (
            <span className="inline-flex items-center gap-1 text-accent-text tabular-nums" data-testid="feedback-tab-badge">
                {mark?.person != null && <><PersonAvatar name={mark.person.name} avatarUrl={mark.person.avatarUrl} size={16} /><span className="sr-only">{mark.person.isViewer ? 'You wait' : `${mark.person.name} waits`} for an answer, </span></>}
                {mark?.open}
                <span className="sr-only"> open</span>
            </span>
        );
    }
}
