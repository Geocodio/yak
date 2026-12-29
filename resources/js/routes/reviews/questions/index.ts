import { queryParams, type RouteQueryOptions, type RouteDefinition, applyUrlDefaults } from './../../../wayfinder'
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

const questions = {
    index: Object.assign(index, index),
    store: Object.assign(store, store),
}

export default questions