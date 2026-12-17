import PullRequestsShowController from './PullRequestsShowController'
import MergeOrderController from './MergeOrderController'
import MarkReviewedController from './MarkReviewedController'
import AskToFixController from './AskToFixController'
import PullRequestActionsController from './PullRequestActionsController'
import ArmedMergeController from './ArmedMergeController'

const PullRequests = {
    PullRequestsShowController: Object.assign(PullRequestsShowController, PullRequestsShowController),
    MergeOrderController: Object.assign(MergeOrderController, MergeOrderController),
    MarkReviewedController: Object.assign(MarkReviewedController, MarkReviewedController),
    AskToFixController: Object.assign(AskToFixController, AskToFixController),
    PullRequestActionsController: Object.assign(PullRequestActionsController, PullRequestActionsController),
    ArmedMergeController: Object.assign(ArmedMergeController, ArmedMergeController),
}

export default PullRequests