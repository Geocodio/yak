import { queryParams, type RouteQueryOptions, type RouteDefinition } from './../../../../../wayfinder'
/**
* @see \App\Http\Controllers\Threads\SandboxWarmupController::store
* @see app/Http/Controllers/Threads/SandboxWarmupController.php:19
* @route '/sandbox-warmups'
*/
const store0c433a8d0a59912576e490c09a7245bb = (options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: store0c433a8d0a59912576e490c09a7245bb.url(options),
    method: 'post',
})

store0c433a8d0a59912576e490c09a7245bb.definition = {
    methods: ["post"],
    url: '/sandbox-warmups',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Threads\SandboxWarmupController::store
* @see app/Http/Controllers/Threads/SandboxWarmupController.php:19
* @route '/sandbox-warmups'
*/
store0c433a8d0a59912576e490c09a7245bb.url = (options?: RouteQueryOptions) => {
    return store0c433a8d0a59912576e490c09a7245bb.definition.url + queryParams(options)
}

/**
* @see \App\Http\Controllers\Threads\SandboxWarmupController::store
* @see app/Http/Controllers/Threads/SandboxWarmupController.php:19
* @route '/sandbox-warmups'
*/
store0c433a8d0a59912576e490c09a7245bb.post = (options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: store0c433a8d0a59912576e490c09a7245bb.url(options),
    method: 'post',
})

/**
* @see \App\Http\Controllers\Threads\SandboxWarmupController::store
* @see app/Http/Controllers/Threads/SandboxWarmupController.php:19
* @route '/api/app/v1/sandbox-warmups'
*/
const storebe19a3d13d9452f08f921992e51e43b4 = (options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: storebe19a3d13d9452f08f921992e51e43b4.url(options),
    method: 'post',
})

storebe19a3d13d9452f08f921992e51e43b4.definition = {
    methods: ["post"],
    url: '/api/app/v1/sandbox-warmups',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Threads\SandboxWarmupController::store
* @see app/Http/Controllers/Threads/SandboxWarmupController.php:19
* @route '/api/app/v1/sandbox-warmups'
*/
storebe19a3d13d9452f08f921992e51e43b4.url = (options?: RouteQueryOptions) => {
    return storebe19a3d13d9452f08f921992e51e43b4.definition.url + queryParams(options)
}

/**
* @see \App\Http\Controllers\Threads\SandboxWarmupController::store
* @see app/Http/Controllers/Threads/SandboxWarmupController.php:19
* @route '/api/app/v1/sandbox-warmups'
*/
storebe19a3d13d9452f08f921992e51e43b4.post = (options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: storebe19a3d13d9452f08f921992e51e43b4.url(options),
    method: 'post',
})

/**
* Multiple routes resolve to \App\Http\Controllers\Threads\SandboxWarmupController::store, so this export is a
* dictionary keyed by URI rather than a callable. Call a specific route with `store['<uri>'](...)`,
* or import the route by name from your generated `routes/` directory.
*/
export const store = {
    '/sandbox-warmups': store0c433a8d0a59912576e490c09a7245bb,
    '/api/app/v1/sandbox-warmups': storebe19a3d13d9452f08f921992e51e43b4,
}

/**
* @see \App\Http\Controllers\Threads\SandboxWarmupController::release
* @see app/Http/Controllers/Threads/SandboxWarmupController.php:30
* @route '/sandbox-warmups/release'
*/
const release887d55ba30f1b8112a74162bcb00b8db = (options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: release887d55ba30f1b8112a74162bcb00b8db.url(options),
    method: 'post',
})

release887d55ba30f1b8112a74162bcb00b8db.definition = {
    methods: ["post"],
    url: '/sandbox-warmups/release',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Threads\SandboxWarmupController::release
* @see app/Http/Controllers/Threads/SandboxWarmupController.php:30
* @route '/sandbox-warmups/release'
*/
release887d55ba30f1b8112a74162bcb00b8db.url = (options?: RouteQueryOptions) => {
    return release887d55ba30f1b8112a74162bcb00b8db.definition.url + queryParams(options)
}

/**
* @see \App\Http\Controllers\Threads\SandboxWarmupController::release
* @see app/Http/Controllers/Threads/SandboxWarmupController.php:30
* @route '/sandbox-warmups/release'
*/
release887d55ba30f1b8112a74162bcb00b8db.post = (options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: release887d55ba30f1b8112a74162bcb00b8db.url(options),
    method: 'post',
})

/**
* @see \App\Http\Controllers\Threads\SandboxWarmupController::release
* @see app/Http/Controllers/Threads/SandboxWarmupController.php:30
* @route '/api/app/v1/sandbox-warmups/release'
*/
const release5d0cd4668a1378bf10aa4b02a349ecda = (options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: release5d0cd4668a1378bf10aa4b02a349ecda.url(options),
    method: 'post',
})

release5d0cd4668a1378bf10aa4b02a349ecda.definition = {
    methods: ["post"],
    url: '/api/app/v1/sandbox-warmups/release',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Threads\SandboxWarmupController::release
* @see app/Http/Controllers/Threads/SandboxWarmupController.php:30
* @route '/api/app/v1/sandbox-warmups/release'
*/
release5d0cd4668a1378bf10aa4b02a349ecda.url = (options?: RouteQueryOptions) => {
    return release5d0cd4668a1378bf10aa4b02a349ecda.definition.url + queryParams(options)
}

/**
* @see \App\Http\Controllers\Threads\SandboxWarmupController::release
* @see app/Http/Controllers/Threads/SandboxWarmupController.php:30
* @route '/api/app/v1/sandbox-warmups/release'
*/
release5d0cd4668a1378bf10aa4b02a349ecda.post = (options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: release5d0cd4668a1378bf10aa4b02a349ecda.url(options),
    method: 'post',
})

/**
* Multiple routes resolve to \App\Http\Controllers\Threads\SandboxWarmupController::release, so this export is a
* dictionary keyed by URI rather than a callable. Call a specific route with `release['<uri>'](...)`,
* or import the route by name from your generated `routes/` directory.
*/
export const release = {
    '/sandbox-warmups/release': release887d55ba30f1b8112a74162bcb00b8db,
    '/api/app/v1/sandbox-warmups/release': release5d0cd4668a1378bf10aa4b02a349ecda,
}

const SandboxWarmupController = { store, release }

export default SandboxWarmupController