import PullRequestsShowController from './PullRequestsShowController'
import MergeOrderController from './MergeOrderController'
import AskToFixController from './AskToFixController'
import PullRequestActionsController from './PullRequestActionsController'
import MarkReviewedController from './MarkReviewedController'
import ArmedMergeController from './ArmedMergeController'

const PullRequests = {
    PullRequestsShowController: Object.assign(PullRequestsShowController, PullRequestsShowController),
    MergeOrderController: Object.assign(MergeOrderController, MergeOrderController),
    AskToFixController: Object.assign(AskToFixController, AskToFixController),
    PullRequestActionsController: Object.assign(PullRequestActionsController, PullRequestActionsController),
    MarkReviewedController: Object.assign(MarkReviewedController, MarkReviewedController),
    ArmedMergeController: Object.assign(ArmedMergeController, ArmedMergeController),
}

export default PullRequests