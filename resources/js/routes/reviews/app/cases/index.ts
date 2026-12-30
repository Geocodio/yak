import { queryParams, type RouteQueryOptions, type RouteDefinition, applyUrlDefaults } from './../../../../wayfinder'
/**
* @see \App\Http\Controllers\ReviewAppController::store
* @see app/Http/Controllers/ReviewAppController.php:83
* @route '/reviews/{repoSlug}/{number}/app/cases'
*/
export const store = (args: { repoSlug: string | number, number: string | number } | [repoSlug: string | number, number: string | number ], options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: store.url(args, options),
    method: 'post',
})

store.definition = {
    methods: ["post"],
    url: '/reviews/{repoSlug}/{number}/app/cases',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\ReviewAppController::store
* @see app/Http/Controllers/ReviewAppController.php:83
* @route '/reviews/{repoSlug}/{number}/app/cases'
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
* @see \App\Http\Controllers\ReviewAppController::store
* @see app/Http/Controllers/ReviewAppController.php:83
* @route '/reviews/{repoSlug}/{number}/app/cases'
*/
store.post = (args: { repoSlug: string | number, number: string | number } | [repoSlug: string | number, number: string | number ], options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: store.url(args, options),
    method: 'post',
})

/**
* @see \App\Http\Controllers\ReviewAppController::destroy
* @see app/Http/Controllers/ReviewAppController.php:101
* @route '/reviews/{repoSlug}/{number}/app/cases/{set}'
*/
export const destroy = (args: { repoSlug: string | number, number: string | number, set: string | number } | [repoSlug: string | number, number: string | number, set: string | number ], options?: RouteQueryOptions): RouteDefinition<'delete'> => ({
    url: destroy.url(args, options),
    method: 'delete',
})

destroy.definition = {
    methods: ["delete"],
    url: '/reviews/{repoSlug}/{number}/app/cases/{set}',
} satisfies RouteDefinition<["delete"]>

/**
* @see \App\Http\Controllers\ReviewAppController::destroy
* @see app/Http/Controllers/ReviewAppController.php:101
* @route '/reviews/{repoSlug}/{number}/app/cases/{set}'
*/
destroy.url = (args: { repoSlug: string | number, number: string | number, set: string | number } | [repoSlug: string | number, number: string | number, set: string | number ], options?: RouteQueryOptions) => {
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

    return destroy.definition.url
            .replace('{repoSlug}', parsedArgs.repoSlug.toString())
            .replace('{number}', parsedArgs.number.toString())
            .replace('{set}', parsedArgs.set.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\ReviewAppController::destroy
* @see app/Http/Controllers/ReviewAppController.php:101
* @route '/reviews/{repoSlug}/{number}/app/cases/{set}'
*/
destroy.delete = (args: { repoSlug: string | number, number: string | number, set: string | number } | [repoSlug: string | number, number: string | number, set: string | number ], options?: RouteQueryOptions): RouteDefinition<'delete'> => ({
    url: destroy.url(args, options),
    method: 'delete',
})

const cases = {
    store: Object.assign(store, store),
    destroy: Object.assign(destroy, destroy),
}

export default cases