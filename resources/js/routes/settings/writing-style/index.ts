import { queryParams, type RouteQueryOptions, type RouteDefinition } from './../../../wayfinder'
/**
* @see \App\Http\Controllers\Settings\WritingStyleController::update
* @see app/Http/Controllers/Settings/WritingStyleController.php:15
* @route '/settings/writing-style'
*/
export const update = (options?: RouteQueryOptions): RouteDefinition<'put'> => ({
    url: update.url(options),
    method: 'put',
})

update.definition = {
    methods: ["put"],
    url: '/settings/writing-style',
} satisfies RouteDefinition<["put"]>

/**
* @see \App\Http\Controllers\Settings\WritingStyleController::update
* @see app/Http/Controllers/Settings/WritingStyleController.php:15
* @route '/settings/writing-style'
*/
update.url = (options?: RouteQueryOptions) => {
    return update.definition.url + queryParams(options)
}

/**
* @see \App\Http\Controllers\Settings\WritingStyleController::update
* @see app/Http/Controllers/Settings/WritingStyleController.php:15
* @route '/settings/writing-style'
*/
update.put = (options?: RouteQueryOptions): RouteDefinition<'put'> => ({
    url: update.url(options),
    method: 'put',
})

const writingStyle = {
    update: Object.assign(update, update),
}

export default writingStyle