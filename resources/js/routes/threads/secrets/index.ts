import { queryParams, type RouteQueryOptions, type RouteDefinition, applyUrlDefaults } from './../../../wayfinder'
/**
* @see \App\Http\Controllers\Threads\ThreadSecretController::destroy
* @see app/Http/Controllers/Threads/ThreadSecretController.php:103
* @route '/threads/{thread}/secrets/{secret}'
*/
export const destroy = (args: { thread: string | { public_id: string }, secret: number | { id: number } } | [thread: string | { public_id: string }, secret: number | { id: number } ], options?: RouteQueryOptions): RouteDefinition<'delete'> => ({
    url: destroy.url(args, options),
    method: 'delete',
})

destroy.definition = {
    methods: ["delete"],
    url: '/threads/{thread}/secrets/{secret}',
} satisfies RouteDefinition<["delete"]>

/**
* @see \App\Http\Controllers\Threads\ThreadSecretController::destroy
* @see app/Http/Controllers/Threads/ThreadSecretController.php:103
* @route '/threads/{thread}/secrets/{secret}'
*/
destroy.url = (args: { thread: string | { public_id: string }, secret: number | { id: number } } | [thread: string | { public_id: string }, secret: number | { id: number } ], options?: RouteQueryOptions) => {
    if (Array.isArray(args)) {
        args = {
            thread: args[0],
            secret: args[1],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        thread: typeof args.thread === 'object'
        ? args.thread.public_id
        : args.thread,
        secret: typeof args.secret === 'object'
        ? args.secret.id
        : args.secret,
    }

    return destroy.definition.url
            .replace('{thread}', parsedArgs.thread.toString())
            .replace('{secret}', parsedArgs.secret.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Threads\ThreadSecretController::destroy
* @see app/Http/Controllers/Threads/ThreadSecretController.php:103
* @route '/threads/{thread}/secrets/{secret}'
*/
destroy.delete = (args: { thread: string | { public_id: string }, secret: number | { id: number } } | [thread: string | { public_id: string }, secret: number | { id: number } ], options?: RouteQueryOptions): RouteDefinition<'delete'> => ({
    url: destroy.url(args, options),
    method: 'delete',
})

const secrets = {
    destroy: Object.assign(destroy, destroy),
}

export default secrets