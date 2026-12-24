import { queryParams, type RouteQueryOptions, type RouteDefinition } from './../../../wayfinder'
/**
* @see \App\Http\Controllers\Repositories\GitHubAccountsCheckController::__invoke
* @see app/Http/Controllers/Repositories/GitHubAccountsCheckController.php:16
* @route '/repos/github-accounts/check'
*/
export const check = (options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: check.url(options),
    method: 'post',
})

check.definition = {
    methods: ["post"],
    url: '/repos/github-accounts/check',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Repositories\GitHubAccountsCheckController::__invoke
* @see app/Http/Controllers/Repositories/GitHubAccountsCheckController.php:16
* @route '/repos/github-accounts/check'
*/
check.url = (options?: RouteQueryOptions) => {
    return check.definition.url + queryParams(options)
}

/**
* @see \App\Http\Controllers\Repositories\GitHubAccountsCheckController::__invoke
* @see app/Http/Controllers/Repositories/GitHubAccountsCheckController.php:16
* @route '/repos/github-accounts/check'
*/
check.post = (options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: check.url(options),
    method: 'post',
})

const githubAccounts = {
    check: Object.assign(check, check),
}

export default githubAccounts