import { queryParams, type RouteQueryOptions, type RouteDefinition } from './../../wayfinder'
/**
* @see \App\Http\Controllers\Threads\SandboxWarmupController::store
* @see app/Http/Controllers/Threads/SandboxWarmupController.php:19
* @route '/sandbox-warmups'
*/
export const store = (options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: store.url(options),
    method: 'post',
})

store.definition = {
    methods: ["post"],
    url: '/sandbox-warmups',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Threads\SandboxWarmupController::store
* @see app/Http/Controllers/Threads/SandboxWarmupController.php:19
* @route '/sandbox-warmups'
*/
store.url = (options?: RouteQueryOptions) => {
    return store.definition.url + queryParams(options)
}

/**
* @see \App\Http\Controllers\Threads\SandboxWarmupController::store
* @see app/Http/Controllers/Threads/SandboxWarmupController.php:19
* @route '/sandbox-warmups'
*/
store.post = (options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: store.url(options),
    method: 'post',
})

/**
* @see \App\Http\Controllers\Threads\SandboxWarmupController::release
* @see app/Http/Controllers/Threads/SandboxWarmupController.php:30
* @route '/sandbox-warmups/release'
*/
export const release = (options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: release.url(options),
    method: 'post',
})

release.definition = {
    methods: ["post"],
    url: '/sandbox-warmups/release',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Threads\SandboxWarmupController::release
* @see app/Http/Controllers/Threads/SandboxWarmupController.php:30
* @route '/sandbox-warmups/release'
*/
release.url = (options?: RouteQueryOptions) => {
    return release.definition.url + queryParams(options)
}

/**
* @see \App\Http\Controllers\Threads\SandboxWarmupController::release
* @see app/Http/Controllers/Threads/SandboxWarmupController.php:30
* @route '/sandbox-warmups/release'
*/
release.post = (options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: release.url(options),
    method: 'post',
})

const sandboxWarmups = {
    store: Object.assign(store, store),
    release: Object.assign(release, release),
}

export default sandboxWarmups