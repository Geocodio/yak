import { queryParams, type RouteQueryOptions, type RouteDefinition, applyUrlDefaults } from './../../../../../wayfinder'
/**
* @see \App\Http\Controllers\Settings\ListArrangementController::__invoke
* @see app/Http/Controllers/Settings/ListArrangementController.php:16
* @route '/settings/lists/{list}'
*/
const ListArrangementController = (args: { list: string | number } | [list: string | number ] | string | number, options?: RouteQueryOptions): RouteDefinition<'patch'> => ({
    url: ListArrangementController.url(args, options),
    method: 'patch',
})

ListArrangementController.definition = {
    methods: ["patch"],
    url: '/settings/lists/{list}',
} satisfies RouteDefinition<["patch"]>

/**
* @see \App\Http\Controllers\Settings\ListArrangementController::__invoke
* @see app/Http/Controllers/Settings/ListArrangementController.php:16
* @route '/settings/lists/{list}'
*/
ListArrangementController.url = (args: { list: string | number } | [list: string | number ] | string | number, options?: RouteQueryOptions) => {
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

    return ListArrangementController.definition.url
            .replace('{list}', parsedArgs.list.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Settings\ListArrangementController::__invoke
* @see app/Http/Controllers/Settings/ListArrangementController.php:16
* @route '/settings/lists/{list}'
*/
ListArrangementController.patch = (args: { list: string | number } | [list: string | number ] | string | number, options?: RouteQueryOptions): RouteDefinition<'patch'> => ({
    url: ListArrangementController.url(args, options),
    method: 'patch',
})

export default ListArrangementController