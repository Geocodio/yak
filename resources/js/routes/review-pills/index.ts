import { queryParams, type RouteQueryOptions, type RouteDefinition, applyUrlDefaults } from './../../wayfinder'
/**
* @see \App\Http\Controllers\ReviewPillController::show
* @see app/Http/Controllers/ReviewPillController.php:15
* @route '/review-pills/{kind}/{label}.png'
*/
export const show = (args: { kind: string | number, label: string | number } | [kind: string | number, label: string | number ], options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: show.url(args, options),
    method: 'get',
})

show.definition = {
    methods: ["get","head"],
    url: '/review-pills/{kind}/{label}.png',
} satisfies RouteDefinition<["get","head"]>

/**
* @see \App\Http\Controllers\ReviewPillController::show
* @see app/Http/Controllers/ReviewPillController.php:15
* @route '/review-pills/{kind}/{label}.png'
*/
show.url = (args: { kind: string | number, label: string | number } | [kind: string | number, label: string | number ], options?: RouteQueryOptions) => {
    if (Array.isArray(args)) {
        args = {
            kind: args[0],
            label: args[1],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        kind: args.kind,
        label: args.label,
    }

    return show.definition.url
            .replace('{kind}', parsedArgs.kind.toString())
            .replace('{label}', parsedArgs.label.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\ReviewPillController::show
* @see app/Http/Controllers/ReviewPillController.php:15
* @route '/review-pills/{kind}/{label}.png'
*/
show.get = (args: { kind: string | number, label: string | number } | [kind: string | number, label: string | number ], options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: show.url(args, options),
    method: 'get',
})

/**
* @see \App\Http\Controllers\ReviewPillController::show
* @see app/Http/Controllers/ReviewPillController.php:15
* @route '/review-pills/{kind}/{label}.png'
*/
show.head = (args: { kind: string | number, label: string | number } | [kind: string | number, label: string | number ], options?: RouteQueryOptions): RouteDefinition<'head'> => ({
    url: show.url(args, options),
    method: 'head',
})

const reviewPills = {
    show: Object.assign(show, show),
}

export default reviewPills