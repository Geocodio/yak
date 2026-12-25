import { queryParams, type RouteQueryOptions, type RouteDefinition } from './../../../../../wayfinder'
/**
* @see \App\Http\Controllers\Repositories\GitHubAccountsCheckController::__invoke
* @see app/Http/Controllers/Repositories/GitHubAccountsCheckController.php:16
* @route '/repos/github-accounts/check'
*/
const GitHubAccountsCheckController = (options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: GitHubAccountsCheckController.url(options),
    method: 'post',
})

GitHubAccountsCheckController.definition = {
    methods: ["post"],
    url: '/repos/github-accounts/check',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Repositories\GitHubAccountsCheckController::__invoke
* @see app/Http/Controllers/Repositories/GitHubAccountsCheckController.php:16
* @route '/repos/github-accounts/check'
*/
GitHubAccountsCheckController.url = (options?: RouteQueryOptions) => {
    return GitHubAccountsCheckController.definition.url + queryParams(options)
}

/**
* @see \App\Http\Controllers\Repositories\GitHubAccountsCheckController::__invoke
* @see app/Http/Controllers/Repositories/GitHubAccountsCheckController.php:16
* @route '/repos/github-accounts/check'
*/
GitHubAccountsCheckController.post = (options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: GitHubAccountsCheckController.url(options),
    method: 'post',
})

export default GitHubAccountsCheckController