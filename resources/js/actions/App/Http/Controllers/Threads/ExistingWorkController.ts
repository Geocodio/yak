import { queryParams, type RouteQueryOptions, type RouteDefinition } from './../../../../../wayfinder'
/**
* @see \App\Http\Controllers\Threads\ExistingWorkController::index
* @see app/Http/Controllers/Threads/ExistingWorkController.php:22
* @route '/threads/new/existing-work'
*/
export const index = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: index.url(options),
    method: 'get',
})

index.definition = {
    methods: ["get","head"],
    url: '/threads/new/existing-work',
} satisfies RouteDefinition<["get","head"]>

/**
* @see \App\Http\Controllers\Threads\ExistingWorkController::index
* @see app/Http/Controllers/Threads/ExistingWorkController.php:22
* @route '/threads/new/existing-work'
*/
index.url = (options?: RouteQueryOptions) => {
    return index.definition.url + queryParams(options)
}

/**
* @see \App\Http\Controllers\Threads\ExistingWorkController::index
* @see app/Http/Controllers/Threads/ExistingWorkController.php:22
* @route '/threads/new/existing-work'
*/
index.get = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: index.url(options),
    method: 'get',
})

/**
* @see \App\Http\Controllers\Threads\ExistingWorkController::index
* @see app/Http/Controllers/Threads/ExistingWorkController.php:22
* @route '/threads/new/existing-work'
*/
index.head = (options?: RouteQueryOptions): RouteDefinition<'head'> => ({
    url: index.url(options),
    method: 'head',
})

/**
* @see \App\Http\Controllers\Threads\ExistingWorkController::mine
* @see app/Http/Controllers/Threads/ExistingWorkController.php:38
* @route '/threads/new/my-pull-requests'
*/
export const mine = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: mine.url(options),
    method: 'get',
})

mine.definition = {
    methods: ["get","head"],
    url: '/threads/new/my-pull-requests',
} satisfies RouteDefinition<["get","head"]>

/**
* @see \App\Http\Controllers\Threads\ExistingWorkController::mine
* @see app/Http/Controllers/Threads/ExistingWorkController.php:38
* @route '/threads/new/my-pull-requests'
*/
mine.url = (options?: RouteQueryOptions) => {
    return mine.definition.url + queryParams(options)
}

/**
* @see \App\Http\Controllers\Threads\ExistingWorkController::mine
* @see app/Http/Controllers/Threads/ExistingWorkController.php:38
* @route '/threads/new/my-pull-requests'
*/
mine.get = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: mine.url(options),
    method: 'get',
})

/**
* @see \App\Http\Controllers\Threads\ExistingWorkController::mine
* @see app/Http/Controllers/Threads/ExistingWorkController.php:38
* @route '/threads/new/my-pull-requests'
*/
mine.head = (options?: RouteQueryOptions): RouteDefinition<'head'> => ({
    url: mine.url(options),
    method: 'head',
})

const ExistingWorkController = { index, mine }

export default ExistingWorkController