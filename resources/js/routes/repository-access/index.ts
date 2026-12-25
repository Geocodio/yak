import { queryParams, type RouteQueryOptions, type RouteDefinition } from './../../wayfinder'
/**
* @see \App\Http\Controllers\Repositories\RepositoryAccessCheckController::__invoke
* @see app/Http/Controllers/Repositories/RepositoryAccessCheckController.php:17
* @route '/repository-access/check'
*/
export const check = (options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: check.url(options),
    method: 'post',
})

check.definition = {
    methods: ["post"],
    url: '/repository-access/check',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Repositories\RepositoryAccessCheckController::__invoke
* @see app/Http/Controllers/Repositories/RepositoryAccessCheckController.php:17
* @route '/repository-access/check'
*/
check.url = (options?: RouteQueryOptions) => {
    return check.definition.url + queryParams(options)
}

/**
* @see \App\Http\Controllers\Repositories\RepositoryAccessCheckController::__invoke
* @see app/Http/Controllers/Repositories/RepositoryAccessCheckController.php:17
* @route '/repository-access/check'
*/
check.post = (options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: check.url(options),
    method: 'post',
})

const repositoryAccess = {
    check: Object.assign(check, check),
}

export default repositoryAccess