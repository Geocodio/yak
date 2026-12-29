import { queryParams, type RouteQueryOptions, type RouteDefinition, applyUrlDefaults } from './../../../wayfinder'
/**
* @see \App\Http\Controllers\ReviewQuestionController::store
* @see app/Http/Controllers/ReviewQuestionController.php:40
* @route '/reviews/{repoSlug}/{number}/comments'
*/
export const store = (args: { repoSlug: string | number, number: string | number } | [repoSlug: string | number, number: string | number ], options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: store.url(args, options),
    method: 'post',
})

store.definition = {
    methods: ["post"],
    url: '/reviews/{repoSlug}/{number}/comments',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\ReviewQuestionController::store
* @see app/Http/Controllers/ReviewQuestionController.php:40
* @route '/reviews/{repoSlug}/{number}/comments'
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
* @see app/Http/Controllers/ReviewQuestionController.php:40
* @route '/reviews/{repoSlug}/{number}/comments'
*/
store.post = (args: { repoSlug: string | number, number: string | number } | [repoSlug: string | number, number: string | number ], options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: store.url(args, options),
    method: 'post',
})

/**
* @see \App\Http\Controllers\ReviewQuestionController::show
* @see app/Http/Controllers/ReviewQuestionController.php:51
* @route '/reviews/{repoSlug}/{number}/comments/{run}'
*/
export const show = (args: { repoSlug: string | number, number: string | number, run: string | number } | [repoSlug: string | number, number: string | number, run: string | number ], options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: show.url(args, options),
    method: 'get',
})

show.definition = {
    methods: ["get","head"],
    url: '/reviews/{repoSlug}/{number}/comments/{run}',
} satisfies RouteDefinition<["get","head"]>

/**
* @see \App\Http\Controllers\ReviewQuestionController::show
* @see app/Http/Controllers/ReviewQuestionController.php:51
* @route '/reviews/{repoSlug}/{number}/comments/{run}'
*/
show.url = (args: { repoSlug: string | number, number: string | number, run: string | number } | [repoSlug: string | number, number: string | number, run: string | number ], options?: RouteQueryOptions) => {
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

    return show.definition.url
            .replace('{repoSlug}', parsedArgs.repoSlug.toString())
            .replace('{number}', parsedArgs.number.toString())
            .replace('{run}', parsedArgs.run.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\ReviewQuestionController::show
* @see app/Http/Controllers/ReviewQuestionController.php:51
* @route '/reviews/{repoSlug}/{number}/comments/{run}'
*/
show.get = (args: { repoSlug: string | number, number: string | number, run: string | number } | [repoSlug: string | number, number: string | number, run: string | number ], options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: show.url(args, options),
    method: 'get',
})

/**
* @see \App\Http\Controllers\ReviewQuestionController::show
* @see app/Http/Controllers/ReviewQuestionController.php:51
* @route '/reviews/{repoSlug}/{number}/comments/{run}'
*/
show.head = (args: { repoSlug: string | number, number: string | number, run: string | number } | [repoSlug: string | number, number: string | number, run: string | number ], options?: RouteQueryOptions): RouteDefinition<'head'> => ({
    url: show.url(args, options),
    method: 'head',
})

const comments = {
    store: Object.assign(store, store),
    show: Object.assign(show, show),
}

export default comments