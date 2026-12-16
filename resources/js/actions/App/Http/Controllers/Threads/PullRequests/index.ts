import PullRequestsShowController from './PullRequestsShowController'
import MergeOrderController from './MergeOrderController'
import MarkReviewedController from './MarkReviewedController'
import AskToFixController from './AskToFixController'

const PullRequests = {
    PullRequestsShowController: Object.assign(PullRequestsShowController, PullRequestsShowController),
    MergeOrderController: Object.assign(MergeOrderController, MergeOrderController),
    MarkReviewedController: Object.assign(MarkReviewedController, MarkReviewedController),
    AskToFixController: Object.assign(AskToFixController, AskToFixController),
}

export default PullRequests