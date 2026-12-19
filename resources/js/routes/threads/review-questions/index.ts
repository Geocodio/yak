import { queryParams, type RouteQueryOptions, type RouteDefinition, applyUrlDefaults } from './../../../wayfinder'
/**
* @see \App\Http\Controllers\Threads\ThreadReviewAddressController::send
* @see app/Http/Controllers/Threads/ThreadReviewAddressController.php:69
* @route '/threads/{thread}/review-questions/{card}/send'
*/
export const send = (args: { thread: string | { public_id: string }, card: number | { id: number } } | [thread: string | { public_id: string }, card: number | { id: number } ], options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: send.url(args, options),
    method: 'post',
})

send.definition = {
    methods: ["post"],
    url: '/threads/{thread}/review-questions/{card}/send',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Threads\ThreadReviewAddressController::send
* @see app/Http/Controllers/Threads/ThreadReviewAddressController.php:69
* @route '/threads/{thread}/review-questions/{card}/send'
*/
send.url = (args: { thread: string | { public_id: string }, card: number | { id: number } } | [thread: string | { public_id: string }, card: number | { id: number } ], options?: RouteQueryOptions) => {
    if (Array.isArray(args)) {
        args = {
            thread: args[0],
            card: args[1],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        thread: typeof args.thread === 'object'
        ? args.thread.public_id
        : args.thread,
        card: typeof args.card === 'object'
        ? args.card.id
        : args.card,
    }

    return send.definition.url
            .replace('{thread}', parsedArgs.thread.toString())
            .replace('{card}', parsedArgs.card.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Threads\ThreadReviewAddressController::send
* @see app/Http/Controllers/Threads/ThreadReviewAddressController.php:69
* @route '/threads/{thread}/review-questions/{card}/send'
*/
send.post = (args: { thread: string | { public_id: string }, card: number | { id: number } } | [thread: string | { public_id: string }, card: number | { id: number } ], options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: send.url(args, options),
    method: 'post',
})

/**
* @see \App\Http\Controllers\Threads\ThreadReviewAddressController::draft
* @see app/Http/Controllers/Threads/ThreadReviewAddressController.php:56
* @route '/threads/{thread}/review-questions/{card}/draft'
*/
export const draft = (args: { thread: string | { public_id: string }, card: number | { id: number } } | [thread: string | { public_id: string }, card: number | { id: number } ], options?: RouteQueryOptions): RouteDefinition<'put'> => ({
    url: draft.url(args, options),
    method: 'put',
})

draft.definition = {
    methods: ["put"],
    url: '/threads/{thread}/review-questions/{card}/draft',
} satisfies RouteDefinition<["put"]>

/**
* @see \App\Http\Controllers\Threads\ThreadReviewAddressController::draft
* @see app/Http/Controllers/Threads/ThreadReviewAddressController.php:56
* @route '/threads/{thread}/review-questions/{card}/draft'
*/
draft.url = (args: { thread: string | { public_id: string }, card: number | { id: number } } | [thread: string | { public_id: string }, card: number | { id: number } ], options?: RouteQueryOptions) => {
    if (Array.isArray(args)) {
        args = {
            thread: args[0],
            card: args[1],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        thread: typeof args.thread === 'object'
        ? args.thread.public_id
        : args.thread,
        card: typeof args.card === 'object'
        ? args.card.id
        : args.card,
    }

    return draft.definition.url
            .replace('{thread}', parsedArgs.thread.toString())
            .replace('{card}', parsedArgs.card.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Threads\ThreadReviewAddressController::draft
* @see app/Http/Controllers/Threads/ThreadReviewAddressController.php:56
* @route '/threads/{thread}/review-questions/{card}/draft'
*/
draft.put = (args: { thread: string | { public_id: string }, card: number | { id: number } } | [thread: string | { public_id: string }, card: number | { id: number } ], options?: RouteQueryOptions): RouteDefinition<'put'> => ({
    url: draft.url(args, options),
    method: 'put',
})

const reviewQuestions = {
    send: Object.assign(send, send),
    draft: Object.assign(draft, draft),
}

export default reviewQuestions