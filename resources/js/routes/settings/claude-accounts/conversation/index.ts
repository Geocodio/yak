import { queryParams, type RouteQueryOptions, type RouteDefinition } from './../../../../wayfinder'
/**
* @see \App\Http\Controllers\Settings\AskAccountController::update
* @see app/Http/Controllers/Settings/AskAccountController.php:14
* @route '/settings/claude-accounts/conversation'
*/
export const update = (options?: RouteQueryOptions): RouteDefinition<'put'> => ({
    url: update.url(options),
    method: 'put',
})

update.definition = {
    methods: ["put"],
    url: '/settings/claude-accounts/conversation',
} satisfies RouteDefinition<["put"]>

/**
* @see \App\Http\Controllers\Settings\AskAccountController::update
* @see app/Http/Controllers/Settings/AskAccountController.php:14
* @route '/settings/claude-accounts/conversation'
*/
update.url = (options?: RouteQueryOptions) => {
    return update.definition.url + queryParams(options)
}

/**
* @see \App\Http\Controllers\Settings\AskAccountController::update
* @see app/Http/Controllers/Settings/AskAccountController.php:14
* @route '/settings/claude-accounts/conversation'
*/
update.put = (options?: RouteQueryOptions): RouteDefinition<'put'> => ({
    url: update.url(options),
    method: 'put',
})

const conversation = {
    update: Object.assign(update, update),
}

export default conversation