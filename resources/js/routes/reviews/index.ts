import questions from './questions'
import comments from './comments'
import app from './app'
import video from './video'

const reviews = {
    questions: Object.assign(questions, questions),
    comments: Object.assign(comments, comments),
    app: Object.assign(app, app),
    video: Object.assign(video, video),
}

export default reviews