import { queryParams, type RouteQueryOptions, type RouteDefinition } from './../../../wayfinder'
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

const prReview = {
    update: Object.assign(update, update),
    reset: Object.assign(reset, reset),
}

export default prReview