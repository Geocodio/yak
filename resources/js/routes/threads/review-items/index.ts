import { queryParams, type RouteQueryOptions, type RouteDefinition, applyUrlDefaults } from './../../../wayfinder'
import reply from './reply'
/**
* @see \App\Http\Controllers\Threads\ThreadReviewAddressController::takeOff
* @see app/Http/Controllers/Threads/ThreadReviewAddressController.php:146
* @route '/threads/{thread}/review-items/{item}/take-off'
*/
export const takeOff = (args: { thread: string | { public_id: string }, item: number | { id: number } } | [thread: string | { public_id: string }, item: number | { id: number } ], options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: takeOff.url(args, options),
    method: 'post',
})

takeOff.definition = {
    methods: ["post"],
    url: '/threads/{thread}/review-items/{item}/take-off',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Threads\ThreadReviewAddressController::takeOff
* @see app/Http/Controllers/Threads/ThreadReviewAddressController.php:146
* @route '/threads/{thread}/review-items/{item}/take-off'
*/
takeOff.url = (args: { thread: string | { public_id: string }, item: number | { id: number } } | [thread: string | { public_id: string }, item: number | { id: number } ], options?: RouteQueryOptions) => {
    if (Array.isArray(args)) {
        args = {
            thread: args[0],
            item: args[1],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        thread: typeof args.thread === 'object'
        ? args.thread.public_id
        : args.thread,
        item: typeof args.item === 'object'
        ? args.item.id
        : args.item,
    }

    return takeOff.definition.url
            .replace('{thread}', parsedArgs.thread.toString())
            .replace('{item}', parsedArgs.item.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Threads\ThreadReviewAddressController::takeOff
* @see app/Http/Controllers/Threads/ThreadReviewAddressController.php:146
* @route '/threads/{thread}/review-items/{item}/take-off'
*/
takeOff.post = (args: { thread: string | { public_id: string }, item: number | { id: number } } | [thread: string | { public_id: string }, item: number | { id: number } ], options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: takeOff.url(args, options),
    method: 'post',
})

const reviewItems = {
    takeOff: Object.assign(takeOff, takeOff),
    reply: Object.assign(reply, reply),
}

export default reviewItems