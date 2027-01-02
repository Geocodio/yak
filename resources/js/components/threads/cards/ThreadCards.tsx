import { ClaudeWaitCard } from '@/components/threads/cards/ClaudeWaitCard';
import { ConnectionRequestCards } from '@/components/threads/cards/ConnectionRequestCards';
import { SecretRequestCards, useSecretRequests } from '@/components/threads/cards/SecretRequestCards';
import { WORKSPACE_SLUG } from '@/threads/workspaceRepository';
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
import { useContext, type ReactNode } from 'react';
import type { FormStatus } from './answerLineWords';
import { QuestionPinContext } from './questionPin';

type Props = {
    page: Pick<ThreadPageData, 'thread' | 'card' | 'repositoryQuestion' | 'earlyWarning' | 'coOwner' | 'stopped' | 'actions' | 'isExpiredCoOwnerStop' | 'ciChecks'> & { linearIssueCheck?: ThreadPageData['linearIssueCheck'] } & { existingWorkRun?: ThreadPageData['existingWorkRun']; canDrive?: boolean; claudeWait?: ThreadPageData['claudeWait']; request?: ThreadPageData['request']; question?: ThreadPageData['question']; composer?: Pick<ThreadPageData['composer'], 'state'> };
    /** The review bar of the thread's pull requests; it does not pause the turn, so it stands beside whatever other card there is. */
    reviewBar?: ReactNode;
    /** The automation that the thread proposed, where no scrolling conversation holds it. */
    automation?: ReactNode;
    /** Sub-threads that could not start, above the review. */
    failedStartBar?: ReactNode;
    /** Sign-in and sensitive-connection cards; they sit above the one card. */
    connectionRequests?: ConnectionRequest[];
    onOpenChanges: () => void;
    onMove: () => void;
    /** Opens the log of the latest run; null when the thread has no run. */
    onShowLog: (() => void) | null;
    /** The question stands at the end of the thread and the rest above the composer, so each place draws its own part. */
    part: 'question' | 'rest';
    onFormStatusChange?: (status: FormStatus) => void;
    /** Inside the conversation's scroll area: the page lends it the scroller's padding. */
    isInline?: boolean;
};

/** Whether the thread's card is the question form. */
export function isQuestionShown({ question = null, existingWorkRun = null, composer }: Pick<Props['page'], 'question' | 'existingWorkRun' | 'composer'>): boolean {
    return question !== null && existingWorkRun === null && composer?.state !== 'readonly';
}

/** Whether the thread's card asks the person something: the question form or the repository question. */
export function isQuestionCard(page: Pick<Props['page'], 'question' | 'existingWorkRun' | 'composer' | 'card' | 'repositoryQuestion'>): boolean {
    return isQuestionShown(page) || ((page.existingWorkRun ?? null) === null && page.card === 'repository_question' && page.repositoryQuestion !== null);
}

/** The one card of the thread: the questions Yak waits on, the repository question, the early warning, the co-owner decision or the stop. A card above the composer, and a pinned question, scrolls on its own, so a long card (many repositories) never pushes its buttons below the window. */
export function ThreadCards({ page, reviewBar = null, automation = null, failedStartBar = null, connectionRequests = [], onOpenChanges, onMove, onShowLog, part, onFormStatusChange, isInline = false }: Props) {
    const { thread, card, repositoryQuestion, earlyWarning, coOwner, stopped, actions, isExpiredCoOwnerStop, request, ciChecks, existingWorkRun = null, question = null, composer, linearIssueCheck = null, claudeWait = null, canDrive = false } = page;
    const linearCheck = linearIssueCheck === null ? null : <div id="card-linear-check"><LinearIssueCheckCard threadId={thread.id} check={linearIssueCheck} /></div>;
    const reviewCard = reviewBar;
    const secretRequests = useSecretRequests();
    let content = null;
    let anchor = '';

    if (existingWorkRun !== null) {
        anchor = 'card-existing-work';
        content = <ExistingWorkCard threadId={thread.id} run={existingWorkRun} />;
    } else if (question !== null && isQuestionShown(page)) {
        const isLive = composer?.state === 'working';
        content = <QuestionsForm key={question.taskId} threadId={thread.id} questions={question.questions} onStatusChange={onFormStatusChange} isLive={isLive} />;
    } else if (claudeWait !== null) {
        anchor = 'card-claude-wait';
        content = <ClaudeWaitCard threadId={thread.id} wait={claudeWait} canDrive={canDrive} />;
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

    const isPinned = useContext(QuestionPinContext)?.isPinned === true;

    if (part === 'question') {
        const isForm = isQuestionShown(page);
        const isPicture = isForm && hasPictures(question?.questions ?? []);

        return !isQuestionCard(page) ? null : (
            <div className={cn('thread-cards @container pt-4', isPinned && 'flex min-h-0 flex-auto flex-col', isPinned && !isForm && 'overflow-y-auto')} data-testid="thread-cards">
                {/* The picture beside the answers stays in view while they scroll, so such a card is no taller than the view. */}
                <div id={anchor === '' ? undefined : anchor} className={cn('mx-auto flex w-full flex-col', isPinned && isForm && 'min-h-0 flex-auto', isPicture ? 'max-w-[1240px]' : 'max-w-[820px]', isPicture && !isPinned && '[@media(min-height:501px)]:@min-[720px]:max-h-[100cqh]')}>
                    {content}
                </div>
            </div>
        );
    }

    if (isQuestionCard(page)) {
        content = null;
    }

    if (content === null && reviewCard === null && failedStartBar === null && automation === null && linearCheck === null && connectionRequests.length === 0 && secretRequests.length === 0) {
        return null;
    }

    return (
        <div className={cn('thread-cards', isInline ? 'pt-4' : 'max-h-[60dvh] min-h-0 overflow-y-auto bg-app px-4 py-3 outline-none sm:px-8')} data-testid="thread-cards">
            <div className="mx-auto flex w-full max-w-[820px] flex-col gap-3">
                <ConnectionRequestCards threadId={thread.id} requests={connectionRequests} />
                <SecretRequestCards threadId={thread.id} requests={secretRequests} />
                {automation}
                {linearCheck}
                {failedStartBar}
                {reviewCard}
                {content !== null && <div id={anchor === '' ? undefined : anchor}>{content}</div>}
            </div>
        </div>
    );
}
