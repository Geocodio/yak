import { queryParams, type RouteQueryOptions, type RouteDefinition, applyUrlDefaults } from './../../../../../wayfinder'
/**
* @see \App\Http\Controllers\Reviews\ReviewImageController::__invoke
* @see app/Http/Controllers/Reviews/ReviewImageController.php:18
* @route '/reviews/{repoSlug}/{number}/images/{asset}'
*/
const ReviewImageController = (args: { repoSlug: string | number, number: string | number, asset: string | number } | [repoSlug: string | number, number: string | number, asset: string | number ], options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: ReviewImageController.url(args, options),
    method: 'get',
})

ReviewImageController.definition = {
    methods: ["get","head"],
    url: '/reviews/{repoSlug}/{number}/images/{asset}',
} satisfies RouteDefinition<["get","head"]>

/**
* @see \App\Http\Controllers\Reviews\ReviewImageController::__invoke
* @see app/Http/Controllers/Reviews/ReviewImageController.php:18
* @route '/reviews/{repoSlug}/{number}/images/{asset}'
*/
ReviewImageController.url = (args: { repoSlug: string | number, number: string | number, asset: string | number } | [repoSlug: string | number, number: string | number, asset: string | number ], options?: RouteQueryOptions) => {
    if (Array.isArray(args)) {
        args = {
            repoSlug: args[0],
            number: args[1],
            asset: args[2],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        repoSlug: args.repoSlug,
        number: args.number,
        asset: args.asset,
    }

    return ReviewImageController.definition.url
            .replace('{repoSlug}', parsedArgs.repoSlug.toString())
            .replace('{number}', parsedArgs.number.toString())
            .replace('{asset}', parsedArgs.asset.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Reviews\ReviewImageController::__invoke
* @see app/Http/Controllers/Reviews/ReviewImageController.php:18
* @route '/reviews/{repoSlug}/{number}/images/{asset}'
*/
ReviewImageController.get = (args: { repoSlug: string | number, number: string | number, asset: string | number } | [repoSlug: string | number, number: string | number, asset: string | number ], options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: ReviewImageController.url(args, options),
    method: 'get',
})

/**
* @see \App\Http\Controllers\Reviews\ReviewImageController::__invoke
* @see app/Http/Controllers/Reviews/ReviewImageController.php:18
* @route '/reviews/{repoSlug}/{number}/images/{asset}'
*/
ReviewImageController.head = (args: { repoSlug: string | number, number: string | number, asset: string | number } | [repoSlug: string | number, number: string | number, asset: string | number ], options?: RouteQueryOptions): RouteDefinition<'head'> => ({
    url: ReviewImageController.url(args, options),
    method: 'head',
})

export default ReviewImageController