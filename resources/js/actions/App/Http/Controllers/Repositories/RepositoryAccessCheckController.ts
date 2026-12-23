import { queryParams, type RouteQueryOptions, type RouteDefinition } from './../../../../../wayfinder'
/**
* @see \App\Http\Controllers\Repositories\RepositoryAccessCheckController::__invoke
* @see app/Http/Controllers/Repositories/RepositoryAccessCheckController.php:17
* @route '/repository-access/check'
*/
const RepositoryAccessCheckController = (options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: RepositoryAccessCheckController.url(options),
    method: 'post',
})

RepositoryAccessCheckController.definition = {
    methods: ["post"],
    url: '/repository-access/check',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Repositories\RepositoryAccessCheckController::__invoke
* @see app/Http/Controllers/Repositories/RepositoryAccessCheckController.php:17
* @route '/repository-access/check'
*/
RepositoryAccessCheckController.url = (options?: RouteQueryOptions) => {
    return RepositoryAccessCheckController.definition.url + queryParams(options)
}

/**
* @see \App\Http\Controllers\Repositories\RepositoryAccessCheckController::__invoke
* @see app/Http/Controllers/Repositories/RepositoryAccessCheckController.php:17
* @route '/repository-access/check'
*/
RepositoryAccessCheckController.post = (options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: RepositoryAccessCheckController.url(options),
    method: 'post',
})

export default RepositoryAccessCheckController