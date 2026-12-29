import { queryParams, type RouteQueryOptions, type RouteDefinition, applyUrlDefaults } from './../../../../../wayfinder'
/**
* @see \App\Http\Controllers\Reviews\ReviewShowController::__invoke
* @see app/Http/Controllers/Reviews/ReviewShowController.php:14
* @route '/reviews/{repoSlug}/{number}'
*/
const ReviewShowController = (args: { repoSlug: string | number, number: string | number } | [repoSlug: string | number, number: string | number ], options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: ReviewShowController.url(args, options),
    method: 'get',
})

ReviewShowController.definition = {
    methods: ["get","head"],
    url: '/reviews/{repoSlug}/{number}',
} satisfies RouteDefinition<["get","head"]>

/**
* @see \App\Http\Controllers\Reviews\ReviewShowController::__invoke
* @see app/Http/Controllers/Reviews/ReviewShowController.php:14
* @route '/reviews/{repoSlug}/{number}'
*/
ReviewShowController.url = (args: { repoSlug: string | number, number: string | number } | [repoSlug: string | number, number: string | number ], options?: RouteQueryOptions) => {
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

    return ReviewShowController.definition.url
            .replace('{repoSlug}', parsedArgs.repoSlug.toString())
            .replace('{number}', parsedArgs.number.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Reviews\ReviewShowController::__invoke
* @see app/Http/Controllers/Reviews/ReviewShowController.php:14
* @route '/reviews/{repoSlug}/{number}'
*/
ReviewShowController.get = (args: { repoSlug: string | number, number: string | number } | [repoSlug: string | number, number: string | number ], options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: ReviewShowController.url(args, options),
    method: 'get',
})

/**
* @see \App\Http\Controllers\Reviews\ReviewShowController::__invoke
* @see app/Http/Controllers/Reviews/ReviewShowController.php:14
* @route '/reviews/{repoSlug}/{number}'
*/
ReviewShowController.head = (args: { repoSlug: string | number, number: string | number } | [repoSlug: string | number, number: string | number ], options?: RouteQueryOptions): RouteDefinition<'head'> => ({
    url: ReviewShowController.url(args, options),
    method: 'head',
})

export default ReviewShowController