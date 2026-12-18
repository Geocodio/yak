import { ConnectionRequestCards } from '@/components/threads/cards/ConnectionRequestCards';
import { WORKSPACE_SLUG } from '@/threads/workspaceRepository';
import { AutomationCard } from '@/components/threads/cards/AutomationCard';
import { CiChecksCard } from '@/components/threads/cards/CiChecksCard';
import { QuestionsForm } from '@/components/tasks/QuestionsForm';
import { CoOwnerCard } from '@/components/threads/cards/CoOwnerCard';
import { LinearIssueCheckCard } from '@/components/threads/cards/LinearIssueCheckCard';
import { ExistingWorkCard } from '@/components/threads/cards/ExistingWorkCard';
import { EarlyWarningCard } from '@/components/threads/cards/EarlyWarningCard';
import { RepositoryQuestionCard } from '@/components/threads/cards/RepositoryQuestionCard';
import { StopCard } from '@/components/threads/cards/StopCard';
import { edit as editRepository } from '@/routes/repos';
import type { ConnectionRequest } from '@/types/redesign';
import type { ThreadPageData } from '@/types/threads';
import type { AddressQuestions } from '@/types/reviews';
import { ReviewQuestionsCard } from '@/components/threads/reviews/ReviewQuestionsCard';

type Props = {
    page: Pick<ThreadPageData, 'thread' | 'card' | 'repositoryQuestion' | 'earlyWarning' | 'coOwner' | 'stopped' | 'actions' | 'isExpiredCoOwnerStop' | 'ciChecks'> & { linearIssueCheck?: ThreadPageData['linearIssueCheck'] } & { existingWorkRun?: ThreadPageData['existingWorkRun']; request?: ThreadPageData['request']; automationCard?: ThreadPageData['automationCard']; question?: ThreadPageData['question']; reviewQuestions?: AddressQuestions | null; composer?: Pick<ThreadPageData['composer'], 'state'> };
    /** Sign-in and sensitive-connection cards; they sit above the one card. */
    connectionRequests?: ConnectionRequest[];
    onOpenChanges: () => void;
    onMove: () => void;
    /** Opens the log of the latest run; null when the thread has no run. */
    onShowLog: (() => void) | null;
    /** Inside the conversation's scroll area: the page lends it the scroller's padding. */
    isInline?: boolean;
};

/** The one card above the composer: the questions Yak waits on, the repository question, the early warning, the co-owner decision or the stop. Outside the conversation the card scrolls on its own, so a long card (many repositories) never pushes its buttons below the window. */
export function ThreadCards({ page, connectionRequests = [], onOpenChanges, onMove, onShowLog, isInline = false }: Props) {
    const { thread, card, repositoryQuestion, earlyWarning, coOwner, stopped, actions, isExpiredCoOwnerStop, request, ciChecks, automationCard, existingWorkRun = null, question = null, reviewQuestions = null, composer, linearIssueCheck = null } = page;
    const linearCheck = linearIssueCheck === null ? null : <div id="card-linear-check"><LinearIssueCheckCard threadId={thread.id} check={linearIssueCheck} /></div>;
    const proposal = automationCard && (automationCard.isActive || automationCard.canTurnOn) ? <div id="card-automation"><AutomationCard card={automationCard} /></div> : null;
    // The review question card does not pause the turn, so it stands beside whatever other card there is.
    const reviewCard = reviewQuestions !== null && composer?.state !== 'readonly' ? <ReviewQuestionsCard key={reviewQuestions.id} threadId={thread.id} questions={reviewQuestions} /> : null;
    let content = null;
    let anchor = '';

    if (existingWorkRun !== null) {
        anchor = 'card-existing-work';
        content = <ExistingWorkCard threadId={thread.id} run={existingWorkRun} />;
    } else if (question !== null && composer?.state !== 'readonly') {
        const isLive = composer?.state === 'working';
        content = <QuestionsForm key={question.taskId} threadId={thread.id} questions={question.questions} isLive={isLive} footer={isLive ? 'The time limit pauses while Yak waits. If the sandbox has to sleep, the question stays here and your answer wakes it.' : undefined} />;
    } else if (card === 'repository_question' && repositoryQuestion !== null) {
        anchor = 'card-repository-question';
        content = <RepositoryQuestionCard threadId={thread.id} question={repositoryQuestion} sourceKey={request?.source.key} canCancel={actions.canCancel} />;
    } else if (card === 'early_warning' && earlyWarning !== null) {
        anchor = 'card-early-warning';
        content = <EarlyWarningCard threadId={thread.id} warning={earlyWarning} />;
    } else if (card === 'co_owner' && coOwner !== null) {
        anchor = 'card-co-owner';
        content = <CoOwnerCard threadId={thread.id} coOwner={coOwner} repoUrl={thread.repo === 'unknown' || thread.repo === WORKSPACE_SLUG ? null : editRepository.url(thread.repo)} onOpenChanges={onOpenChanges} />;
    } else if (card === 'ci_checks' && ciChecks !== null) {
        anchor = 'card-ci-checks';
        content = <CiChecksCard threadId={thread.id} ciChecks={ciChecks} actions={actions} onShowLog={onShowLog} />;
    } else if (card === 'stopped' && stopped !== null) {
        anchor = 'card-stop';
        content = <StopCard threadId={thread.id} stopped={stopped} actions={actions} onMove={onMove} onShowLog={onShowLog} title={isExpiredCoOwnerStop ? 'The co-owner request expired' : undefined} />;
    }

    if (content === null && reviewCard === null && proposal === null && linearCheck === null && connectionRequests.length === 0) {
        return null;
    }

    return (
        <div className={isInline ? 'pt-4' : 'max-h-[60dvh] shrink-0 overflow-y-auto bg-app px-4 py-3 sm:px-8'} data-testid="thread-cards">
            <div className="mx-auto flex max-w-[820px] flex-col gap-3">
                <ConnectionRequestCards threadId={thread.id} requests={connectionRequests} />
                {proposal}
                {linearCheck}
                {reviewCard}
                {content !== null && <div id={anchor === '' ? undefined : anchor}>{content}</div>}
            </div>
        </div>
    );
}
