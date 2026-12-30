import { queryParams, type RouteQueryOptions, type RouteDefinition, applyUrlDefaults } from './../../../../../wayfinder'
/**
* @see \App\Http\Controllers\Reviews\ReviewActionController::submit
* @see app/Http/Controllers/Reviews/ReviewActionController.php:34
* @route '/reviews/{repoSlug}/{number}/submit'
*/
export const submit = (args: { repoSlug: string | number, number: string | number } | [repoSlug: string | number, number: string | number ], options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: submit.url(args, options),
    method: 'post',
})

submit.definition = {
    methods: ["post"],
    url: '/reviews/{repoSlug}/{number}/submit',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Reviews\ReviewActionController::submit
* @see app/Http/Controllers/Reviews/ReviewActionController.php:34
* @route '/reviews/{repoSlug}/{number}/submit'
*/
submit.url = (args: { repoSlug: string | number, number: string | number } | [repoSlug: string | number, number: string | number ], options?: RouteQueryOptions) => {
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

    return submit.definition.url
            .replace('{repoSlug}', parsedArgs.repoSlug.toString())
            .replace('{number}', parsedArgs.number.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Reviews\ReviewActionController::submit
* @see app/Http/Controllers/Reviews/ReviewActionController.php:34
* @route '/reviews/{repoSlug}/{number}/submit'
*/
submit.post = (args: { repoSlug: string | number, number: string | number } | [repoSlug: string | number, number: string | number ], options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: submit.url(args, options),
    method: 'post',
})

/**
* @see \App\Http\Controllers\Reviews\ReviewActionController::askForReview
* @see app/Http/Controllers/Reviews/ReviewActionController.php:46
* @route '/reviews/{repoSlug}/{number}/reviewers'
*/
export const askForReview = (args: { repoSlug: string | number, number: string | number } | [repoSlug: string | number, number: string | number ], options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: askForReview.url(args, options),
    method: 'post',
})

askForReview.definition = {
    methods: ["post"],
    url: '/reviews/{repoSlug}/{number}/reviewers',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Reviews\ReviewActionController::askForReview
* @see app/Http/Controllers/Reviews/ReviewActionController.php:46
* @route '/reviews/{repoSlug}/{number}/reviewers'
*/
askForReview.url = (args: { repoSlug: string | number, number: string | number } | [repoSlug: string | number, number: string | number ], options?: RouteQueryOptions) => {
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

    return askForReview.definition.url
            .replace('{repoSlug}', parsedArgs.repoSlug.toString())
            .replace('{number}', parsedArgs.number.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Reviews\ReviewActionController::askForReview
* @see app/Http/Controllers/Reviews/ReviewActionController.php:46
* @route '/reviews/{repoSlug}/{number}/reviewers'
*/
askForReview.post = (args: { repoSlug: string | number, number: string | number } | [repoSlug: string | number, number: string | number ], options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: askForReview.url(args, options),
    method: 'post',
})

/**
* @see \App\Http\Controllers\Reviews\ReviewActionController::merge
* @see app/Http/Controllers/Reviews/ReviewActionController.php:56
* @route '/reviews/{repoSlug}/{number}/merge'
*/
export const merge = (args: { repoSlug: string | number, number: string | number } | [repoSlug: string | number, number: string | number ], options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: merge.url(args, options),
    method: 'post',
})

merge.definition = {
    methods: ["post"],
    url: '/reviews/{repoSlug}/{number}/merge',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Reviews\ReviewActionController::merge
* @see app/Http/Controllers/Reviews/ReviewActionController.php:56
* @route '/reviews/{repoSlug}/{number}/merge'
*/
merge.url = (args: { repoSlug: string | number, number: string | number } | [repoSlug: string | number, number: string | number ], options?: RouteQueryOptions) => {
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

    return merge.definition.url
            .replace('{repoSlug}', parsedArgs.repoSlug.toString())
            .replace('{number}', parsedArgs.number.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Reviews\ReviewActionController::merge
* @see app/Http/Controllers/Reviews/ReviewActionController.php:56
* @route '/reviews/{repoSlug}/{number}/merge'
*/
merge.post = (args: { repoSlug: string | number, number: string | number } | [repoSlug: string | number, number: string | number ], options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: merge.url(args, options),
    method: 'post',
})

/**
* @see \App\Http\Controllers\Reviews\ReviewActionController::linkIssue
* @see app/Http/Controllers/Reviews/ReviewActionController.php:66
* @route '/reviews/{repoSlug}/{number}/issue'
*/
export const linkIssue = (args: { repoSlug: string | number, number: string | number } | [repoSlug: string | number, number: string | number ], options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: linkIssue.url(args, options),
    method: 'post',
})

linkIssue.definition = {
    methods: ["post"],
    url: '/reviews/{repoSlug}/{number}/issue',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Reviews\ReviewActionController::linkIssue
* @see app/Http/Controllers/Reviews/ReviewActionController.php:66
* @route '/reviews/{repoSlug}/{number}/issue'
*/
linkIssue.url = (args: { repoSlug: string | number, number: string | number } | [repoSlug: string | number, number: string | number ], options?: RouteQueryOptions) => {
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

    return linkIssue.definition.url
            .replace('{repoSlug}', parsedArgs.repoSlug.toString())
            .replace('{number}', parsedArgs.number.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Reviews\ReviewActionController::linkIssue
* @see app/Http/Controllers/Reviews/ReviewActionController.php:66
* @route '/reviews/{repoSlug}/{number}/issue'
*/
linkIssue.post = (args: { repoSlug: string | number, number: string | number } | [repoSlug: string | number, number: string | number ], options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: linkIssue.url(args, options),
    method: 'post',
})

/**
* @see \App\Http\Controllers\Reviews\ReviewActionController::unlinkIssue
* @see app/Http/Controllers/Reviews/ReviewActionController.php:76
* @route '/reviews/{repoSlug}/{number}/issue'
*/
export const unlinkIssue = (args: { repoSlug: string | number, number: string | number } | [repoSlug: string | number, number: string | number ], options?: RouteQueryOptions): RouteDefinition<'delete'> => ({
    url: unlinkIssue.url(args, options),
    method: 'delete',
})

unlinkIssue.definition = {
    methods: ["delete"],
    url: '/reviews/{repoSlug}/{number}/issue',
} satisfies RouteDefinition<["delete"]>

/**
* @see \App\Http\Controllers\Reviews\ReviewActionController::unlinkIssue
* @see app/Http/Controllers/Reviews/ReviewActionController.php:76
* @route '/reviews/{repoSlug}/{number}/issue'
*/
unlinkIssue.url = (args: { repoSlug: string | number, number: string | number } | [repoSlug: string | number, number: string | number ], options?: RouteQueryOptions) => {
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

    return unlinkIssue.definition.url
            .replace('{repoSlug}', parsedArgs.repoSlug.toString())
            .replace('{number}', parsedArgs.number.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Reviews\ReviewActionController::unlinkIssue
* @see app/Http/Controllers/Reviews/ReviewActionController.php:76
* @route '/reviews/{repoSlug}/{number}/issue'
*/
unlinkIssue.delete = (args: { repoSlug: string | number, number: string | number } | [repoSlug: string | number, number: string | number ], options?: RouteQueryOptions): RouteDefinition<'delete'> => ({
    url: unlinkIssue.url(args, options),
    method: 'delete',
})

/**
* @see \App\Http\Controllers\Reviews\ReviewActionController::approveOwn
* @see app/Http/Controllers/Reviews/ReviewActionController.php:89
* @route '/reviews/{repoSlug}/{number}/self-review'
*/
export const approveOwn = (args: { repoSlug: string | number, number: string | number } | [repoSlug: string | number, number: string | number ], options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: approveOwn.url(args, options),
    method: 'post',
})

approveOwn.definition = {
    methods: ["post"],
    url: '/reviews/{repoSlug}/{number}/self-review',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Reviews\ReviewActionController::approveOwn
* @see app/Http/Controllers/Reviews/ReviewActionController.php:89
* @route '/reviews/{repoSlug}/{number}/self-review'
*/
approveOwn.url = (args: { repoSlug: string | number, number: string | number } | [repoSlug: string | number, number: string | number ], options?: RouteQueryOptions) => {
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

    return approveOwn.definition.url
            .replace('{repoSlug}', parsedArgs.repoSlug.toString())
            .replace('{number}', parsedArgs.number.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Reviews\ReviewActionController::approveOwn
* @see app/Http/Controllers/Reviews/ReviewActionController.php:89
* @route '/reviews/{repoSlug}/{number}/self-review'
*/
approveOwn.post = (args: { repoSlug: string | number, number: string | number } | [repoSlug: string | number, number: string | number ], options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: approveOwn.url(args, options),
    method: 'post',
})

/**
* @see \App\Http\Controllers\Reviews\ReviewActionController::askForFixes
* @see app/Http/Controllers/Reviews/ReviewActionController.php:102
* @route '/reviews/{repoSlug}/{number}/fixes'
*/
export const askForFixes = (args: { repoSlug: string | number, number: string | number } | [repoSlug: string | number, number: string | number ], options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: askForFixes.url(args, options),
    method: 'post',
})

askForFixes.definition = {
    methods: ["post"],
    url: '/reviews/{repoSlug}/{number}/fixes',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Reviews\ReviewActionController::askForFixes
* @see app/Http/Controllers/Reviews/ReviewActionController.php:102
* @route '/reviews/{repoSlug}/{number}/fixes'
*/
askForFixes.url = (args: { repoSlug: string | number, number: string | number } | [repoSlug: string | number, number: string | number ], options?: RouteQueryOptions) => {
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

    return askForFixes.definition.url
            .replace('{repoSlug}', parsedArgs.repoSlug.toString())
            .replace('{number}', parsedArgs.number.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Reviews\ReviewActionController::askForFixes
* @see app/Http/Controllers/Reviews/ReviewActionController.php:102
* @route '/reviews/{repoSlug}/{number}/fixes'
*/
askForFixes.post = (args: { repoSlug: string | number, number: string | number } | [repoSlug: string | number, number: string | number ], options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: askForFixes.url(args, options),
    method: 'post',
})

const ReviewActionController = { submit, askForReview, merge, linkIssue, unlinkIssue, approveOwn, askForFixes }

export default ReviewActionController