import { queryParams, type RouteQueryOptions, type RouteDefinition, applyUrlDefaults } from './../../../../../wayfinder'
/**
* @see \App\Http\Controllers\Threads\ThreadChecklistController::update
* @see app/Http/Controllers/Threads/ThreadChecklistController.php:16
* @route '/threads/{thread}/checklist/{position}'
*/
export const update = (args: { thread: string | { public_id: string }, position: string | number } | [thread: string | { public_id: string }, position: string | number ], options?: RouteQueryOptions): RouteDefinition<'patch'> => ({
    url: update.url(args, options),
    method: 'patch',
})

update.definition = {
    methods: ["patch"],
    url: '/threads/{thread}/checklist/{position}',
} satisfies RouteDefinition<["patch"]>

/**
* @see \App\Http\Controllers\Threads\ThreadChecklistController::update
* @see app/Http/Controllers/Threads/ThreadChecklistController.php:16
* @route '/threads/{thread}/checklist/{position}'
*/
update.url = (args: { thread: string | { public_id: string }, position: string | number } | [thread: string | { public_id: string }, position: string | number ], options?: RouteQueryOptions) => {
    if (Array.isArray(args)) {
        args = {
            thread: args[0],
            position: args[1],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        thread: typeof args.thread === 'object'
        ? args.thread.public_id
        : args.thread,
        position: args.position,
    }

    return update.definition.url
            .replace('{thread}', parsedArgs.thread.toString())
            .replace('{position}', parsedArgs.position.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Threads\ThreadChecklistController::update
* @see app/Http/Controllers/Threads/ThreadChecklistController.php:16
* @route '/threads/{thread}/checklist/{position}'
*/
update.patch = (args: { thread: string | { public_id: string }, position: string | number } | [thread: string | { public_id: string }, position: string | number ], options?: RouteQueryOptions): RouteDefinition<'patch'> => ({
    url: update.url(args, options),
    method: 'patch',
})

const ThreadChecklistController = { update }

export default ThreadChecklistController