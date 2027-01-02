import ThreadController from './ThreadController'
import ThreadMessageController from './ThreadMessageController'
import ThreadAgentController from './ThreadAgentController'
import TryClaudeNowController from './TryClaudeNowController'
import ThreadPeopleController from './ThreadPeopleController'
import ThreadCommentController from './ThreadCommentController'
import ThreadNoteController from './ThreadNoteController'
import OpenQuestionsController from './OpenQuestionsController'
import ThreadDecisionController from './ThreadDecisionController'
import ThreadStepLimitController from './ThreadStepLimitController'
import ThreadConnectionSwitchController from './ThreadConnectionSwitchController'
import ThreadSecretController from './ThreadSecretController'
import ThreadConnectionRequestController from './ThreadConnectionRequestController'
import ThreadApiRequestController from './ThreadApiRequestController'
import ThreadApiResponseController from './ThreadApiResponseController'
import ThreadPlanController from './ThreadPlanController'
import ThreadChecklistController from './ThreadChecklistController'
import ThreadRepositoryAnswerController from './ThreadRepositoryAnswerController'
import ThreadTaskActionController from './ThreadTaskActionController'
import RetryExistingWorkController from './RetryExistingWorkController'
import SkipExistingWorkController from './SkipExistingWorkController'
import ThreadCiRerunController from './ThreadCiRerunController'
import ThreadBranchSyncController from './ThreadBranchSyncController'
import ThreadSettingsResetController from './ThreadSettingsResetController'
import ThreadSettingsAcceptController from './ThreadSettingsAcceptController'
import ThreadUsageLimitCheckController from './ThreadUsageLimitCheckController'
import ThreadAccountController from './ThreadAccountController'
import ThreadCiRefreshController from './ThreadCiRefreshController'
import ThreadRunNextController from './ThreadRunNextController'
import StepHoldAnswerController from './StepHoldAnswerController'
import ThreadAllowanceController from './ThreadAllowanceController'
import ThreadCoOwnerController from './ThreadCoOwnerController'
import ThreadQueuedMessageController from './ThreadQueuedMessageController'
import ThreadQueueController from './ThreadQueueController'
import ThreadIdeaController from './ThreadIdeaController'
import ContinueTurnController from './ContinueTurnController'
import WipRescueDismissController from './WipRescueDismissController'
import RestoreRetryController from './RestoreRetryController'
import RebuildElsewhereController from './RebuildElsewhereController'
import ThreadLogController from './ThreadLogController'
import NewThreadController from './NewThreadController'
import NewThreadFormController from './NewThreadFormController'
import StoreThreadController from './StoreThreadController'
import SandboxWarmupController from './SandboxWarmupController'
import ThreadListController from './ThreadListController'
import ThreadListViewController from './ThreadListViewController'
import ThreadSeenController from './ThreadSeenController'
import ThreadStarController from './ThreadStarController'
import ThreadSnoozeController from './ThreadSnoozeController'
import ThreadClaimController from './ThreadClaimController'
import ThreadDraftController from './ThreadDraftController'
import ThreadTitleController from './ThreadTitleController'
import ThreadCloseController from './ThreadCloseController'
import ThreadReopenController from './ThreadReopenController'
import ThreadDestroyController from './ThreadDestroyController'
import ThreadSharedFileController from './ThreadSharedFileController'
import ThreadDiffController from './ThreadDiffController'
import ThreadReviewCodeController from './ThreadReviewCodeController'
import ThreadReviewAddressController from './ThreadReviewAddressController'
import ThreadFeedbackController from './ThreadFeedbackController'
import ThreadRunLogController from './ThreadRunLogController'
import LocalTurnsController from './LocalTurnsController'
import ThreadEnvironmentController from './ThreadEnvironmentController'
import ThreadPullRequestController from './ThreadPullRequestController'
import ThreadLinearIssueController from './ThreadLinearIssueController'
import ThreadEventController from './ThreadEventController'
import ThreadShareController from './ThreadShareController'
import ThreadAccessRequestController from './ThreadAccessRequestController'
import ThreadTeleportRequestController from './ThreadTeleportRequestController'
import Stack from './Stack'
import Preview from './Preview'
import ThreadFileController from './ThreadFileController'
import ThreadStepImageController from './ThreadStepImageController'
import TerminalSessionController from './TerminalSessionController'
import RepositoryAccessController from './RepositoryAccessController'
import ExistingWorkController from './ExistingWorkController'
import LinearTicketController from './LinearTicketController'
import RepositorySetupStatusController from './RepositorySetupStatusController'
import ThreadRepositoryAccessController from './ThreadRepositoryAccessController'
import ThreadRepositoryController from './ThreadRepositoryController'
import PullRequests from './PullRequests'

const Threads = {
    ThreadController: Object.assign(ThreadController, ThreadController),
    ThreadMessageController: Object.assign(ThreadMessageController, ThreadMessageController),
    ThreadAgentController: Object.assign(ThreadAgentController, ThreadAgentController),
    TryClaudeNowController: Object.assign(TryClaudeNowController, TryClaudeNowController),
    ThreadPeopleController: Object.assign(ThreadPeopleController, ThreadPeopleController),
    ThreadCommentController: Object.assign(ThreadCommentController, ThreadCommentController),
    ThreadNoteController: Object.assign(ThreadNoteController, ThreadNoteController),
    OpenQuestionsController: Object.assign(OpenQuestionsController, OpenQuestionsController),
    ThreadDecisionController: Object.assign(ThreadDecisionController, ThreadDecisionController),
    ThreadStepLimitController: Object.assign(ThreadStepLimitController, ThreadStepLimitController),
    ThreadConnectionSwitchController: Object.assign(ThreadConnectionSwitchController, ThreadConnectionSwitchController),
    ThreadSecretController: Object.assign(ThreadSecretController, ThreadSecretController),
    ThreadConnectionRequestController: Object.assign(ThreadConnectionRequestController, ThreadConnectionRequestController),
    ThreadApiRequestController: Object.assign(ThreadApiRequestController, ThreadApiRequestController),
    ThreadApiResponseController: Object.assign(ThreadApiResponseController, ThreadApiResponseController),
    ThreadPlanController: Object.assign(ThreadPlanController, ThreadPlanController),
    ThreadChecklistController: Object.assign(ThreadChecklistController, ThreadChecklistController),
    ThreadRepositoryAnswerController: Object.assign(ThreadRepositoryAnswerController, ThreadRepositoryAnswerController),
    ThreadTaskActionController: Object.assign(ThreadTaskActionController, ThreadTaskActionController),
    RetryExistingWorkController: Object.assign(RetryExistingWorkController, RetryExistingWorkController),
    SkipExistingWorkController: Object.assign(SkipExistingWorkController, SkipExistingWorkController),
    ThreadCiRerunController: Object.assign(ThreadCiRerunController, ThreadCiRerunController),
    ThreadBranchSyncController: Object.assign(ThreadBranchSyncController, ThreadBranchSyncController),
    ThreadSettingsResetController: Object.assign(ThreadSettingsResetController, ThreadSettingsResetController),
    ThreadSettingsAcceptController: Object.assign(ThreadSettingsAcceptController, ThreadSettingsAcceptController),
    ThreadUsageLimitCheckController: Object.assign(ThreadUsageLimitCheckController, ThreadUsageLimitCheckController),
    ThreadAccountController: Object.assign(ThreadAccountController, ThreadAccountController),
    ThreadCiRefreshController: Object.assign(ThreadCiRefreshController, ThreadCiRefreshController),
    ThreadRunNextController: Object.assign(ThreadRunNextController, ThreadRunNextController),
    StepHoldAnswerController: Object.assign(StepHoldAnswerController, StepHoldAnswerController),
    ThreadAllowanceController: Object.assign(ThreadAllowanceController, ThreadAllowanceController),
    ThreadCoOwnerController: Object.assign(ThreadCoOwnerController, ThreadCoOwnerController),
    ThreadQueuedMessageController: Object.assign(ThreadQueuedMessageController, ThreadQueuedMessageController),
    ThreadQueueController: Object.assign(ThreadQueueController, ThreadQueueController),
    ThreadIdeaController: Object.assign(ThreadIdeaController, ThreadIdeaController),
    ContinueTurnController: Object.assign(ContinueTurnController, ContinueTurnController),
    WipRescueDismissController: Object.assign(WipRescueDismissController, WipRescueDismissController),
    RestoreRetryController: Object.assign(RestoreRetryController, RestoreRetryController),
    RebuildElsewhereController: Object.assign(RebuildElsewhereController, RebuildElsewhereController),
    ThreadLogController: Object.assign(ThreadLogController, ThreadLogController),
    NewThreadController: Object.assign(NewThreadController, NewThreadController),
    NewThreadFormController: Object.assign(NewThreadFormController, NewThreadFormController),
    StoreThreadController: Object.assign(StoreThreadController, StoreThreadController),
    SandboxWarmupController: Object.assign(SandboxWarmupController, SandboxWarmupController),
    ThreadListController: Object.assign(ThreadListController, ThreadListController),
    ThreadListViewController: Object.assign(ThreadListViewController, ThreadListViewController),
    ThreadSeenController: Object.assign(ThreadSeenController, ThreadSeenController),
    ThreadStarController: Object.assign(ThreadStarController, ThreadStarController),
    ThreadSnoozeController: Object.assign(ThreadSnoozeController, ThreadSnoozeController),
    ThreadClaimController: Object.assign(ThreadClaimController, ThreadClaimController),
    ThreadDraftController: Object.assign(ThreadDraftController, ThreadDraftController),
    ThreadTitleController: Object.assign(ThreadTitleController, ThreadTitleController),
    ThreadCloseController: Object.assign(ThreadCloseController, ThreadCloseController),
    ThreadReopenController: Object.assign(ThreadReopenController, ThreadReopenController),
    ThreadDestroyController: Object.assign(ThreadDestroyController, ThreadDestroyController),
    ThreadSharedFileController: Object.assign(ThreadSharedFileController, ThreadSharedFileController),
    ThreadDiffController: Object.assign(ThreadDiffController, ThreadDiffController),
    ThreadReviewCodeController: Object.assign(ThreadReviewCodeController, ThreadReviewCodeController),
    ThreadReviewAddressController: Object.assign(ThreadReviewAddressController, ThreadReviewAddressController),
    ThreadFeedbackController: Object.assign(ThreadFeedbackController, ThreadFeedbackController),
    ThreadRunLogController: Object.assign(ThreadRunLogController, ThreadRunLogController),
    LocalTurnsController: Object.assign(LocalTurnsController, LocalTurnsController),
    ThreadEnvironmentController: Object.assign(ThreadEnvironmentController, ThreadEnvironmentController),
    ThreadPullRequestController: Object.assign(ThreadPullRequestController, ThreadPullRequestController),
    ThreadLinearIssueController: Object.assign(ThreadLinearIssueController, ThreadLinearIssueController),
    ThreadEventController: Object.assign(ThreadEventController, ThreadEventController),
    ThreadShareController: Object.assign(ThreadShareController, ThreadShareController),
    ThreadAccessRequestController: Object.assign(ThreadAccessRequestController, ThreadAccessRequestController),
    ThreadTeleportRequestController: Object.assign(ThreadTeleportRequestController, ThreadTeleportRequestController),
    Stack: Object.assign(Stack, Stack),
    Preview: Object.assign(Preview, Preview),
    ThreadFileController: Object.assign(ThreadFileController, ThreadFileController),
    ThreadStepImageController: Object.assign(ThreadStepImageController, ThreadStepImageController),
    TerminalSessionController: Object.assign(TerminalSessionController, TerminalSessionController),
    RepositoryAccessController: Object.assign(RepositoryAccessController, RepositoryAccessController),
    ExistingWorkController: Object.assign(ExistingWorkController, ExistingWorkController),
    LinearTicketController: Object.assign(LinearTicketController, LinearTicketController),
    RepositorySetupStatusController: Object.assign(RepositorySetupStatusController, RepositorySetupStatusController),
    ThreadRepositoryAccessController: Object.assign(ThreadRepositoryAccessController, ThreadRepositoryAccessController),
    ThreadRepositoryController: Object.assign(ThreadRepositoryController, ThreadRepositoryController),
    PullRequests: Object.assign(PullRequests, PullRequests),
}

export default Threads