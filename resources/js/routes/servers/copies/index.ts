import { queryParams, type RouteQueryOptions, type RouteDefinition, applyUrlDefaults } from './../../../wayfinder'
/**
* @see \App\Http\Controllers\RetryTemplateCopyController::__invoke
* @see app/Http/Controllers/RetryTemplateCopyController.php:21
* @route '/system/servers/{server}/copies/{copy}/retry'
*/
export const retry = (args: { server: string | number, copy: string | number | { id: string | number } } | [server: string | number, copy: string | number | { id: string | number } ], options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: retry.url(args, options),
    method: 'post',
})

retry.definition = {
    methods: ["post"],
    url: '/system/servers/{server}/copies/{copy}/retry',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\RetryTemplateCopyController::__invoke
* @see app/Http/Controllers/RetryTemplateCopyController.php:21
* @route '/system/servers/{server}/copies/{copy}/retry'
*/
retry.url = (args: { server: string | number, copy: string | number | { id: string | number } } | [server: string | number, copy: string | number | { id: string | number } ], options?: RouteQueryOptions) => {
    if (Array.isArray(args)) {
        args = {
            server: args[0],
            copy: args[1],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        server: args.server,
        copy: typeof args.copy === 'object'
        ? args.copy.id
        : args.copy,
    }

    return retry.definition.url
            .replace('{server}', parsedArgs.server.toString())
            .replace('{copy}', parsedArgs.copy.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\RetryTemplateCopyController::__invoke
* @see app/Http/Controllers/RetryTemplateCopyController.php:21
* @route '/system/servers/{server}/copies/{copy}/retry'
*/
retry.post = (args: { server: string | number, copy: string | number | { id: string | number } } | [server: string | number, copy: string | number | { id: string | number } ], options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: retry.url(args, options),
    method: 'post',
})

const copies = {
    retry: Object.assign(retry, retry),
}

export default copies