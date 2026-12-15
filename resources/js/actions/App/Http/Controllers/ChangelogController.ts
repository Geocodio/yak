import { queryParams, type RouteQueryOptions, type RouteDefinition } from './../../../../wayfinder'
/**
* @see \App\Http\Controllers\ChangelogController::index
* @see app/Http/Controllers/ChangelogController.php:19
* @route '/changelog'
*/
export const index = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: index.url(options),
    method: 'get',
})

index.definition = {
    methods: ["get","head"],
    url: '/changelog',
} satisfies RouteDefinition<["get","head"]>

/**
* @see \App\Http\Controllers\ChangelogController::index
* @see app/Http/Controllers/ChangelogController.php:19
* @route '/changelog'
*/
index.url = (options?: RouteQueryOptions) => {
    return index.definition.url + queryParams(options)
}

/**
* @see \App\Http\Controllers\ChangelogController::index
* @see app/Http/Controllers/ChangelogController.php:19
* @route '/changelog'
*/
index.get = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: index.url(options),
    method: 'get',
})

/**
* @see \App\Http\Controllers\ChangelogController::index
* @see app/Http/Controllers/ChangelogController.php:19
* @route '/changelog'
*/
index.head = (options?: RouteQueryOptions): RouteDefinition<'head'> => ({
    url: index.url(options),
    method: 'head',
})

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

const ChangelogController = { index, latest }

export default ChangelogController