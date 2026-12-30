import { queryParams, type RouteQueryOptions, type RouteDefinition, applyUrlDefaults } from './../../../wayfinder'
/**
* @see \App\Http\Controllers\Reviews\ReviewImageController::__invoke
* @see app/Http/Controllers/Reviews/ReviewImageController.php:18
* @route '/reviews/{repoSlug}/{number}/images/{asset}'
*/
export const show = (args: { repoSlug: string | number, number: string | number, asset: string | number } | [repoSlug: string | number, number: string | number, asset: string | number ], options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: show.url(args, options),
    method: 'get',
})

show.definition = {
    methods: ["get","head"],
    url: '/reviews/{repoSlug}/{number}/images/{asset}',
} satisfies RouteDefinition<["get","head"]>

/**
* @see \App\Http\Controllers\Reviews\ReviewImageController::__invoke
* @see app/Http/Controllers/Reviews/ReviewImageController.php:18
* @route '/reviews/{repoSlug}/{number}/images/{asset}'
*/
show.url = (args: { repoSlug: string | number, number: string | number, asset: string | number } | [repoSlug: string | number, number: string | number, asset: string | number ], options?: RouteQueryOptions) => {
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

    return show.definition.url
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
show.get = (args: { repoSlug: string | number, number: string | number, asset: string | number } | [repoSlug: string | number, number: string | number, asset: string | number ], options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: show.url(args, options),
    method: 'get',
})

/**
* @see \App\Http\Controllers\Reviews\ReviewImageController::__invoke
* @see app/Http/Controllers/Reviews/ReviewImageController.php:18
* @route '/reviews/{repoSlug}/{number}/images/{asset}'
*/
show.head = (args: { repoSlug: string | number, number: string | number, asset: string | number } | [repoSlug: string | number, number: string | number, asset: string | number ], options?: RouteQueryOptions): RouteDefinition<'head'> => ({
    url: show.url(args, options),
    method: 'head',
})

const images = {
    show: Object.assign(show, show),
}

export default images