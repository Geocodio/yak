import { queryParams, type RouteQueryOptions, type RouteDefinition, applyUrlDefaults } from './../../../../../wayfinder'
/**
* @see \App\Http\Controllers\Repositories\RepositoryAutomationBudgetController::__invoke
* @see app/Http/Controllers/Repositories/RepositoryAutomationBudgetController.php:15
* @route '/repos/{repository}/automation-budget'
*/
const RepositoryAutomationBudgetController = (args: { repository: string | number | { slug: string | number } } | [repository: string | number | { slug: string | number } ] | string | number | { slug: string | number }, options?: RouteQueryOptions): RouteDefinition<'put'> => ({
    url: RepositoryAutomationBudgetController.url(args, options),
    method: 'put',
})

RepositoryAutomationBudgetController.definition = {
    methods: ["put"],
    url: '/repos/{repository}/automation-budget',
} satisfies RouteDefinition<["put"]>

/**
* @see \App\Http\Controllers\Repositories\RepositoryAutomationBudgetController::__invoke
* @see app/Http/Controllers/Repositories/RepositoryAutomationBudgetController.php:15
* @route '/repos/{repository}/automation-budget'
*/
RepositoryAutomationBudgetController.url = (args: { repository: string | number | { slug: string | number } } | [repository: string | number | { slug: string | number } ] | string | number | { slug: string | number }, options?: RouteQueryOptions) => {
    if (typeof args === 'string' || typeof args === 'number') {
        args = { repository: args }
    }

    if (typeof args === 'object' && !Array.isArray(args) && 'slug' in args) {
        args = { repository: args.slug }
    }

    if (Array.isArray(args)) {
        args = {
            repository: args[0],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        repository: typeof args.repository === 'object'
        ? args.repository.slug
        : args.repository,
    }

    return RepositoryAutomationBudgetController.definition.url
            .replace('{repository}', parsedArgs.repository.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Repositories\RepositoryAutomationBudgetController::__invoke
* @see app/Http/Controllers/Repositories/RepositoryAutomationBudgetController.php:15
* @route '/repos/{repository}/automation-budget'
*/
RepositoryAutomationBudgetController.put = (args: { repository: string | number | { slug: string | number } } | [repository: string | number | { slug: string | number } ] | string | number | { slug: string | number }, options?: RouteQueryOptions): RouteDefinition<'put'> => ({
    url: RepositoryAutomationBudgetController.url(args, options),
    method: 'put',
})

export default RepositoryAutomationBudgetController