import PrReviewFeedbackController from './PrReviewFeedbackController'
import PrReviewForPrController from './PrReviewForPrController'
import ReviewTuningSuggestionController from './ReviewTuningSuggestionController'
import FindingRatingController from './FindingRatingController'

const PrReviews = {
    PrReviewFeedbackController: Object.assign(PrReviewFeedbackController, PrReviewFeedbackController),
    PrReviewForPrController: Object.assign(PrReviewForPrController, PrReviewForPrController),
    ReviewTuningSuggestionController: Object.assign(ReviewTuningSuggestionController, ReviewTuningSuggestionController),
    FindingRatingController: Object.assign(FindingRatingController, FindingRatingController),
}

export default PrReviews