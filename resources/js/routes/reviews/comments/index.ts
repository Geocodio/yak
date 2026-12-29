import { queryParams, type RouteQueryOptions, type RouteDefinition, applyUrlDefaults } from './../../../wayfinder'
/**
* @see \App\Http\Controllers\Reviews\ReviewDraftController::save
* @see app/Http/Controllers/Reviews/ReviewDraftController.php:24
* @route '/reviews/{repoSlug}/{number}/comments/{comment}'
*/
export const save = (args: { repoSlug: string | number, number: string | number, comment: string | number } | [repoSlug: string | number, number: string | number, comment: string | number ], options?: RouteQueryOptions): RouteDefinition<'put'> => ({
    url: save.url(args, options),
    method: 'put',
})

save.definition = {
    methods: ["put"],
    url: '/reviews/{repoSlug}/{number}/comments/{comment}',
} satisfies RouteDefinition<["put"]>

/**
* @see \App\Http\Controllers\Reviews\ReviewDraftController::save
* @see app/Http/Controllers/Reviews/ReviewDraftController.php:24
* @route '/reviews/{repoSlug}/{number}/comments/{comment}'
*/
save.url = (args: { repoSlug: string | number, number: string | number, comment: string | number } | [repoSlug: string | number, number: string | number, comment: string | number ], options?: RouteQueryOptions) => {
    if (Array.isArray(args)) {
        args = {
            repoSlug: args[0],
            number: args[1],
            comment: args[2],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        repoSlug: args.repoSlug,
        number: args.number,
        comment: args.comment,
    }

    return save.definition.url
            .replace('{repoSlug}', parsedArgs.repoSlug.toString())
            .replace('{number}', parsedArgs.number.toString())
            .replace('{comment}', parsedArgs.comment.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Reviews\ReviewDraftController::save
* @see app/Http/Controllers/Reviews/ReviewDraftController.php:24
* @route '/reviews/{repoSlug}/{number}/comments/{comment}'
*/
save.put = (args: { repoSlug: string | number, number: string | number, comment: string | number } | [repoSlug: string | number, number: string | number, comment: string | number ], options?: RouteQueryOptions): RouteDefinition<'put'> => ({
    url: save.url(args, options),
    method: 'put',
})

/**
* @see \App\Http\Controllers\Reviews\ReviewDraftController::deleteMethod
* @see app/Http/Controllers/Reviews/ReviewDraftController.php:38
* @route '/reviews/{repoSlug}/{number}/comments/{comment}'
*/
export const deleteMethod = (args: { repoSlug: string | number, number: string | number, comment: string | number } | [repoSlug: string | number, number: string | number, comment: string | number ], options?: RouteQueryOptions): RouteDefinition<'delete'> => ({
    url: deleteMethod.url(args, options),
    method: 'delete',
})

deleteMethod.definition = {
    methods: ["delete"],
    url: '/reviews/{repoSlug}/{number}/comments/{comment}',
} satisfies RouteDefinition<["delete"]>

/**
* @see \App\Http\Controllers\Reviews\ReviewDraftController::deleteMethod
* @see app/Http/Controllers/Reviews/ReviewDraftController.php:38
* @route '/reviews/{repoSlug}/{number}/comments/{comment}'
*/
deleteMethod.url = (args: { repoSlug: string | number, number: string | number, comment: string | number } | [repoSlug: string | number, number: string | number, comment: string | number ], options?: RouteQueryOptions) => {
    if (Array.isArray(args)) {
        args = {
            repoSlug: args[0],
            number: args[1],
            comment: args[2],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        repoSlug: args.repoSlug,
        number: args.number,
        comment: args.comment,
    }

    return deleteMethod.definition.url
            .replace('{repoSlug}', parsedArgs.repoSlug.toString())
            .replace('{number}', parsedArgs.number.toString())
            .replace('{comment}', parsedArgs.comment.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Reviews\ReviewDraftController::deleteMethod
* @see app/Http/Controllers/Reviews/ReviewDraftController.php:38
* @route '/reviews/{repoSlug}/{number}/comments/{comment}'
*/
deleteMethod.delete = (args: { repoSlug: string | number, number: string | number, comment: string | number } | [repoSlug: string | number, number: string | number, comment: string | number ], options?: RouteQueryOptions): RouteDefinition<'delete'> => ({
    url: deleteMethod.url(args, options),
    method: 'delete',
})

const comments = {
    save: Object.assign(save, save),
    delete: Object.assign(deleteMethod, deleteMethod),
}

export default comments