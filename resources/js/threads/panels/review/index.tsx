import { registerDockPanel } from '@/threads/panels';
import { ReviewPanel } from './ReviewPanel';
import { FeedbackTabBadge } from './feedback/FeedbackTabBadge';

registerDockPanel({ id: 'review', label: 'Feedback', order: 60, component: ReviewPanel, visible: (thread, page) => page.hasReviews || thread.pullRequestCount > 0, badge: FeedbackTabBadge });
