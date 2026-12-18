import { queryParams, type RouteQueryOptions, type RouteDefinition, applyUrlDefaults } from './../../../wayfinder'
/**
* @see \App\Http\Controllers\Threads\ThreadReviewCodeController::findings
* @see app/Http/Controllers/Threads/ThreadReviewCodeController.php:22
* @route '/threads/{thread}/reviews/{number}/findings'
*/
export const findings = (args: { thread: string | { public_id: string }, number: string | number } | [thread: string | { public_id: string }, number: string | number ], options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: findings.url(args, options),
    method: 'get',
})

findings.definition = {
    methods: ["get","head"],
    url: '/threads/{thread}/reviews/{number}/findings',
} satisfies RouteDefinition<["get","head"]>

/**
* @see \App\Http\Controllers\Threads\ThreadReviewCodeController::findings
* @see app/Http/Controllers/Threads/ThreadReviewCodeController.php:22
* @route '/threads/{thread}/reviews/{number}/findings'
*/
findings.url = (args: { thread: string | { public_id: string }, number: string | number } | [thread: string | { public_id: string }, number: string | number ], options?: RouteQueryOptions) => {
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

    return findings.definition.url
            .replace('{thread}', parsedArgs.thread.toString())
            .replace('{number}', parsedArgs.number.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Threads\ThreadReviewCodeController::findings
* @see app/Http/Controllers/Threads/ThreadReviewCodeController.php:22
* @route '/threads/{thread}/reviews/{number}/findings'
*/
findings.get = (args: { thread: string | { public_id: string }, number: string | number } | [thread: string | { public_id: string }, number: string | number ], options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: findings.url(args, options),
    method: 'get',
})

/**
* @see \App\Http\Controllers\Threads\ThreadReviewCodeController::findings
* @see app/Http/Controllers/Threads/ThreadReviewCodeController.php:22
* @route '/threads/{thread}/reviews/{number}/findings'
*/
findings.head = (args: { thread: string | { public_id: string }, number: string | number } | [thread: string | { public_id: string }, number: string | number ], options?: RouteQueryOptions): RouteDefinition<'head'> => ({
    url: findings.url(args, options),
    method: 'head',
})

/**
* @see \App\Http\Controllers\Threads\ThreadReviewCodeController::range
* @see app/Http/Controllers/Threads/ThreadReviewCodeController.php:29
* @route '/threads/{thread}/reviews/{number}/range'
*/
export const range = (args: { thread: string | { public_id: string }, number: string | number } | [thread: string | { public_id: string }, number: string | number ], options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: range.url(args, options),
    method: 'get',
})

range.definition = {
    methods: ["get","head"],
    url: '/threads/{thread}/reviews/{number}/range',
} satisfies RouteDefinition<["get","head"]>

/**
* @see \App\Http\Controllers\Threads\ThreadReviewCodeController::range
* @see app/Http/Controllers/Threads/ThreadReviewCodeController.php:29
* @route '/threads/{thread}/reviews/{number}/range'
*/
range.url = (args: { thread: string | { public_id: string }, number: string | number } | [thread: string | { public_id: string }, number: string | number ], options?: RouteQueryOptions) => {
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

    return range.definition.url
            .replace('{thread}', parsedArgs.thread.toString())
            .replace('{number}', parsedArgs.number.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Threads\ThreadReviewCodeController::range
* @see app/Http/Controllers/Threads/ThreadReviewCodeController.php:29
* @route '/threads/{thread}/reviews/{number}/range'
*/
range.get = (args: { thread: string | { public_id: string }, number: string | number } | [thread: string | { public_id: string }, number: string | number ], options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: range.url(args, options),
    method: 'get',
})

/**
* @see \App\Http\Controllers\Threads\ThreadReviewCodeController::range
* @see app/Http/Controllers/Threads/ThreadReviewCodeController.php:29
* @route '/threads/{thread}/reviews/{number}/range'
*/
range.head = (args: { thread: string | { public_id: string }, number: string | number } | [thread: string | { public_id: string }, number: string | number ], options?: RouteQueryOptions): RouteDefinition<'head'> => ({
    url: range.url(args, options),
    method: 'head',
})

/**
* @see \App\Http\Controllers\Threads\ThreadReviewAddressController::address
* @see app/Http/Controllers/Threads/ThreadReviewAddressController.php:41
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
* @see app/Http/Controllers/Threads/ThreadReviewAddressController.php:41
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
* @see app/Http/Controllers/Threads/ThreadReviewAddressController.php:41
* @route '/threads/{thread}/reviews/address'
*/
address.post = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: address.url(args, options),
    method: 'post',
})

/**
* @see \App\Http\Controllers\Threads\ThreadReviewAddressController::apply
* @see app/Http/Controllers/Threads/ThreadReviewAddressController.php:48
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
* @see app/Http/Controllers/Threads/ThreadReviewAddressController.php:48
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
* @see app/Http/Controllers/Threads/ThreadReviewAddressController.php:48
* @route '/threads/{thread}/reviews/{number}/apply'
*/
apply.post = (args: { thread: string | { public_id: string }, number: string | number } | [thread: string | { public_id: string }, number: string | number ], options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: apply.url(args, options),
    method: 'post',
})

/**
* @see \App\Http\Controllers\Threads\ThreadReviewAddressController::once
* @see app/Http/Controllers/Threads/ThreadReviewAddressController.php:124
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
* @see app/Http/Controllers/Threads/ThreadReviewAddressController.php:124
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
* @see app/Http/Controllers/Threads/ThreadReviewAddressController.php:124
* @route '/threads/{thread}/reviews/{number}/once'
*/
once.post = (args: { thread: string | { public_id: string }, number: string | number } | [thread: string | { public_id: string }, number: string | number ], options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: once.url(args, options),
    method: 'post',
})

/**
* @see \App\Http\Controllers\Threads\ThreadReviewAddressController::resumeDeep
* @see app/Http/Controllers/Threads/ThreadReviewAddressController.php:135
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
* @see app/Http/Controllers/Threads/ThreadReviewAddressController.php:135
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
* @see app/Http/Controllers/Threads/ThreadReviewAddressController.php:135
* @route '/threads/{thread}/reviews/{number}/resume-deep'
*/
resumeDeep.post = (args: { thread: string | { public_id: string }, number: string | number } | [thread: string | { public_id: string }, number: string | number ], options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: resumeDeep.url(args, options),
    method: 'post',
})

const reviews = {
    findings: Object.assign(findings, findings),
    range: Object.assign(range, range),
    address: Object.assign(address, address),
    apply: Object.assign(apply, apply),
    once: Object.assign(once, once),
    resumeDeep: Object.assign(resumeDeep, resumeDeep),
}

export default reviews