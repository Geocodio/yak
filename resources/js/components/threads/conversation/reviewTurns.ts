import type { ReviewAddress, ReviewEvent, ReviewTeammate } from '@/types/reviews';
import type { ReviewStatus } from '../../../threads/reviewStatus.ts';
import type { ThreadMessage } from '@/types/threads';

export type ReviewTurnStep = { text: string; isRunning: boolean };
export type ReviewTurn = { number: number; round: number; steps: ReviewTurnStep[]; /** The plan and the finished round this turn already tells, so the history does not say them twice. */ claims: string[] };

/** The message Yak starts a fix turn with; a person who asks for the same thing writes their own. */
const FIX_TURN = /^Fix the review feedback on #(\d+)$/;

type Message = Pick<ThreadMessage, 'id' | 'text' | 'intent' | 'authorName' | 'sentAt'>;

/** Whether Yak started this turn by itself to fix what a review found. */
export function isReviewTurn(message: { text?: string; intent?: string | null; authorName?: string | null }): boolean {
    return message.intent === 'address_review' && message.authorName === 'Yak' && FIX_TURN.test(message.text ?? '');
}

function numberOf(message: Message): number | null {
    return isReviewTurn(message) ? Number(message.text.match(FIX_TURN)?.[1]) : null;
}

/** The turns Yak started by itself to fix what a review found, by message id: the round, and what the turn did so far. */
export function reviewTurnsOf(messages: Message[], events: Pick<ReviewEvent, 'kind' | 'at' | 'pullRequest'>[], address: ReviewAddress | undefined, statuses: { number: number; status: ReviewStatus; teammates?: ReviewTeammate[] }[]): Map<string, ReviewTurn> {
    const addressing = messages.filter((message) => message.intent === 'address_review');
    const turns = new Map<string, ReviewTurn>();

    addressing.forEach((message, index) => {
        const number = numberOf(message);

        if (number === null) {
            return;
        }

        const startedAt = Date.parse(message.sentAt);
        const next = addressing[index + 1];
        const endedAt = next === undefined ? Infinity : Date.parse(next.sentAt);
        const reviewedAt = events.filter((event) => event.kind === 'review_posted' && event.pullRequest.number === number).map((event) => Date.parse(event.at));
        const plan = next === undefined && address?.plan?.pullRequests.some((pullRequest) => pullRequest.number === number) ? address.plan : null;
        const done = address?.rounds.find((round) => round.pullRequest.number === number && Date.parse(round.at) >= startedAt && Date.parse(round.at) < endedAt) ?? null;
        const status = next === undefined ? (statuses.find((entry) => entry.number === number)?.status.key ?? null) : null;
        const steps: ReviewTurnStep[] = [];

        if (plan !== null) {
            const logins = [...new Set(plan.items.map((item) => item.authorLogin).filter((login) => login !== null))];
            const teammates = statuses.find((entry) => entry.number === number)?.teammates ?? [];
            const asked = plan.items.filter((item) => item.authorLogin !== null).length;
            steps.push({ text: `${plan.items.length} ${plan.items.length === 1 ? 'item' : 'items'}${asked === 0 ? '' : `, ${asked} from ${logins.length === 1 ? (teammates.find(({ login }) => login.toLowerCase() === logins[0].toLowerCase())?.name ?? logins[0]) : 'teammates'}`}`, isRunning: false });
        }

        if (plan?.isRunning === true) {
            const settled = plan.items.filter((item) => !['queued', 'fixing', 'asking'].includes(item.status)).length;
            steps.push({ text: `Fixing ${Math.min(settled + 1, plan.items.length)} of ${plan.items.length}`, isRunning: true });
        } else if (plan !== null || done !== null) {
            const fixed = plan === null ? (done?.fixed ?? 0) : plan.items.filter((item) => item.status === 'fixed').length;
            steps.push({ text: fixed === 0 ? 'No changes' : `Fixed ${fixed}`, isRunning: false });
        }

        if (reviewedAt.some((at) => at > startedAt && at < endedAt)) {
            steps.push({ text: 'Checked the fixes', isRunning: false });
        } else if (status === 'checking' || (status === 'reviewing' && plan?.isRunning === false)) {
            steps.push({ text: 'Checking the fixes', isRunning: true });
        }

        turns.set(message.id, { number, round: Math.max(1, reviewedAt.filter((at) => at <= startedAt).length), steps, claims: [plan === null ? null : `plan-${plan.runId}`, done === null ? null : `round-${done.id}`].filter((key) => key !== null) });
    });

    return turns;
}
