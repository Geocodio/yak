import questions from './questions'
import comments from './comments'

const reviews = {
    questions: Object.assign(questions, questions),
    comments: Object.assign(comments, comments),
}

export default reviews