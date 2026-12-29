import { queryParams, type RouteQueryOptions, type RouteDefinition, applyUrlDefaults } from './../../../../wayfinder'
/**
* @see \App\Http\Controllers\ReviewQuestionController::index
* @see app/Http/Controllers/ReviewQuestionController.php:25
* @route '/reviews/{repoSlug}/{number}/questions'
*/
export const index = (args: { repoSlug: string | number, number: string | number } | [repoSlug: string | number, number: string | number ], options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: index.url(args, options),
    method: 'get',
})

index.definition = {
    methods: ["get","head"],
    url: '/reviews/{repoSlug}/{number}/questions',
} satisfies RouteDefinition<["get","head"]>

/**
* @see \App\Http\Controllers\ReviewQuestionController::index
* @see app/Http/Controllers/ReviewQuestionController.php:25
* @route '/reviews/{repoSlug}/{number}/questions'
*/
index.url = (args: { repoSlug: string | number, number: string | number } | [repoSlug: string | number, number: string | number ], options?: RouteQueryOptions) => {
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

    return index.definition.url
            .replace('{repoSlug}', parsedArgs.repoSlug.toString())
            .replace('{number}', parsedArgs.number.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\ReviewQuestionController::index
* @see app/Http/Controllers/ReviewQuestionController.php:25
* @route '/reviews/{repoSlug}/{number}/questions'
*/
index.get = (args: { repoSlug: string | number, number: string | number } | [repoSlug: string | number, number: string | number ], options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: index.url(args, options),
    method: 'get',
})

/**
* @see \App\Http\Controllers\ReviewQuestionController::index
* @see app/Http/Controllers/ReviewQuestionController.php:25
* @route '/reviews/{repoSlug}/{number}/questions'
*/
index.head = (args: { repoSlug: string | number, number: string | number } | [repoSlug: string | number, number: string | number ], options?: RouteQueryOptions): RouteDefinition<'head'> => ({
    url: index.url(args, options),
    method: 'head',
})

/**
* @see \App\Http\Controllers\ReviewQuestionController::store
* @see app/Http/Controllers/ReviewQuestionController.php:33
* @route '/reviews/{repoSlug}/{number}/questions'
*/
export const store = (args: { repoSlug: string | number, number: string | number } | [repoSlug: string | number, number: string | number ], options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: store.url(args, options),
    method: 'post',
})

store.definition = {
    methods: ["post"],
    url: '/reviews/{repoSlug}/{number}/questions',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\ReviewQuestionController::store
* @see app/Http/Controllers/ReviewQuestionController.php:33
* @route '/reviews/{repoSlug}/{number}/questions'
*/
store.url = (args: { repoSlug: string | number, number: string | number } | [repoSlug: string | number, number: string | number ], options?: RouteQueryOptions) => {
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

    return store.definition.url
            .replace('{repoSlug}', parsedArgs.repoSlug.toString())
            .replace('{number}', parsedArgs.number.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\ReviewQuestionController::store
* @see app/Http/Controllers/ReviewQuestionController.php:33
* @route '/reviews/{repoSlug}/{number}/questions'
*/
store.post = (args: { repoSlug: string | number, number: string | number } | [repoSlug: string | number, number: string | number ], options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: store.url(args, options),
    method: 'post',
})

/**
* @see \App\Http\Controllers\ReviewQuestionController::comment
* @see app/Http/Controllers/ReviewQuestionController.php:40
* @route '/reviews/{repoSlug}/{number}/comments'
*/
export const comment = (args: { repoSlug: string | number, number: string | number } | [repoSlug: string | number, number: string | number ], options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: comment.url(args, options),
    method: 'post',
})

comment.definition = {
    methods: ["post"],
    url: '/reviews/{repoSlug}/{number}/comments',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\ReviewQuestionController::comment
* @see app/Http/Controllers/ReviewQuestionController.php:40
* @route '/reviews/{repoSlug}/{number}/comments'
*/
comment.url = (args: { repoSlug: string | number, number: string | number } | [repoSlug: string | number, number: string | number ], options?: RouteQueryOptions) => {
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

    return comment.definition.url
            .replace('{repoSlug}', parsedArgs.repoSlug.toString())
            .replace('{number}', parsedArgs.number.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\ReviewQuestionController::comment
* @see app/Http/Controllers/ReviewQuestionController.php:40
* @route '/reviews/{repoSlug}/{number}/comments'
*/
comment.post = (args: { repoSlug: string | number, number: string | number } | [repoSlug: string | number, number: string | number ], options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: comment.url(args, options),
    method: 'post',
})

/**
* @see \App\Http\Controllers\ReviewQuestionController::commentState
* @see app/Http/Controllers/ReviewQuestionController.php:51
* @route '/reviews/{repoSlug}/{number}/comments/{run}'
*/
export const commentState = (args: { repoSlug: string | number, number: string | number, run: string | number } | [repoSlug: string | number, number: string | number, run: string | number ], options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: commentState.url(args, options),
    method: 'get',
})

commentState.definition = {
    methods: ["get","head"],
    url: '/reviews/{repoSlug}/{number}/comments/{run}',
} satisfies RouteDefinition<["get","head"]>

/**
* @see \App\Http\Controllers\ReviewQuestionController::commentState
* @see app/Http/Controllers/ReviewQuestionController.php:51
* @route '/reviews/{repoSlug}/{number}/comments/{run}'
*/
commentState.url = (args: { repoSlug: string | number, number: string | number, run: string | number } | [repoSlug: string | number, number: string | number, run: string | number ], options?: RouteQueryOptions) => {
    if (Array.isArray(args)) {
        args = {
            repoSlug: args[0],
            number: args[1],
            run: args[2],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        repoSlug: args.repoSlug,
        number: args.number,
        run: args.run,
    }

    return commentState.definition.url
            .replace('{repoSlug}', parsedArgs.repoSlug.toString())
            .replace('{number}', parsedArgs.number.toString())
            .replace('{run}', parsedArgs.run.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\ReviewQuestionController::commentState
* @see app/Http/Controllers/ReviewQuestionController.php:51
* @route '/reviews/{repoSlug}/{number}/comments/{run}'
*/
commentState.get = (args: { repoSlug: string | number, number: string | number, run: string | number } | [repoSlug: string | number, number: string | number, run: string | number ], options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: commentState.url(args, options),
    method: 'get',
})

/**
* @see \App\Http\Controllers\ReviewQuestionController::commentState
* @see app/Http/Controllers/ReviewQuestionController.php:51
* @route '/reviews/{repoSlug}/{number}/comments/{run}'
*/
commentState.head = (args: { repoSlug: string | number, number: string | number, run: string | number } | [repoSlug: string | number, number: string | number, run: string | number ], options?: RouteQueryOptions): RouteDefinition<'head'> => ({
    url: commentState.url(args, options),
    method: 'head',
})

const ReviewQuestionController = { index, store, comment, commentState }

export default ReviewQuestionController