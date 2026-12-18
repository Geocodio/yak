import { queryParams, type RouteQueryOptions, type RouteDefinition, applyUrlDefaults } from './../../../../../wayfinder'
/**
* @see \App\Http\Controllers\Settings\PrReviewSettingsController::updateRepository
* @see app/Http/Controllers/Settings/PrReviewSettingsController.php:52
* @route '/repos/{repository}/review-deep-settings'
*/
export const updateRepository = (args: { repository: string | number | { slug: string | number } } | [repository: string | number | { slug: string | number } ] | string | number | { slug: string | number }, options?: RouteQueryOptions): RouteDefinition<'put'> => ({
    url: updateRepository.url(args, options),
    method: 'put',
})

updateRepository.definition = {
    methods: ["put"],
    url: '/repos/{repository}/review-deep-settings',
} satisfies RouteDefinition<["put"]>

/**
* @see \App\Http\Controllers\Settings\PrReviewSettingsController::updateRepository
* @see app/Http/Controllers/Settings/PrReviewSettingsController.php:52
* @route '/repos/{repository}/review-deep-settings'
*/
updateRepository.url = (args: { repository: string | number | { slug: string | number } } | [repository: string | number | { slug: string | number } ] | string | number | { slug: string | number }, options?: RouteQueryOptions) => {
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

    return updateRepository.definition.url
            .replace('{repository}', parsedArgs.repository.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Settings\PrReviewSettingsController::updateRepository
* @see app/Http/Controllers/Settings/PrReviewSettingsController.php:52
* @route '/repos/{repository}/review-deep-settings'
*/
updateRepository.put = (args: { repository: string | number | { slug: string | number } } | [repository: string | number | { slug: string | number } ] | string | number | { slug: string | number }, options?: RouteQueryOptions): RouteDefinition<'put'> => ({
    url: updateRepository.url(args, options),
    method: 'put',
})

/**
* @see \App\Http\Controllers\Settings\PrReviewSettingsController::index
* @see app/Http/Controllers/Settings/PrReviewSettingsController.php:22
* @route '/settings/pr-review'
*/
export const index = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: index.url(options),
    method: 'get',
})

index.definition = {
    methods: ["get","head"],
    url: '/settings/pr-review',
} satisfies RouteDefinition<["get","head"]>

/**
* @see \App\Http\Controllers\Settings\PrReviewSettingsController::index
* @see app/Http/Controllers/Settings/PrReviewSettingsController.php:22
* @route '/settings/pr-review'
*/
index.url = (options?: RouteQueryOptions) => {
    return index.definition.url + queryParams(options)
}

/**
* @see \App\Http\Controllers\Settings\PrReviewSettingsController::index
* @see app/Http/Controllers/Settings/PrReviewSettingsController.php:22
* @route '/settings/pr-review'
*/
index.get = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: index.url(options),
    method: 'get',
})

/**
* @see \App\Http\Controllers\Settings\PrReviewSettingsController::index
* @see app/Http/Controllers/Settings/PrReviewSettingsController.php:22
* @route '/settings/pr-review'
*/
index.head = (options?: RouteQueryOptions): RouteDefinition<'head'> => ({
    url: index.url(options),
    method: 'head',
})

/**
* @see \App\Http\Controllers\Settings\PrReviewSettingsController::update
* @see app/Http/Controllers/Settings/PrReviewSettingsController.php:31
* @route '/settings/pr-review'
*/
export const update = (options?: RouteQueryOptions): RouteDefinition<'put'> => ({
    url: update.url(options),
    method: 'put',
})

update.definition = {
    methods: ["put"],
    url: '/settings/pr-review',
} satisfies RouteDefinition<["put"]>

/**
* @see \App\Http\Controllers\Settings\PrReviewSettingsController::update
* @see app/Http/Controllers/Settings/PrReviewSettingsController.php:31
* @route '/settings/pr-review'
*/
update.url = (options?: RouteQueryOptions) => {
    return update.definition.url + queryParams(options)
}

/**
* @see \App\Http\Controllers\Settings\PrReviewSettingsController::update
* @see app/Http/Controllers/Settings/PrReviewSettingsController.php:31
* @route '/settings/pr-review'
*/
update.put = (options?: RouteQueryOptions): RouteDefinition<'put'> => ({
    url: update.url(options),
    method: 'put',
})

/**
* @see \App\Http\Controllers\Settings\PrReviewSettingsController::reset
* @see app/Http/Controllers/Settings/PrReviewSettingsController.php:38
* @route '/settings/pr-review/reset'
*/
export const reset = (options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: reset.url(options),
    method: 'post',
})

reset.definition = {
    methods: ["post"],
    url: '/settings/pr-review/reset',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Settings\PrReviewSettingsController::reset
* @see app/Http/Controllers/Settings/PrReviewSettingsController.php:38
* @route '/settings/pr-review/reset'
*/
reset.url = (options?: RouteQueryOptions) => {
    return reset.definition.url + queryParams(options)
}

/**
* @see \App\Http\Controllers\Settings\PrReviewSettingsController::reset
* @see app/Http/Controllers/Settings/PrReviewSettingsController.php:38
* @route '/settings/pr-review/reset'
*/
reset.post = (options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: reset.url(options),
    method: 'post',
})

const PrReviewSettingsController = { updateRepository, index, update, reset }

export default PrReviewSettingsController