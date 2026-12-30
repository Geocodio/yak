import { queryParams, type RouteQueryOptions, type RouteDefinition, applyUrlDefaults } from './../../../../../wayfinder'
/**
* @see \App\Http\Controllers\Threads\LinearTicketController::index
* @see app/Http/Controllers/Threads/LinearTicketController.php:20
* @route '/threads/new/linear-tickets'
*/
export const index = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: index.url(options),
    method: 'get',
})

index.definition = {
    methods: ["get","head"],
    url: '/threads/new/linear-tickets',
} satisfies RouteDefinition<["get","head"]>

/**
* @see \App\Http\Controllers\Threads\LinearTicketController::index
* @see app/Http/Controllers/Threads/LinearTicketController.php:20
* @route '/threads/new/linear-tickets'
*/
index.url = (options?: RouteQueryOptions) => {
    return index.definition.url + queryParams(options)
}

/**
* @see \App\Http\Controllers\Threads\LinearTicketController::index
* @see app/Http/Controllers/Threads/LinearTicketController.php:20
* @route '/threads/new/linear-tickets'
*/
index.get = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: index.url(options),
    method: 'get',
})

/**
* @see \App\Http\Controllers\Threads\LinearTicketController::index
* @see app/Http/Controllers/Threads/LinearTicketController.php:20
* @route '/threads/new/linear-tickets'
*/
index.head = (options?: RouteQueryOptions): RouteDefinition<'head'> => ({
    url: index.url(options),
    method: 'head',
})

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

/**
* @see \App\Http\Controllers\Threads\LinearTicketController::people
* @see app/Http/Controllers/Threads/LinearTicketController.php:49
* @route '/threads/new/linear-people'
*/
export const people = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: people.url(options),
    method: 'get',
})

people.definition = {
    methods: ["get","head"],
    url: '/threads/new/linear-people',
} satisfies RouteDefinition<["get","head"]>

/**
* @see \App\Http\Controllers\Threads\LinearTicketController::people
* @see app/Http/Controllers/Threads/LinearTicketController.php:49
* @route '/threads/new/linear-people'
*/
people.url = (options?: RouteQueryOptions) => {
    return people.definition.url + queryParams(options)
}

/**
* @see \App\Http\Controllers\Threads\LinearTicketController::people
* @see app/Http/Controllers/Threads/LinearTicketController.php:49
* @route '/threads/new/linear-people'
*/
people.get = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: people.url(options),
    method: 'get',
})

/**
* @see \App\Http\Controllers\Threads\LinearTicketController::people
* @see app/Http/Controllers/Threads/LinearTicketController.php:49
* @route '/threads/new/linear-people'
*/
people.head = (options?: RouteQueryOptions): RouteDefinition<'head'> => ({
    url: people.url(options),
    method: 'head',
})

/**
* @see \App\Http\Controllers\Threads\LinearTicketController::pickPerson
* @see app/Http/Controllers/Threads/LinearTicketController.php:57
* @route '/threads/new/linear-people'
*/
export const pickPerson = (options?: RouteQueryOptions): RouteDefinition<'put'> => ({
    url: pickPerson.url(options),
    method: 'put',
})

pickPerson.definition = {
    methods: ["put"],
    url: '/threads/new/linear-people',
} satisfies RouteDefinition<["put"]>

/**
* @see \App\Http\Controllers\Threads\LinearTicketController::pickPerson
* @see app/Http/Controllers/Threads/LinearTicketController.php:57
* @route '/threads/new/linear-people'
*/
pickPerson.url = (options?: RouteQueryOptions) => {
    return pickPerson.definition.url + queryParams(options)
}

/**
* @see \App\Http\Controllers\Threads\LinearTicketController::pickPerson
* @see app/Http/Controllers/Threads/LinearTicketController.php:57
* @route '/threads/new/linear-people'
*/
pickPerson.put = (options?: RouteQueryOptions): RouteDefinition<'put'> => ({
    url: pickPerson.url(options),
    method: 'put',
})

const LinearTicketController = { index, show, image, people, pickPerson }

export default LinearTicketController