import { queryParams, type RouteQueryOptions, type RouteDefinition, applyUrlDefaults } from './../../../wayfinder'
/**
* @see \App\Http\Controllers\Threads\OpenQuestionsController::answer
* @see app/Http/Controllers/Threads/OpenQuestionsController.php:16
* @route '/threads/{thread}/open-questions'
*/
export const answer = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: answer.url(args, options),
    method: 'post',
})

answer.definition = {
    methods: ["post"],
    url: '/threads/{thread}/open-questions',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Threads\OpenQuestionsController::answer
* @see app/Http/Controllers/Threads/OpenQuestionsController.php:16
* @route '/threads/{thread}/open-questions'
*/
answer.url = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions) => {
    if (typeof args === 'string' || typeof args === 'number') {
        args = { thread: args }
    }

    if (typeof args === 'object' && !Array.isArray(args) && 'public_id' in args) {
        args = { thread: args.public_id }
    }

    if (Array.isArray(args)) {
        args = {
            thread: args[0],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        thread: typeof args.thread === 'object'
        ? args.thread.public_id
        : args.thread,
    }

    return answer.definition.url
            .replace('{thread}', parsedArgs.thread.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Threads\OpenQuestionsController::answer
* @see app/Http/Controllers/Threads/OpenQuestionsController.php:16
* @route '/threads/{thread}/open-questions'
*/
answer.post = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: answer.url(args, options),
    method: 'post',
})

/**
* @see \App\Http\Controllers\Threads\OpenQuestionsController::dismiss
* @see app/Http/Controllers/Threads/OpenQuestionsController.php:33
* @route '/threads/{thread}/open-questions'
*/
export const dismiss = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'delete'> => ({
    url: dismiss.url(args, options),
    method: 'delete',
})

dismiss.definition = {
    methods: ["delete"],
    url: '/threads/{thread}/open-questions',
} satisfies RouteDefinition<["delete"]>

/**
* @see \App\Http\Controllers\Threads\OpenQuestionsController::dismiss
* @see app/Http/Controllers/Threads/OpenQuestionsController.php:33
* @route '/threads/{thread}/open-questions'
*/
dismiss.url = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions) => {
    if (typeof args === 'string' || typeof args === 'number') {
        args = { thread: args }
    }

    if (typeof args === 'object' && !Array.isArray(args) && 'public_id' in args) {
        args = { thread: args.public_id }
    }

    if (Array.isArray(args)) {
        args = {
            thread: args[0],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        thread: typeof args.thread === 'object'
        ? args.thread.public_id
        : args.thread,
    }

    return dismiss.definition.url
            .replace('{thread}', parsedArgs.thread.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Threads\OpenQuestionsController::dismiss
* @see app/Http/Controllers/Threads/OpenQuestionsController.php:33
* @route '/threads/{thread}/open-questions'
*/
dismiss.delete = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'delete'> => ({
    url: dismiss.url(args, options),
    method: 'delete',
})

const openQuestions = {
    answer: Object.assign(answer, answer),
    dismiss: Object.assign(dismiss, dismiss),
}

export default openQuestions