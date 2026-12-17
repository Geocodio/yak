import PrReviewFeedbackController from './PrReviewFeedbackController'
import PrReviewForPrController from './PrReviewForPrController'
import FindingRatingController from './FindingRatingController'

const PrReviews = {
    PrReviewFeedbackController: Object.assign(PrReviewFeedbackController, PrReviewFeedbackController),
    PrReviewForPrController: Object.assign(PrReviewForPrController, PrReviewForPrController),
    FindingRatingController: Object.assign(FindingRatingController, FindingRatingController),
}

export default PrReviews