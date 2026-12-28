import { queryParams, type RouteQueryOptions, type RouteDefinition, applyUrlDefaults } from './../../../wayfinder'
/**
* @see \App\Http\Controllers\Threads\LinearTicketController::show
* @see app/Http/Controllers/Threads/LinearTicketController.php:25
* @route '/threads/new/linear-tickets/{identifier}'
*/
export const show = (args: { identifier: string | number } | [identifier: string | number ] | string | number, options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: show.url(args, options),
    method: 'get',
})

show.definition = {
    methods: ["get","head"],
    url: '/threads/new/linear-tickets/{identifier}',
} satisfies RouteDefinition<["get","head"]>

/**
* @see \App\Http\Controllers\Threads\LinearTicketController::show
* @see app/Http/Controllers/Threads/LinearTicketController.php:25
* @route '/threads/new/linear-tickets/{identifier}'
*/
show.url = (args: { identifier: string | number } | [identifier: string | number ] | string | number, options?: RouteQueryOptions) => {
    if (typeof args === 'string' || typeof args === 'number') {
        args = { identifier: args }
    }

    if (Array.isArray(args)) {
        args = {
            identifier: args[0],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        identifier: args.identifier,
    }

    return show.definition.url
            .replace('{identifier}', parsedArgs.identifier.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Threads\LinearTicketController::show
* @see app/Http/Controllers/Threads/LinearTicketController.php:25
* @route '/threads/new/linear-tickets/{identifier}'
*/
show.get = (args: { identifier: string | number } | [identifier: string | number ] | string | number, options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: show.url(args, options),
    method: 'get',
})

/**
* @see \App\Http\Controllers\Threads\LinearTicketController::show
* @see app/Http/Controllers/Threads/LinearTicketController.php:25
* @route '/threads/new/linear-tickets/{identifier}'
*/
show.head = (args: { identifier: string | number } | [identifier: string | number ] | string | number, options?: RouteQueryOptions): RouteDefinition<'head'> => ({
    url: show.url(args, options),
    method: 'head',
})

/**
* @see \App\Http\Controllers\Threads\LinearTicketController::image
* @see app/Http/Controllers/Threads/LinearTicketController.php:33
* @route '/threads/new/linear-tickets/{identifier}/images/{name}'
*/
export const image = (args: { identifier: string | number, name: string | number } | [identifier: string | number, name: string | number ], options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: image.url(args, options),
    method: 'get',
})

image.definition = {
    methods: ["get","head"],
    url: '/threads/new/linear-tickets/{identifier}/images/{name}',
} satisfies RouteDefinition<["get","head"]>

/**
* @see \App\Http\Controllers\Threads\LinearTicketController::image
* @see app/Http/Controllers/Threads/LinearTicketController.php:33
* @route '/threads/new/linear-tickets/{identifier}/images/{name}'
*/
image.url = (args: { identifier: string | number, name: string | number } | [identifier: string | number, name: string | number ], options?: RouteQueryOptions) => {
    if (Array.isArray(args)) {
        args = {
            identifier: args[0],
            name: args[1],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        identifier: args.identifier,
        name: args.name,
    }

    return image.definition.url
            .replace('{identifier}', parsedArgs.identifier.toString())
            .replace('{name}', parsedArgs.name.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Threads\LinearTicketController::image
* @see app/Http/Controllers/Threads/LinearTicketController.php:33
* @route '/threads/new/linear-tickets/{identifier}/images/{name}'
*/
image.get = (args: { identifier: string | number, name: string | number } | [identifier: string | number, name: string | number ], options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: image.url(args, options),
    method: 'get',
})

/**
* @see \App\Http\Controllers\Threads\LinearTicketController::image
* @see app/Http/Controllers/Threads/LinearTicketController.php:33
* @route '/threads/new/linear-tickets/{identifier}/images/{name}'
*/
image.head = (args: { identifier: string | number, name: string | number } | [identifier: string | number, name: string | number ], options?: RouteQueryOptions): RouteDefinition<'head'> => ({
    url: image.url(args, options),
    method: 'head',
})

const linearTickets = {
    show: Object.assign(show, show),
    image: Object.assign(image, image),
}

export default linearTickets