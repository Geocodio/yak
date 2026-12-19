import { queryParams, type RouteQueryOptions, type RouteDefinition, applyUrlDefaults } from './../../../../../wayfinder'
/**
* @see \App\Http\Controllers\Threads\ThreadReviewAddressController::address
* @see app/Http/Controllers/Threads/ThreadReviewAddressController.php:47
* @route '/threads/{thread}/reviews/address'
*/
export const address = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: address.url(args, options),
    method: 'post',
})

address.definition = {
    methods: ["post"],
    url: '/threads/{thread}/reviews/address',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Threads\ThreadReviewAddressController::address
* @see app/Http/Controllers/Threads/ThreadReviewAddressController.php:47
* @route '/threads/{thread}/reviews/address'
*/
address.url = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions) => {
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

    return address.definition.url
            .replace('{thread}', parsedArgs.thread.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Threads\ThreadReviewAddressController::address
* @see app/Http/Controllers/Threads/ThreadReviewAddressController.php:47
* @route '/threads/{thread}/reviews/address'
*/
address.post = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: address.url(args, options),
    method: 'post',
})

/**
* @see \App\Http\Controllers\Threads\ThreadReviewAddressController::apply
* @see app/Http/Controllers/Threads/ThreadReviewAddressController.php:54
* @route '/threads/{thread}/reviews/{number}/apply'
*/
export const apply = (args: { thread: string | { public_id: string }, number: string | number } | [thread: string | { public_id: string }, number: string | number ], options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: apply.url(args, options),
    method: 'post',
})

apply.definition = {
    methods: ["post"],
    url: '/threads/{thread}/reviews/{number}/apply',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Threads\ThreadReviewAddressController::apply
* @see app/Http/Controllers/Threads/ThreadReviewAddressController.php:54
* @route '/threads/{thread}/reviews/{number}/apply'
*/
apply.url = (args: { thread: string | { public_id: string }, number: string | number } | [thread: string | { public_id: string }, number: string | number ], options?: RouteQueryOptions) => {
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

    return apply.definition.url
            .replace('{thread}', parsedArgs.thread.toString())
            .replace('{number}', parsedArgs.number.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Threads\ThreadReviewAddressController::apply
* @see app/Http/Controllers/Threads/ThreadReviewAddressController.php:54
* @route '/threads/{thread}/reviews/{number}/apply'
*/
apply.post = (args: { thread: string | { public_id: string }, number: string | number } | [thread: string | { public_id: string }, number: string | number ], options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: apply.url(args, options),
    method: 'post',
})

/**
* @see \App\Http\Controllers\Threads\ThreadReviewAddressController::once
* @see app/Http/Controllers/Threads/ThreadReviewAddressController.php:186
* @route '/threads/{thread}/reviews/{number}/once'
*/
export const once = (args: { thread: string | { public_id: string }, number: string | number } | [thread: string | { public_id: string }, number: string | number ], options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: once.url(args, options),
    method: 'post',
})

once.definition = {
    methods: ["post"],
    url: '/threads/{thread}/reviews/{number}/once',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Threads\ThreadReviewAddressController::once
* @see app/Http/Controllers/Threads/ThreadReviewAddressController.php:186
* @route '/threads/{thread}/reviews/{number}/once'
*/
once.url = (args: { thread: string | { public_id: string }, number: string | number } | [thread: string | { public_id: string }, number: string | number ], options?: RouteQueryOptions) => {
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

    return once.definition.url
            .replace('{thread}', parsedArgs.thread.toString())
            .replace('{number}', parsedArgs.number.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Threads\ThreadReviewAddressController::once
* @see app/Http/Controllers/Threads/ThreadReviewAddressController.php:186
* @route '/threads/{thread}/reviews/{number}/once'
*/
once.post = (args: { thread: string | { public_id: string }, number: string | number } | [thread: string | { public_id: string }, number: string | number ], options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: once.url(args, options),
    method: 'post',
})

/**
* @see \App\Http\Controllers\Threads\ThreadReviewAddressController::resumeDeep
* @see app/Http/Controllers/Threads/ThreadReviewAddressController.php:197
* @route '/threads/{thread}/reviews/{number}/resume-deep'
*/
export const resumeDeep = (args: { thread: string | { public_id: string }, number: string | number } | [thread: string | { public_id: string }, number: string | number ], options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: resumeDeep.url(args, options),
    method: 'post',
})

resumeDeep.definition = {
    methods: ["post"],
    url: '/threads/{thread}/reviews/{number}/resume-deep',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Threads\ThreadReviewAddressController::resumeDeep
* @see app/Http/Controllers/Threads/ThreadReviewAddressController.php:197
* @route '/threads/{thread}/reviews/{number}/resume-deep'
*/
resumeDeep.url = (args: { thread: string | { public_id: string }, number: string | number } | [thread: string | { public_id: string }, number: string | number ], options?: RouteQueryOptions) => {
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

    return resumeDeep.definition.url
            .replace('{thread}', parsedArgs.thread.toString())
            .replace('{number}', parsedArgs.number.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Threads\ThreadReviewAddressController::resumeDeep
* @see app/Http/Controllers/Threads/ThreadReviewAddressController.php:197
* @route '/threads/{thread}/reviews/{number}/resume-deep'
*/
resumeDeep.post = (args: { thread: string | { public_id: string }, number: string | number } | [thread: string | { public_id: string }, number: string | number ], options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: resumeDeep.url(args, options),
    method: 'post',
})

/**
* @see \App\Http\Controllers\Threads\ThreadReviewAddressController::send
* @see app/Http/Controllers/Threads/ThreadReviewAddressController.php:79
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
* @see app/Http/Controllers/Threads/ThreadReviewAddressController.php:79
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
* @see app/Http/Controllers/Threads/ThreadReviewAddressController.php:79
* @route '/threads/{thread}/review-questions/{card}/send'
*/
send.post = (args: { thread: string | { public_id: string }, card: number | { id: number } } | [thread: string | { public_id: string }, card: number | { id: number } ], options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: send.url(args, options),
    method: 'post',
})

/**
* @see \App\Http\Controllers\Threads\ThreadReviewAddressController::draft
* @see app/Http/Controllers/Threads/ThreadReviewAddressController.php:66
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
* @see app/Http/Controllers/Threads/ThreadReviewAddressController.php:66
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
* @see app/Http/Controllers/Threads/ThreadReviewAddressController.php:66
* @route '/threads/{thread}/review-questions/{card}/draft'
*/
draft.put = (args: { thread: string | { public_id: string }, card: number | { id: number } } | [thread: string | { public_id: string }, card: number | { id: number } ], options?: RouteQueryOptions): RouteDefinition<'put'> => ({
    url: draft.url(args, options),
    method: 'put',
})

/**
* @see \App\Http\Controllers\Threads\ThreadReviewAddressController::item
* @see app/Http/Controllers/Threads/ThreadReviewAddressController.php:95
* @route '/threads/{thread}/review-items'
*/
export const item = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: item.url(args, options),
    method: 'post',
})

item.definition = {
    methods: ["post"],
    url: '/threads/{thread}/review-items',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Threads\ThreadReviewAddressController::item
* @see app/Http/Controllers/Threads/ThreadReviewAddressController.php:95
* @route '/threads/{thread}/review-items'
*/
item.url = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions) => {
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

    return item.definition.url
            .replace('{thread}', parsedArgs.thread.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Threads\ThreadReviewAddressController::item
* @see app/Http/Controllers/Threads/ThreadReviewAddressController.php:95
* @route '/threads/{thread}/review-items'
*/
item.post = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: item.url(args, options),
    method: 'post',
})

/**
* @see \App\Http\Controllers\Threads\ThreadReviewAddressController::loop
* @see app/Http/Controllers/Threads/ThreadReviewAddressController.php:119
* @route '/threads/{thread}/review-loop'
*/
export const loop = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: loop.url(args, options),
    method: 'post',
})

loop.definition = {
    methods: ["post"],
    url: '/threads/{thread}/review-loop',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Threads\ThreadReviewAddressController::loop
* @see app/Http/Controllers/Threads/ThreadReviewAddressController.php:119
* @route '/threads/{thread}/review-loop'
*/
loop.url = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions) => {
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

    return loop.definition.url
            .replace('{thread}', parsedArgs.thread.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Threads\ThreadReviewAddressController::loop
* @see app/Http/Controllers/Threads/ThreadReviewAddressController.php:119
* @route '/threads/{thread}/review-loop'
*/
loop.post = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: loop.url(args, options),
    method: 'post',
})

/**
* @see \App\Http\Controllers\Threads\ThreadReviewAddressController::takeOff
* @see app/Http/Controllers/Threads/ThreadReviewAddressController.php:148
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
* @see app/Http/Controllers/Threads/ThreadReviewAddressController.php:148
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
* @see app/Http/Controllers/Threads/ThreadReviewAddressController.php:148
* @route '/threads/{thread}/review-items/{item}/take-off'
*/
takeOff.post = (args: { thread: string | { public_id: string }, item: number | { id: number } } | [thread: string | { public_id: string }, item: number | { id: number } ], options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: takeOff.url(args, options),
    method: 'post',
})

/**
* @see \App\Http\Controllers\Threads\ThreadReviewAddressController::updateReply
* @see app/Http/Controllers/Threads/ThreadReviewAddressController.php:163
* @route '/threads/{thread}/review-items/{item}/reply'
*/
export const updateReply = (args: { thread: string | { public_id: string }, item: number | { id: number } } | [thread: string | { public_id: string }, item: number | { id: number } ], options?: RouteQueryOptions): RouteDefinition<'put'> => ({
    url: updateReply.url(args, options),
    method: 'put',
})

updateReply.definition = {
    methods: ["put"],
    url: '/threads/{thread}/review-items/{item}/reply',
} satisfies RouteDefinition<["put"]>

/**
* @see \App\Http\Controllers\Threads\ThreadReviewAddressController::updateReply
* @see app/Http/Controllers/Threads/ThreadReviewAddressController.php:163
* @route '/threads/{thread}/review-items/{item}/reply'
*/
updateReply.url = (args: { thread: string | { public_id: string }, item: number | { id: number } } | [thread: string | { public_id: string }, item: number | { id: number } ], options?: RouteQueryOptions) => {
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

    return updateReply.definition.url
            .replace('{thread}', parsedArgs.thread.toString())
            .replace('{item}', parsedArgs.item.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Threads\ThreadReviewAddressController::updateReply
* @see app/Http/Controllers/Threads/ThreadReviewAddressController.php:163
* @route '/threads/{thread}/review-items/{item}/reply'
*/
updateReply.put = (args: { thread: string | { public_id: string }, item: number | { id: number } } | [thread: string | { public_id: string }, item: number | { id: number } ], options?: RouteQueryOptions): RouteDefinition<'put'> => ({
    url: updateReply.url(args, options),
    method: 'put',
})

/**
* @see \App\Http\Controllers\Threads\ThreadReviewAddressController::postReply
* @see app/Http/Controllers/Threads/ThreadReviewAddressController.php:174
* @route '/threads/{thread}/review-items/{item}/reply'
*/
export const postReply = (args: { thread: string | { public_id: string }, item: number | { id: number } } | [thread: string | { public_id: string }, item: number | { id: number } ], options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: postReply.url(args, options),
    method: 'post',
})

postReply.definition = {
    methods: ["post"],
    url: '/threads/{thread}/review-items/{item}/reply',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Threads\ThreadReviewAddressController::postReply
* @see app/Http/Controllers/Threads/ThreadReviewAddressController.php:174
* @route '/threads/{thread}/review-items/{item}/reply'
*/
postReply.url = (args: { thread: string | { public_id: string }, item: number | { id: number } } | [thread: string | { public_id: string }, item: number | { id: number } ], options?: RouteQueryOptions) => {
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

    return postReply.definition.url
            .replace('{thread}', parsedArgs.thread.toString())
            .replace('{item}', parsedArgs.item.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Threads\ThreadReviewAddressController::postReply
* @see app/Http/Controllers/Threads/ThreadReviewAddressController.php:174
* @route '/threads/{thread}/review-items/{item}/reply'
*/
postReply.post = (args: { thread: string | { public_id: string }, item: number | { id: number } } | [thread: string | { public_id: string }, item: number | { id: number } ], options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: postReply.url(args, options),
    method: 'post',
})

const ThreadReviewAddressController = { address, apply, once, resumeDeep, send, draft, item, loop, takeOff, updateReply, postReply }

export default ThreadReviewAddressController