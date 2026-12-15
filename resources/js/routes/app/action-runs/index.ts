import { queryParams, type RouteQueryOptions, type RouteDefinition, applyUrlDefaults } from './../../../wayfinder'
/**
* @see \App\Http\Controllers\Api\App\ActionRunController::show
* @see app/Http/Controllers/Api/App/ActionRunController.php:19
* @route '/api/app/v1/action-runs/{actionRun}'
*/
export const show = (args: { actionRun: string | number } | [actionRun: string | number ] | string | number, options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: show.url(args, options),
    method: 'get',
})

show.definition = {
    methods: ["get","head"],
    url: '/api/app/v1/action-runs/{actionRun}',
} satisfies RouteDefinition<["get","head"]>

/**
* @see \App\Http\Controllers\Api\App\ActionRunController::show
* @see app/Http/Controllers/Api/App/ActionRunController.php:19
* @route '/api/app/v1/action-runs/{actionRun}'
*/
show.url = (args: { actionRun: string | number } | [actionRun: string | number ] | string | number, options?: RouteQueryOptions) => {
    if (typeof args === 'string' || typeof args === 'number') {
        args = { actionRun: args }
    }

    if (Array.isArray(args)) {
        args = {
            actionRun: args[0],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        actionRun: args.actionRun,
    }

    return show.definition.url
            .replace('{actionRun}', parsedArgs.actionRun.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Api\App\ActionRunController::show
* @see app/Http/Controllers/Api/App/ActionRunController.php:19
* @route '/api/app/v1/action-runs/{actionRun}'
*/
show.get = (args: { actionRun: string | number } | [actionRun: string | number ] | string | number, options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: show.url(args, options),
    method: 'get',
})

/**
* @see \App\Http\Controllers\Api\App\ActionRunController::show
* @see app/Http/Controllers/Api/App/ActionRunController.php:19
* @route '/api/app/v1/action-runs/{actionRun}'
*/
show.head = (args: { actionRun: string | number } | [actionRun: string | number ] | string | number, options?: RouteQueryOptions): RouteDefinition<'head'> => ({
    url: show.url(args, options),
    method: 'head',
})

const actionRuns = {
    show: Object.assign(show, show),
}

export default actionRuns