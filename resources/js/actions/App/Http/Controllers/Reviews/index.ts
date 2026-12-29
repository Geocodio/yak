import ReviewController from './ReviewController'
import ReviewCodeController from './ReviewCodeController'
import ReviewImageController from './ReviewImageController'
import ReviewIssueSearchController from './ReviewIssueSearchController'
import ReviewDraftController from './ReviewDraftController'
import ReviewActionController from './ReviewActionController'

const Reviews = {
    ReviewController: Object.assign(ReviewController, ReviewController),
    ReviewCodeController: Object.assign(ReviewCodeController, ReviewCodeController),
    ReviewImageController: Object.assign(ReviewImageController, ReviewImageController),
    ReviewIssueSearchController: Object.assign(ReviewIssueSearchController, ReviewIssueSearchController),
    ReviewDraftController: Object.assign(ReviewDraftController, ReviewDraftController),
    ReviewActionController: Object.assign(ReviewActionController, ReviewActionController),
}

export default Reviews