import { queryParams, type RouteQueryOptions, type RouteDefinition, applyUrlDefaults } from './../../../../wayfinder'
/**
* @see \App\Http\Controllers\ReviewAppController::show
* @see app/Http/Controllers/ReviewAppController.php:36
* @route '/reviews/{repoSlug}/{number}/app'
*/
export const show = (args: { repoSlug: string | number, number: string | number } | [repoSlug: string | number, number: string | number ], options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: show.url(args, options),
    method: 'get',
})

show.definition = {
    methods: ["get","head"],
    url: '/reviews/{repoSlug}/{number}/app',
} satisfies RouteDefinition<["get","head"]>

/**
* @see \App\Http\Controllers\ReviewAppController::show
* @see app/Http/Controllers/ReviewAppController.php:36
* @route '/reviews/{repoSlug}/{number}/app'
*/
show.url = (args: { repoSlug: string | number, number: string | number } | [repoSlug: string | number, number: string | number ], options?: RouteQueryOptions) => {
    if (Array.isArray(args)) {
        args = {
            repoSlug: args[0],
            number: args[1],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        repoSlug: args.repoSlug,
        number: args.number,
    }

    return show.definition.url
            .replace('{repoSlug}', parsedArgs.repoSlug.toString())
            .replace('{number}', parsedArgs.number.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\ReviewAppController::show
* @see app/Http/Controllers/ReviewAppController.php:36
* @route '/reviews/{repoSlug}/{number}/app'
*/
show.get = (args: { repoSlug: string | number, number: string | number } | [repoSlug: string | number, number: string | number ], options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: show.url(args, options),
    method: 'get',
})

/**
* @see \App\Http\Controllers\ReviewAppController::show
* @see app/Http/Controllers/ReviewAppController.php:36
* @route '/reviews/{repoSlug}/{number}/app'
*/
show.head = (args: { repoSlug: string | number, number: string | number } | [repoSlug: string | number, number: string | number ], options?: RouteQueryOptions): RouteDefinition<'head'> => ({
    url: show.url(args, options),
    method: 'head',
})

/**
* @see \App\Http\Controllers\ReviewAppController::open
* @see app/Http/Controllers/ReviewAppController.php:58
* @route '/reviews/{repoSlug}/{number}/app'
*/
export const open = (args: { repoSlug: string | number, number: string | number } | [repoSlug: string | number, number: string | number ], options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: open.url(args, options),
    method: 'post',
})

open.definition = {
    methods: ["post"],
    url: '/reviews/{repoSlug}/{number}/app',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\ReviewAppController::open
* @see app/Http/Controllers/ReviewAppController.php:58
* @route '/reviews/{repoSlug}/{number}/app'
*/
open.url = (args: { repoSlug: string | number, number: string | number } | [repoSlug: string | number, number: string | number ], options?: RouteQueryOptions) => {
    if (Array.isArray(args)) {
        args = {
            repoSlug: args[0],
            number: args[1],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        repoSlug: args.repoSlug,
        number: args.number,
    }

    return open.definition.url
            .replace('{repoSlug}', parsedArgs.repoSlug.toString())
            .replace('{number}', parsedArgs.number.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\ReviewAppController::open
* @see app/Http/Controllers/ReviewAppController.php:58
* @route '/reviews/{repoSlug}/{number}/app'
*/
open.post = (args: { repoSlug: string | number, number: string | number } | [repoSlug: string | number, number: string | number ], options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: open.url(args, options),
    method: 'post',
})

/**
* @see \App\Http\Controllers\ReviewAppController::restart
* @see app/Http/Controllers/ReviewAppController.php:118
* @route '/reviews/{repoSlug}/{number}/app/restart'
*/
export const restart = (args: { repoSlug: string | number, number: string | number } | [repoSlug: string | number, number: string | number ], options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: restart.url(args, options),
    method: 'post',
})

restart.definition = {
    methods: ["post"],
    url: '/reviews/{repoSlug}/{number}/app/restart',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\ReviewAppController::restart
* @see app/Http/Controllers/ReviewAppController.php:118
* @route '/reviews/{repoSlug}/{number}/app/restart'
*/
restart.url = (args: { repoSlug: string | number, number: string | number } | [repoSlug: string | number, number: string | number ], options?: RouteQueryOptions) => {
    if (Array.isArray(args)) {
        args = {
            repoSlug: args[0],
            number: args[1],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        repoSlug: args.repoSlug,
        number: args.number,
    }

    return restart.definition.url
            .replace('{repoSlug}', parsedArgs.repoSlug.toString())
            .replace('{number}', parsedArgs.number.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\ReviewAppController::restart
* @see app/Http/Controllers/ReviewAppController.php:118
* @route '/reviews/{repoSlug}/{number}/app/restart'
*/
restart.post = (args: { repoSlug: string | number, number: string | number } | [repoSlug: string | number, number: string | number ], options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: restart.url(args, options),
    method: 'post',
})

/**
* @see \App\Http\Controllers\ReviewAppController::output
* @see app/Http/Controllers/ReviewAppController.php:50
* @route '/reviews/{repoSlug}/{number}/app/output'
*/
export const output = (args: { repoSlug: string | number, number: string | number } | [repoSlug: string | number, number: string | number ], options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: output.url(args, options),
    method: 'get',
})

output.definition = {
    methods: ["get","head"],
    url: '/reviews/{repoSlug}/{number}/app/output',
} satisfies RouteDefinition<["get","head"]>

/**
* @see \App\Http\Controllers\ReviewAppController::output
* @see app/Http/Controllers/ReviewAppController.php:50
* @route '/reviews/{repoSlug}/{number}/app/output'
*/
output.url = (args: { repoSlug: string | number, number: string | number } | [repoSlug: string | number, number: string | number ], options?: RouteQueryOptions) => {
    if (Array.isArray(args)) {
        args = {
            repoSlug: args[0],
            number: args[1],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        repoSlug: args.repoSlug,
        number: args.number,
    }

    return output.definition.url
            .replace('{repoSlug}', parsedArgs.repoSlug.toString())
            .replace('{number}', parsedArgs.number.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\ReviewAppController::output
* @see app/Http/Controllers/ReviewAppController.php:50
* @route '/reviews/{repoSlug}/{number}/app/output'
*/
output.get = (args: { repoSlug: string | number, number: string | number } | [repoSlug: string | number, number: string | number ], options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: output.url(args, options),
    method: 'get',
})

/**
* @see \App\Http\Controllers\ReviewAppController::output
* @see app/Http/Controllers/ReviewAppController.php:50
* @route '/reviews/{repoSlug}/{number}/app/output'
*/
output.head = (args: { repoSlug: string | number, number: string | number } | [repoSlug: string | number, number: string | number ], options?: RouteQueryOptions): RouteDefinition<'head'> => ({
    url: output.url(args, options),
    method: 'head',
})

/**
* @see \App\Http\Controllers\ReviewAppController::frame
* @see app/Http/Controllers/ReviewAppController.php:134
* @route '/reviews/{repoSlug}/{number}/app/frame'
*/
export const frame = (args: { repoSlug: string | number, number: string | number } | [repoSlug: string | number, number: string | number ], options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: frame.url(args, options),
    method: 'get',
})

frame.definition = {
    methods: ["get","head"],
    url: '/reviews/{repoSlug}/{number}/app/frame',
} satisfies RouteDefinition<["get","head"]>

/**
* @see \App\Http\Controllers\ReviewAppController::frame
* @see app/Http/Controllers/ReviewAppController.php:134
* @route '/reviews/{repoSlug}/{number}/app/frame'
*/
frame.url = (args: { repoSlug: string | number, number: string | number } | [repoSlug: string | number, number: string | number ], options?: RouteQueryOptions) => {
    if (Array.isArray(args)) {
        args = {
            repoSlug: args[0],
            number: args[1],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        repoSlug: args.repoSlug,
        number: args.number,
    }

    return frame.definition.url
            .replace('{repoSlug}', parsedArgs.repoSlug.toString())
            .replace('{number}', parsedArgs.number.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\ReviewAppController::frame
* @see app/Http/Controllers/ReviewAppController.php:134
* @route '/reviews/{repoSlug}/{number}/app/frame'
*/
frame.get = (args: { repoSlug: string | number, number: string | number } | [repoSlug: string | number, number: string | number ], options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: frame.url(args, options),
    method: 'get',
})

/**
* @see \App\Http\Controllers\ReviewAppController::frame
* @see app/Http/Controllers/ReviewAppController.php:134
* @route '/reviews/{repoSlug}/{number}/app/frame'
*/
frame.head = (args: { repoSlug: string | number, number: string | number } | [repoSlug: string | number, number: string | number ], options?: RouteQueryOptions): RouteDefinition<'head'> => ({
    url: frame.url(args, options),
    method: 'head',
})

/**
* @see \App\Http\Controllers\ReviewAppController::choose
* @see app/Http/Controllers/ReviewAppController.php:72
* @route '/reviews/{repoSlug}/{number}/app/case'
*/
export const choose = (args: { repoSlug: string | number, number: string | number } | [repoSlug: string | number, number: string | number ], options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: choose.url(args, options),
    method: 'post',
})

choose.definition = {
    methods: ["post"],
    url: '/reviews/{repoSlug}/{number}/app/case',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\ReviewAppController::choose
* @see app/Http/Controllers/ReviewAppController.php:72
* @route '/reviews/{repoSlug}/{number}/app/case'
*/
choose.url = (args: { repoSlug: string | number, number: string | number } | [repoSlug: string | number, number: string | number ], options?: RouteQueryOptions) => {
    if (Array.isArray(args)) {
        args = {
            repoSlug: args[0],
            number: args[1],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        repoSlug: args.repoSlug,
        number: args.number,
    }

    return choose.definition.url
            .replace('{repoSlug}', parsedArgs.repoSlug.toString())
            .replace('{number}', parsedArgs.number.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\ReviewAppController::choose
* @see app/Http/Controllers/ReviewAppController.php:72
* @route '/reviews/{repoSlug}/{number}/app/case'
*/
choose.post = (args: { repoSlug: string | number, number: string | number } | [repoSlug: string | number, number: string | number ], options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: choose.url(args, options),
    method: 'post',
})

/**
* @see \App\Http\Controllers\ReviewAppController::request
* @see app/Http/Controllers/ReviewAppController.php:92
* @route '/reviews/{repoSlug}/{number}/app/cases'
*/
export const request = (args: { repoSlug: string | number, number: string | number } | [repoSlug: string | number, number: string | number ], options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: request.url(args, options),
    method: 'post',
})

request.definition = {
    methods: ["post"],
    url: '/reviews/{repoSlug}/{number}/app/cases',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\ReviewAppController::request
* @see app/Http/Controllers/ReviewAppController.php:92
* @route '/reviews/{repoSlug}/{number}/app/cases'
*/
request.url = (args: { repoSlug: string | number, number: string | number } | [repoSlug: string | number, number: string | number ], options?: RouteQueryOptions) => {
    if (Array.isArray(args)) {
        args = {
            repoSlug: args[0],
            number: args[1],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        repoSlug: args.repoSlug,
        number: args.number,
    }

    return request.definition.url
            .replace('{repoSlug}', parsedArgs.repoSlug.toString())
            .replace('{number}', parsedArgs.number.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\ReviewAppController::request
* @see app/Http/Controllers/ReviewAppController.php:92
* @route '/reviews/{repoSlug}/{number}/app/cases'
*/
request.post = (args: { repoSlug: string | number, number: string | number } | [repoSlug: string | number, number: string | number ], options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: request.url(args, options),
    method: 'post',
})

/**
* @see \App\Http\Controllers\ReviewAppController::forget
* @see app/Http/Controllers/ReviewAppController.php:110
* @route '/reviews/{repoSlug}/{number}/app/cases/{set}'
*/
export const forget = (args: { repoSlug: string | number, number: string | number, set: string | number } | [repoSlug: string | number, number: string | number, set: string | number ], options?: RouteQueryOptions): RouteDefinition<'delete'> => ({
    url: forget.url(args, options),
    method: 'delete',
})

forget.definition = {
    methods: ["delete"],
    url: '/reviews/{repoSlug}/{number}/app/cases/{set}',
} satisfies RouteDefinition<["delete"]>

/**
* @see \App\Http\Controllers\ReviewAppController::forget
* @see app/Http/Controllers/ReviewAppController.php:110
* @route '/reviews/{repoSlug}/{number}/app/cases/{set}'
*/
forget.url = (args: { repoSlug: string | number, number: string | number, set: string | number } | [repoSlug: string | number, number: string | number, set: string | number ], options?: RouteQueryOptions) => {
    if (Array.isArray(args)) {
        args = {
            repoSlug: args[0],
            number: args[1],
            set: args[2],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        repoSlug: args.repoSlug,
        number: args.number,
        set: args.set,
    }

    return forget.definition.url
            .replace('{repoSlug}', parsedArgs.repoSlug.toString())
            .replace('{number}', parsedArgs.number.toString())
            .replace('{set}', parsedArgs.set.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\ReviewAppController::forget
* @see app/Http/Controllers/ReviewAppController.php:110
* @route '/reviews/{repoSlug}/{number}/app/cases/{set}'
*/
forget.delete = (args: { repoSlug: string | number, number: string | number, set: string | number } | [repoSlug: string | number, number: string | number, set: string | number ], options?: RouteQueryOptions): RouteDefinition<'delete'> => ({
    url: forget.url(args, options),
    method: 'delete',
})

/**
* @see \App\Http\Controllers\ReviewAppController::fix
* @see app/Http/Controllers/ReviewAppController.php:150
* @route '/reviews/{repoSlug}/{number}/app/fix'
*/
export const fix = (args: { repoSlug: string | number, number: string | number } | [repoSlug: string | number, number: string | number ], options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: fix.url(args, options),
    method: 'post',
})

fix.definition = {
    methods: ["post"],
    url: '/reviews/{repoSlug}/{number}/app/fix',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\ReviewAppController::fix
* @see app/Http/Controllers/ReviewAppController.php:150
* @route '/reviews/{repoSlug}/{number}/app/fix'
*/
fix.url = (args: { repoSlug: string | number, number: string | number } | [repoSlug: string | number, number: string | number ], options?: RouteQueryOptions) => {
    if (Array.isArray(args)) {
        args = {
            repoSlug: args[0],
            number: args[1],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        repoSlug: args.repoSlug,
        number: args.number,
    }

    return fix.definition.url
            .replace('{repoSlug}', parsedArgs.repoSlug.toString())
            .replace('{number}', parsedArgs.number.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\ReviewAppController::fix
* @see app/Http/Controllers/ReviewAppController.php:150
* @route '/reviews/{repoSlug}/{number}/app/fix'
*/
fix.post = (args: { repoSlug: string | number, number: string | number } | [repoSlug: string | number, number: string | number ], options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: fix.url(args, options),
    method: 'post',
})

/**
* @see \App\Http\Controllers\ReviewAppController::record
* @see app/Http/Controllers/ReviewAppController.php:175
* @route '/reviews/{repoSlug}/{number}/video'
*/
export const record = (args: { repoSlug: string | number, number: string | number } | [repoSlug: string | number, number: string | number ], options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: record.url(args, options),
    method: 'post',
})

record.definition = {
    methods: ["post"],
    url: '/reviews/{repoSlug}/{number}/video',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\ReviewAppController::record
* @see app/Http/Controllers/ReviewAppController.php:175
* @route '/reviews/{repoSlug}/{number}/video'
*/
record.url = (args: { repoSlug: string | number, number: string | number } | [repoSlug: string | number, number: string | number ], options?: RouteQueryOptions) => {
    if (Array.isArray(args)) {
        args = {
            repoSlug: args[0],
            number: args[1],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        repoSlug: args.repoSlug,
        number: args.number,
    }

    return record.definition.url
            .replace('{repoSlug}', parsedArgs.repoSlug.toString())
            .replace('{number}', parsedArgs.number.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\ReviewAppController::record
* @see app/Http/Controllers/ReviewAppController.php:175
* @route '/reviews/{repoSlug}/{number}/video'
*/
record.post = (args: { repoSlug: string | number, number: string | number } | [repoSlug: string | number, number: string | number ], options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: record.url(args, options),
    method: 'post',
})

const ReviewAppController = { show, open, restart, output, frame, choose, request, forget, fix, record }

export default ReviewAppController