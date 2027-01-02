import { queryParams, type RouteQueryOptions, type RouteDefinition, applyUrlDefaults } from './../../../../wayfinder'
/**
* @see \App\Http\Controllers\Reviews\ReviewTerminalController::__invoke
* @see app/Http/Controllers/Reviews/ReviewTerminalController.php:20
* @route '/reviews/{repoSlug}/{number}/app/terminal-sessions'
*/
export const store = (args: { repoSlug: string | number, number: string | number } | [repoSlug: string | number, number: string | number ], options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: store.url(args, options),
    method: 'post',
})

store.definition = {
    methods: ["post"],
    url: '/reviews/{repoSlug}/{number}/app/terminal-sessions',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Reviews\ReviewTerminalController::__invoke
* @see app/Http/Controllers/Reviews/ReviewTerminalController.php:20
* @route '/reviews/{repoSlug}/{number}/app/terminal-sessions'
*/
store.url = (args: { repoSlug: string | number, number: string | number } | [repoSlug: string | number, number: string | number ], options?: RouteQueryOptions) => {
    if (Array.isArray(args)) {
        args = {
            repoSlug: args[0],
            number: args[1],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        repoSlug: args.repoSlug,
        number: args.number,
    }

    return store.definition.url
            .replace('{repoSlug}', parsedArgs.repoSlug.toString())
            .replace('{number}', parsedArgs.number.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Reviews\ReviewTerminalController::__invoke
* @see app/Http/Controllers/Reviews/ReviewTerminalController.php:20
* @route '/reviews/{repoSlug}/{number}/app/terminal-sessions'
*/
store.post = (args: { repoSlug: string | number, number: string | number } | [repoSlug: string | number, number: string | number ], options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: store.url(args, options),
    method: 'post',
})

const terminalSessions = {
    store: Object.assign(store, store),
}

export default terminalSessions