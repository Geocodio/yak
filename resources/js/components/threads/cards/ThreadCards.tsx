import { ConnectionRequestCards } from '@/components/threads/cards/ConnectionRequestCards';
import { SecretRequestCards, useSecretRequests } from '@/components/threads/cards/SecretRequestCards';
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
import { hasPictures } from '@/components/tasks/questions/answers';
import { cn } from '@geocodio/console-ui';
import type { ConnectionRequest } from '@/types/redesign';
import type { ThreadPageData } from '@/types/threads';
import type { ReactNode } from 'react';

type Props = {
    page: Pick<ThreadPageData, 'thread' | 'card' | 'repositoryQuestion' | 'earlyWarning' | 'coOwner' | 'stopped' | 'actions' | 'isExpiredCoOwnerStop' | 'ciChecks'> & { linearIssueCheck?: ThreadPageData['linearIssueCheck'] } & { existingWorkRun?: ThreadPageData['existingWorkRun']; request?: ThreadPageData['request']; automationCard?: ThreadPageData['automationCard']; question?: ThreadPageData['question']; composer?: Pick<ThreadPageData['composer'], 'state'> };
    /** The review bar of the thread's pull requests; it does not pause the turn, so it stands beside whatever other card there is. */
    reviewBar?: ReactNode;
    /** Sub-threads that could not start, above the review. */
    failedStartBar?: ReactNode;
    /** Sign-in and sensitive-connection cards; they sit above the one card. */
    connectionRequests?: ConnectionRequest[];
    onOpenChanges: () => void;
    onMove: () => void;
    /** Opens the log of the latest run; null when the thread has no run. */
    onShowLog: (() => void) | null;
    /** The open question as one line, so the conversation has the room. */
    isQuestionFolded?: boolean;
    onQuestionFoldChange?: (isFolded: boolean) => void;
    /** Inside the conversation's scroll area: the page lends it the scroller's padding. */
    isInline?: boolean;
};

/** Whether the thread's card is the question form. */
export function isQuestionShown({ question = null, existingWorkRun = null, composer }: Pick<Props['page'], 'question' | 'existingWorkRun' | 'composer'>): boolean {
    return question !== null && existingWorkRun === null && composer?.state !== 'readonly';
}

/** The one card above the composer: the questions Yak waits on, the repository question, the early warning, the co-owner decision or the stop. Outside the conversation the card scrolls on its own, so a long card (many repositories) never pushes its buttons below the window. */
export function ThreadCards({ page, reviewBar = null, failedStartBar = null, connectionRequests = [], onOpenChanges, onMove, onShowLog, isQuestionFolded = false, onQuestionFoldChange = () => undefined, isInline = false }: Props) {
    const { thread, card, repositoryQuestion, earlyWarning, coOwner, stopped, actions, isExpiredCoOwnerStop, request, ciChecks, automationCard, existingWorkRun = null, question = null, composer, linearIssueCheck = null } = page;
    const linearCheck = linearIssueCheck === null ? null : <div id="card-linear-check"><LinearIssueCheckCard threadId={thread.id} check={linearIssueCheck} /></div>;
    const proposal = automationCard && (automationCard.isActive || automationCard.canTurnOn) ? <div id="card-automation"><AutomationCard card={automationCard} /></div> : null;
    const reviewCard = reviewBar;
    const secretRequests = useSecretRequests();
    let content = null;
    let anchor = '';

    if (existingWorkRun !== null) {
        anchor = 'card-existing-work';
        content = <ExistingWorkCard threadId={thread.id} run={existingWorkRun} />;
    } else if (question !== null && isQuestionShown(page)) {
        const isLive = composer?.state === 'working';
        content = <QuestionsForm key={question.taskId} threadId={thread.id} questions={question.questions} isFolded={isQuestionFolded} onFoldChange={onQuestionFoldChange} isLive={isLive} footer={isLive ? 'The time limit pauses while Yak waits. If the sandbox has to sleep, the question stays here and your answer wakes it.' : undefined} />;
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

    const isOpenQuestion = isQuestionShown(page) && !isQuestionFolded;

    if (content === null && reviewCard === null && failedStartBar === null && proposal === null && linearCheck === null && connectionRequests.length === 0 && secretRequests.length === 0) {
        return null;
    }

    return (
        // An open question may take the height that the conversation has; any other card stops at a part of the window.
        <div className={cn('thread-cards', isInline ? 'pt-4' : 'overflow-y-auto bg-app px-4 py-3 outline-none sm:px-8', !isInline && (isOpenQuestion ? 'flex min-h-0 flex-col short:py-1.5' : 'max-h-[60dvh] shrink-0'))} data-testid="thread-cards">
            <div className={cn('mx-auto flex w-full flex-col gap-3', isOpenQuestion && !isInline && 'min-h-0', isOpenQuestion && hasPictures(question?.questions ?? []) ? 'max-w-[1240px]' : 'max-w-[820px]')}>
                <ConnectionRequestCards threadId={thread.id} requests={connectionRequests} />
                <SecretRequestCards threadId={thread.id} requests={secretRequests} />
                {proposal}
                {linearCheck}
                {failedStartBar}
                {reviewCard}
                {content !== null && <div id={anchor === '' ? undefined : anchor} className={isOpenQuestion ? 'flex min-h-0 flex-col' : undefined}>{content}</div>}
            </div>
        </div>
    );
}
