import { queryParams, type RouteQueryOptions, type RouteDefinition, applyUrlDefaults } from './../../../wayfinder'
/**
* @see \App\Http\Controllers\Threads\ThreadAllowanceController::destroy
* @see app/Http/Controllers/Threads/ThreadAllowanceController.php:22
* @route '/threads/{thread}/allowances/{allowance}'
*/
export const destroy = (args: { thread: string | { public_id: string }, allowance: string | { public_id: string } } | [thread: string | { public_id: string }, allowance: string | { public_id: string } ], options?: RouteQueryOptions): RouteDefinition<'delete'> => ({
    url: destroy.url(args, options),
    method: 'delete',
})

destroy.definition = {
    methods: ["delete"],
    url: '/threads/{thread}/allowances/{allowance}',
} satisfies RouteDefinition<["delete"]>

/**
* @see \App\Http\Controllers\Threads\ThreadAllowanceController::destroy
* @see app/Http/Controllers/Threads/ThreadAllowanceController.php:22
* @route '/threads/{thread}/allowances/{allowance}'
*/
destroy.url = (args: { thread: string | { public_id: string }, allowance: string | { public_id: string } } | [thread: string | { public_id: string }, allowance: string | { public_id: string } ], options?: RouteQueryOptions) => {
    if (Array.isArray(args)) {
        args = {
            thread: args[0],
            allowance: args[1],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        thread: typeof args.thread === 'object'
        ? args.thread.public_id
        : args.thread,
        allowance: typeof args.allowance === 'object'
        ? args.allowance.public_id
        : args.allowance,
    }

    return destroy.definition.url
            .replace('{thread}', parsedArgs.thread.toString())
            .replace('{allowance}', parsedArgs.allowance.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Threads\ThreadAllowanceController::destroy
* @see app/Http/Controllers/Threads/ThreadAllowanceController.php:22
* @route '/threads/{thread}/allowances/{allowance}'
*/
destroy.delete = (args: { thread: string | { public_id: string }, allowance: string | { public_id: string } } | [thread: string | { public_id: string }, allowance: string | { public_id: string } ], options?: RouteQueryOptions): RouteDefinition<'delete'> => ({
    url: destroy.url(args, options),
    method: 'delete',
})

const allowances = {
    destroy: Object.assign(destroy, destroy),
}

export default allowances