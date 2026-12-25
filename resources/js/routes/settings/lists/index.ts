import { queryParams, type RouteQueryOptions, type RouteDefinition, applyUrlDefaults } from './../../../wayfinder'
/**
* @see \App\Http\Controllers\Settings\ListArrangementController::__invoke
* @see app/Http/Controllers/Settings/ListArrangementController.php:15
* @route '/settings/lists/{list}'
*/
export const update = (args: { list: string | number } | [list: string | number ] | string | number, options?: RouteQueryOptions): RouteDefinition<'patch'> => ({
    url: update.url(args, options),
    method: 'patch',
})

update.definition = {
    methods: ["patch"],
    url: '/settings/lists/{list}',
} satisfies RouteDefinition<["patch"]>

/**
* @see \App\Http\Controllers\Settings\ListArrangementController::__invoke
* @see app/Http/Controllers/Settings/ListArrangementController.php:15
* @route '/settings/lists/{list}'
*/
update.url = (args: { list: string | number } | [list: string | number ] | string | number, options?: RouteQueryOptions) => {
    if (typeof args === 'string' || typeof args === 'number') {
        args = { list: args }
    }

    if (Array.isArray(args)) {
        args = {
            list: args[0],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        list: args.list,
    }

    return update.definition.url
            .replace('{list}', parsedArgs.list.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Settings\ListArrangementController::__invoke
* @see app/Http/Controllers/Settings/ListArrangementController.php:15
* @route '/settings/lists/{list}'
*/
update.patch = (args: { list: string | number } | [list: string | number ] | string | number, options?: RouteQueryOptions): RouteDefinition<'patch'> => ({
    url: update.url(args, options),
    method: 'patch',
})

const lists = {
    update: Object.assign(update, update),
}

export default lists