import ReviewListController from './ReviewListController'
import ReviewViewController from './ReviewViewController'
import ReviewShowController from './ReviewShowController'

const Reviews = {
    ReviewListController: Object.assign(ReviewListController, ReviewListController),
    ReviewViewController: Object.assign(ReviewViewController, ReviewViewController),
    ReviewShowController: Object.assign(ReviewShowController, ReviewShowController),
}

export default Reviews