import { queryParams, type RouteQueryOptions, type RouteDefinition, applyUrlDefaults } from './../../../../../../wayfinder'
/**
* @see \App\Http\Controllers\Threads\PullRequests\MarkReviewedController::__invoke
* @see app/Http/Controllers/Threads/PullRequests/MarkReviewedController.php:19
* @route '/threads/{thread}/pull-requests/{number}/mark-reviewed'
*/
const MarkReviewedController = (args: { thread: string | { public_id: string }, number: string | number } | [thread: string | { public_id: string }, number: string | number ], options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: MarkReviewedController.url(args, options),
    method: 'post',
})

MarkReviewedController.definition = {
    methods: ["post"],
    url: '/threads/{thread}/pull-requests/{number}/mark-reviewed',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Threads\PullRequests\MarkReviewedController::__invoke
* @see app/Http/Controllers/Threads/PullRequests/MarkReviewedController.php:19
* @route '/threads/{thread}/pull-requests/{number}/mark-reviewed'
*/
MarkReviewedController.url = (args: { thread: string | { public_id: string }, number: string | number } | [thread: string | { public_id: string }, number: string | number ], options?: RouteQueryOptions) => {
    if (Array.isArray(args)) {
        args = {
            thread: args[0],
            number: args[1],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        thread: typeof args.thread === 'object'
        ? args.thread.public_id
        : args.thread,
        number: args.number,
    }

    return MarkReviewedController.definition.url
            .replace('{thread}', parsedArgs.thread.toString())
            .replace('{number}', parsedArgs.number.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Threads\PullRequests\MarkReviewedController::__invoke
* @see app/Http/Controllers/Threads/PullRequests/MarkReviewedController.php:19
* @route '/threads/{thread}/pull-requests/{number}/mark-reviewed'
*/
MarkReviewedController.post = (args: { thread: string | { public_id: string }, number: string | number } | [thread: string | { public_id: string }, number: string | number ], options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: MarkReviewedController.url(args, options),
    method: 'post',
})

export default MarkReviewedController