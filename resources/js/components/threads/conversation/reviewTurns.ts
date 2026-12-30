import type { ReviewAddress, ReviewEvent, ReviewTeammate } from '@/types/reviews';
import type { ReviewStatus } from '../../../threads/reviewStatus.ts';
import type { ThreadMessage } from '@/types/threads';

export type ReviewTurnStep = { text: string; isRunning: boolean };
export type ReviewTurn = { number: number; round: number; /** What a finished turn did: "5 fixed, 3 already fixed". */ result: string | null; steps: ReviewTurnStep[]; /** The plan and the finished round this turn already tells, so the history does not say them twice. */ claims: string[] };

/** The message Yak starts a fix turn with; a person who asks for the same thing writes their own. */
const FIX_TURN = /^Fix the (?:review )?feedback on #(\d+)$/;

type Message = Pick<ThreadMessage, 'id' | 'text' | 'intent' | 'authorName' | 'sentAt'>;

/** Whether Yak started this turn by itself to fix what a review found. */
export function isReviewTurn(message: { text?: string; intent?: string | null; authorName?: string | null }): boolean {
    return message.intent === 'address_review' && message.authorName === 'Yak' && FIX_TURN.test(message.text ?? '');
}

function numberOf(message: Message): number | null {
    return isReviewTurn(message) ? Number(message.text.match(FIX_TURN)?.[1]) : null;
}

/** The turns Yak started by itself to fix what a review found, by message id: the round, and what the turn did so far. */
export function reviewTurnsOf(messages: Message[], events: Pick<ReviewEvent, 'kind' | 'at' | 'pullRequest' | 'round'>[], address: ReviewAddress | undefined, statuses: { number: number; status: ReviewStatus; teammates?: ReviewTeammate[] }[]): Map<string, ReviewTurn> {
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
        const reviews = events.filter((event) => event.kind === 'review_posted' && event.pullRequest.number === number);
        const reviewsBefore = reviews.filter((event) => Date.parse(event.at) <= startedAt);
        const plan = next === undefined && address?.plan?.pullRequests.some((pullRequest) => pullRequest.number === number) ? address.plan : null;
        const done = address?.rounds.find((round) => round.pullRequest.number === number && Date.parse(round.at) >= startedAt && Date.parse(round.at) < endedAt) ?? null;
        const status = next === undefined ? (statuses.find((entry) => entry.number === number)?.status.key ?? null) : null;
        const steps: ReviewTurnStep[] = [];
        const isRunning = plan?.isRunning === true;

        if (isRunning) {
            const logins = [...new Set(plan.items.map((item) => item.authorLogin).filter((login) => login !== null))];
            const teammates = statuses.find((entry) => entry.number === number)?.teammates ?? [];
            const asked = plan.items.filter((item) => item.authorLogin !== null).length;
            steps.push({ text: `${plan.items.length} ${plan.items.length === 1 ? 'item' : 'items'}${asked === 0 ? '' : `, ${asked} from ${logins.length === 1 ? (teammates.find(({ login }) => login.toLowerCase() === logins[0].toLowerCase())?.name ?? logins[0]) : 'teammates'}`}`, isRunning: false });
        }

        if (isRunning) {
            const settled = plan.items.filter((item) => !['queued', 'fixing', 'asking'].includes(item.status)).length;
            steps.push({ text: `Fixing ${Math.min(settled + 1, plan.items.length)} of ${plan.items.length}`, isRunning: true });
        }

        // The review that checks the fixes is a line of its own once it is posted.
        const isChecked = reviews.some((event) => Date.parse(event.at) > startedAt && Date.parse(event.at) < endedAt);
        if (!isChecked && (status === 'checking' || (status === 'reviewing' && !isRunning))) {
            steps.push({ text: 'Checking the fixes', isRunning: true });
        }

        const count = (state: string) => plan?.items.filter((item) => item.status === state).length ?? 0;
        const [fixed, alreadyFixed] = done !== null ? [done.fixed, done.alreadyFixed] : [count('fixed'), count('handled')];
        const result = isRunning || (plan === null && done === null) ? null : [fixed > 0 ? `${fixed} fixed` : null, alreadyFixed > 0 ? `${alreadyFixed} already fixed` : null].filter(Boolean).join(', ') || 'No changes';

        turns.set(message.id, { number, round: reviewsBefore[reviewsBefore.length - 1]?.round ?? 1, result, steps, claims: [plan === null ? null : `plan-${plan.runId}`, done === null ? null : `round-${done.id}`].filter((key) => key !== null) });
    });

    return turns;
}
