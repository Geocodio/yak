import { Check } from 'lucide-react';
import { useMemo } from 'react';
import { registerDockPanel } from '@/threads/panels';
import { ReviewPanel } from './ReviewPanel';
import { useThreadReviews } from './reviewFocus';
import { tabBadgeOf, viewsOf } from './reviewTab';

/** How many decisions need the person, a check when every pull request is ready to merge, or "!" when a review stopped. */
function ReviewBadge() {
    const reviews = useThreadReviews();
    const badge = useMemo(() => tabBadgeOf(viewsOf(reviews)), [reviews]);

    if (badge === null) {
        return null;
    }

    if (badge.kind === 'ready') {
        return <Check size={11} strokeWidth={3} aria-label="Ready to merge" className="text-ok" />;
    }

    return badge.kind === 'alert' ? <span className="text-warn">!</span> : <span className="text-accent-text">{badge.count}</span>;
}

registerDockPanel({ id: 'review', label: 'Feedback', order: 60, component: ReviewPanel, visible: (thread, page) => page.hasReviews || thread.pullRequestCount > 0, badge: ReviewBadge });
