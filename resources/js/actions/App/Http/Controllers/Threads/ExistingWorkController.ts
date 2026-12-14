import { queryParams, type RouteQueryOptions, type RouteDefinition } from './../../../../../wayfinder'
/**
* @see \App\Http\Controllers\Threads\ExistingWorkController::index
* @see app/Http/Controllers/Threads/ExistingWorkController.php:22
* @route '/threads/new/existing-work'
*/
const indexbdb6c06fe0da1d8753a2bb2eeabe707b = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: indexbdb6c06fe0da1d8753a2bb2eeabe707b.url(options),
    method: 'get',
})

indexbdb6c06fe0da1d8753a2bb2eeabe707b.definition = {
    methods: ["get","head"],
    url: '/threads/new/existing-work',
} satisfies RouteDefinition<["get","head"]>

/**
* @see \App\Http\Controllers\Threads\ExistingWorkController::index
* @see app/Http/Controllers/Threads/ExistingWorkController.php:22
* @route '/threads/new/existing-work'
*/
indexbdb6c06fe0da1d8753a2bb2eeabe707b.url = (options?: RouteQueryOptions) => {
    return indexbdb6c06fe0da1d8753a2bb2eeabe707b.definition.url + queryParams(options)
}

/**
* @see \App\Http\Controllers\Threads\ExistingWorkController::index
* @see app/Http/Controllers/Threads/ExistingWorkController.php:22
* @route '/threads/new/existing-work'
*/
indexbdb6c06fe0da1d8753a2bb2eeabe707b.get = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: indexbdb6c06fe0da1d8753a2bb2eeabe707b.url(options),
    method: 'get',
})

/**
* @see \App\Http\Controllers\Threads\ExistingWorkController::index
* @see app/Http/Controllers/Threads/ExistingWorkController.php:22
* @route '/threads/new/existing-work'
*/
indexbdb6c06fe0da1d8753a2bb2eeabe707b.head = (options?: RouteQueryOptions): RouteDefinition<'head'> => ({
    url: indexbdb6c06fe0da1d8753a2bb2eeabe707b.url(options),
    method: 'head',
})

/**
* @see \App\Http\Controllers\Threads\ExistingWorkController::index
* @see app/Http/Controllers/Threads/ExistingWorkController.php:22
* @route '/api/app/v1/threads/new/existing-work'
*/
const indexf550dde130fd5d58caaab3273ec30b0b = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: indexf550dde130fd5d58caaab3273ec30b0b.url(options),
    method: 'get',
})

indexf550dde130fd5d58caaab3273ec30b0b.definition = {
    methods: ["get","head"],
    url: '/api/app/v1/threads/new/existing-work',
} satisfies RouteDefinition<["get","head"]>

/**
* @see \App\Http\Controllers\Threads\ExistingWorkController::index
* @see app/Http/Controllers/Threads/ExistingWorkController.php:22
* @route '/api/app/v1/threads/new/existing-work'
*/
indexf550dde130fd5d58caaab3273ec30b0b.url = (options?: RouteQueryOptions) => {
    return indexf550dde130fd5d58caaab3273ec30b0b.definition.url + queryParams(options)
}

/**
* @see \App\Http\Controllers\Threads\ExistingWorkController::index
* @see app/Http/Controllers/Threads/ExistingWorkController.php:22
* @route '/api/app/v1/threads/new/existing-work'
*/
indexf550dde130fd5d58caaab3273ec30b0b.get = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: indexf550dde130fd5d58caaab3273ec30b0b.url(options),
    method: 'get',
})

/**
* @see \App\Http\Controllers\Threads\ExistingWorkController::index
* @see app/Http/Controllers/Threads/ExistingWorkController.php:22
* @route '/api/app/v1/threads/new/existing-work'
*/
indexf550dde130fd5d58caaab3273ec30b0b.head = (options?: RouteQueryOptions): RouteDefinition<'head'> => ({
    url: indexf550dde130fd5d58caaab3273ec30b0b.url(options),
    method: 'head',
})

/**
* Multiple routes resolve to \App\Http\Controllers\Threads\ExistingWorkController::index, so this export is a
* dictionary keyed by URI rather than a callable. Call a specific route with `index['<uri>'](...)`,
* or import the route by name from your generated `routes/` directory.
*/
export const index = {
    '/threads/new/existing-work': indexbdb6c06fe0da1d8753a2bb2eeabe707b,
    '/api/app/v1/threads/new/existing-work': indexf550dde130fd5d58caaab3273ec30b0b,
}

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