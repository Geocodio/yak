import { queryParams, type RouteQueryOptions, type RouteDefinition, applyUrlDefaults } from './../../../../wayfinder'
/**
* @see \App\Http\Controllers\Threads\ThreadReviewAddressController::update
* @see app/Http/Controllers/Threads/ThreadReviewAddressController.php:101
* @route '/threads/{thread}/review-items/{item}/reply'
*/
export const update = (args: { thread: string | { public_id: string }, item: number | { id: number } } | [thread: string | { public_id: string }, item: number | { id: number } ], options?: RouteQueryOptions): RouteDefinition<'put'> => ({
    url: update.url(args, options),
    method: 'put',
})

update.definition = {
    methods: ["put"],
    url: '/threads/{thread}/review-items/{item}/reply',
} satisfies RouteDefinition<["put"]>

/**
* @see \App\Http\Controllers\Threads\ThreadReviewAddressController::update
* @see app/Http/Controllers/Threads/ThreadReviewAddressController.php:101
* @route '/threads/{thread}/review-items/{item}/reply'
*/
update.url = (args: { thread: string | { public_id: string }, item: number | { id: number } } | [thread: string | { public_id: string }, item: number | { id: number } ], options?: RouteQueryOptions) => {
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

    return update.definition.url
            .replace('{thread}', parsedArgs.thread.toString())
            .replace('{item}', parsedArgs.item.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Threads\ThreadReviewAddressController::update
* @see app/Http/Controllers/Threads/ThreadReviewAddressController.php:101
* @route '/threads/{thread}/review-items/{item}/reply'
*/
update.put = (args: { thread: string | { public_id: string }, item: number | { id: number } } | [thread: string | { public_id: string }, item: number | { id: number } ], options?: RouteQueryOptions): RouteDefinition<'put'> => ({
    url: update.url(args, options),
    method: 'put',
})

/**
* @see \App\Http\Controllers\Threads\ThreadReviewAddressController::post
* @see app/Http/Controllers/Threads/ThreadReviewAddressController.php:112
* @route '/threads/{thread}/review-items/{item}/reply'
*/
export const post = (args: { thread: string | { public_id: string }, item: number | { id: number } } | [thread: string | { public_id: string }, item: number | { id: number } ], options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: post.url(args, options),
    method: 'post',
})

post.definition = {
    methods: ["post"],
    url: '/threads/{thread}/review-items/{item}/reply',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Threads\ThreadReviewAddressController::post
* @see app/Http/Controllers/Threads/ThreadReviewAddressController.php:112
* @route '/threads/{thread}/review-items/{item}/reply'
*/
post.url = (args: { thread: string | { public_id: string }, item: number | { id: number } } | [thread: string | { public_id: string }, item: number | { id: number } ], options?: RouteQueryOptions) => {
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

    return post.definition.url
            .replace('{thread}', parsedArgs.thread.toString())
            .replace('{item}', parsedArgs.item.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Threads\ThreadReviewAddressController::post
* @see app/Http/Controllers/Threads/ThreadReviewAddressController.php:112
* @route '/threads/{thread}/review-items/{item}/reply'
*/
post.post = (args: { thread: string | { public_id: string }, item: number | { id: number } } | [thread: string | { public_id: string }, item: number | { id: number } ], options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: post.url(args, options),
    method: 'post',
})

const reply = {
    update: Object.assign(update, update),
    post: Object.assign(post, post),
}

export default reply