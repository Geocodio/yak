import { queryParams, type RouteQueryOptions, type RouteDefinition, applyUrlDefaults } from './../../../../../wayfinder'
/**
* @see \App\Http\Controllers\Reviews\ReviewDraftController::markViewed
* @see app/Http/Controllers/Reviews/ReviewDraftController.php:48
* @route '/reviews/{repoSlug}/{number}/viewed'
*/
export const markViewed = (args: { repoSlug: string | number, number: string | number } | [repoSlug: string | number, number: string | number ], options?: RouteQueryOptions): RouteDefinition<'put'> => ({
    url: markViewed.url(args, options),
    method: 'put',
})

markViewed.definition = {
    methods: ["put"],
    url: '/reviews/{repoSlug}/{number}/viewed',
} satisfies RouteDefinition<["put"]>

/**
* @see \App\Http\Controllers\Reviews\ReviewDraftController::markViewed
* @see app/Http/Controllers/Reviews/ReviewDraftController.php:48
* @route '/reviews/{repoSlug}/{number}/viewed'
*/
markViewed.url = (args: { repoSlug: string | number, number: string | number } | [repoSlug: string | number, number: string | number ], options?: RouteQueryOptions) => {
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

    return markViewed.definition.url
            .replace('{repoSlug}', parsedArgs.repoSlug.toString())
            .replace('{number}', parsedArgs.number.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Reviews\ReviewDraftController::markViewed
* @see app/Http/Controllers/Reviews/ReviewDraftController.php:48
* @route '/reviews/{repoSlug}/{number}/viewed'
*/
markViewed.put = (args: { repoSlug: string | number, number: string | number } | [repoSlug: string | number, number: string | number ], options?: RouteQueryOptions): RouteDefinition<'put'> => ({
    url: markViewed.url(args, options),
    method: 'put',
})

/**
* @see \App\Http\Controllers\Reviews\ReviewDraftController::saveComment
* @see app/Http/Controllers/Reviews/ReviewDraftController.php:24
* @route '/reviews/{repoSlug}/{number}/comments/{comment}'
*/
export const saveComment = (args: { repoSlug: string | number, number: string | number, comment: string | number } | [repoSlug: string | number, number: string | number, comment: string | number ], options?: RouteQueryOptions): RouteDefinition<'put'> => ({
    url: saveComment.url(args, options),
    method: 'put',
})

saveComment.definition = {
    methods: ["put"],
    url: '/reviews/{repoSlug}/{number}/comments/{comment}',
} satisfies RouteDefinition<["put"]>

/**
* @see \App\Http\Controllers\Reviews\ReviewDraftController::saveComment
* @see app/Http/Controllers/Reviews/ReviewDraftController.php:24
* @route '/reviews/{repoSlug}/{number}/comments/{comment}'
*/
saveComment.url = (args: { repoSlug: string | number, number: string | number, comment: string | number } | [repoSlug: string | number, number: string | number, comment: string | number ], options?: RouteQueryOptions) => {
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

    return saveComment.definition.url
            .replace('{repoSlug}', parsedArgs.repoSlug.toString())
            .replace('{number}', parsedArgs.number.toString())
            .replace('{comment}', parsedArgs.comment.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Reviews\ReviewDraftController::saveComment
* @see app/Http/Controllers/Reviews/ReviewDraftController.php:24
* @route '/reviews/{repoSlug}/{number}/comments/{comment}'
*/
saveComment.put = (args: { repoSlug: string | number, number: string | number, comment: string | number } | [repoSlug: string | number, number: string | number, comment: string | number ], options?: RouteQueryOptions): RouteDefinition<'put'> => ({
    url: saveComment.url(args, options),
    method: 'put',
})

/**
* @see \App\Http\Controllers\Reviews\ReviewDraftController::deleteComment
* @see app/Http/Controllers/Reviews/ReviewDraftController.php:38
* @route '/reviews/{repoSlug}/{number}/comments/{comment}'
*/
export const deleteComment = (args: { repoSlug: string | number, number: string | number, comment: string | number } | [repoSlug: string | number, number: string | number, comment: string | number ], options?: RouteQueryOptions): RouteDefinition<'delete'> => ({
    url: deleteComment.url(args, options),
    method: 'delete',
})

deleteComment.definition = {
    methods: ["delete"],
    url: '/reviews/{repoSlug}/{number}/comments/{comment}',
} satisfies RouteDefinition<["delete"]>

/**
* @see \App\Http\Controllers\Reviews\ReviewDraftController::deleteComment
* @see app/Http/Controllers/Reviews/ReviewDraftController.php:38
* @route '/reviews/{repoSlug}/{number}/comments/{comment}'
*/
deleteComment.url = (args: { repoSlug: string | number, number: string | number, comment: string | number } | [repoSlug: string | number, number: string | number, comment: string | number ], options?: RouteQueryOptions) => {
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

    return deleteComment.definition.url
            .replace('{repoSlug}', parsedArgs.repoSlug.toString())
            .replace('{number}', parsedArgs.number.toString())
            .replace('{comment}', parsedArgs.comment.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Reviews\ReviewDraftController::deleteComment
* @see app/Http/Controllers/Reviews/ReviewDraftController.php:38
* @route '/reviews/{repoSlug}/{number}/comments/{comment}'
*/
deleteComment.delete = (args: { repoSlug: string | number, number: string | number, comment: string | number } | [repoSlug: string | number, number: string | number, comment: string | number ], options?: RouteQueryOptions): RouteDefinition<'delete'> => ({
    url: deleteComment.url(args, options),
    method: 'delete',
})

const ReviewDraftController = { markViewed, saveComment, deleteComment }

export default ReviewDraftController