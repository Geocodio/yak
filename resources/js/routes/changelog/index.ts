import { queryParams, type RouteQueryOptions, type RouteDefinition } from './../../wayfinder'
/**
* @see \App\Http\Controllers\ChangelogController::latest
* @see app/Http/Controllers/ChangelogController.php:43
* @route '/changelog/latest'
*/
export const latest = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: latest.url(options),
    method: 'get',
})

latest.definition = {
    methods: ["get","head"],
    url: '/changelog/latest',
} satisfies RouteDefinition<["get","head"]>

/**
* @see \App\Http\Controllers\ChangelogController::latest
* @see app/Http/Controllers/ChangelogController.php:43
* @route '/changelog/latest'
*/
latest.url = (options?: RouteQueryOptions) => {
    return latest.definition.url + queryParams(options)
}

/**
* @see \App\Http\Controllers\ChangelogController::latest
* @see app/Http/Controllers/ChangelogController.php:43
* @route '/changelog/latest'
*/
latest.get = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: latest.url(options),
    method: 'get',
})

/**
* @see \App\Http\Controllers\ChangelogController::latest
* @see app/Http/Controllers/ChangelogController.php:43
* @route '/changelog/latest'
*/
latest.head = (options?: RouteQueryOptions): RouteDefinition<'head'> => ({
    url: latest.url(options),
    method: 'head',
})

const changelog = {
    latest: Object.assign(latest, latest),
}

export default changelog