import { queryParams, type RouteQueryOptions, type RouteDefinition } from './../../../wayfinder'
/**
* @see \App\Http\Controllers\Threads\LinearTicketController::pick
* @see app/Http/Controllers/Threads/LinearTicketController.php:37
* @route '/threads/new/linear-people'
*/
export const pick = (options?: RouteQueryOptions): RouteDefinition<'put'> => ({
    url: pick.url(options),
    method: 'put',
})

pick.definition = {
    methods: ["put"],
    url: '/threads/new/linear-people',
} satisfies RouteDefinition<["put"]>

/**
* @see \App\Http\Controllers\Threads\LinearTicketController::pick
* @see app/Http/Controllers/Threads/LinearTicketController.php:37
* @route '/threads/new/linear-people'
*/
pick.url = (options?: RouteQueryOptions) => {
    return pick.definition.url + queryParams(options)
}

/**
* @see \App\Http\Controllers\Threads\LinearTicketController::pick
* @see app/Http/Controllers/Threads/LinearTicketController.php:37
* @route '/threads/new/linear-people'
*/
pick.put = (options?: RouteQueryOptions): RouteDefinition<'put'> => ({
    url: pick.url(options),
    method: 'put',
})

const linearPeople = {
    pick: Object.assign(pick, pick),
}

export default linearPeople