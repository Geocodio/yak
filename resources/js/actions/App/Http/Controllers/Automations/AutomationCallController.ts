import { queryParams, type RouteQueryOptions, type RouteDefinition, applyUrlDefaults } from './../../../../../wayfinder'
/**
* @see \App\Http\Controllers\Automations\AutomationCallController::__invoke
* @see app/Http/Controllers/Automations/AutomationCallController.php:25
* @route '/webhooks/automations/{token}'
*/
const AutomationCallController = (args: { token: string | number } | [token: string | number ] | string | number, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: AutomationCallController.url(args, options),
    method: 'post',
})

AutomationCallController.definition = {
    methods: ["post"],
    url: '/webhooks/automations/{token}',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Automations\AutomationCallController::__invoke
* @see app/Http/Controllers/Automations/AutomationCallController.php:25
* @route '/webhooks/automations/{token}'
*/
AutomationCallController.url = (args: { token: string | number } | [token: string | number ] | string | number, options?: RouteQueryOptions) => {
    if (typeof args === 'string' || typeof args === 'number') {
        args = { token: args }
    }

    if (Array.isArray(args)) {
        args = {
            token: args[0],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        token: args.token,
    }

    return AutomationCallController.definition.url
            .replace('{token}', parsedArgs.token.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Automations\AutomationCallController::__invoke
* @see app/Http/Controllers/Automations/AutomationCallController.php:25
* @route '/webhooks/automations/{token}'
*/
AutomationCallController.post = (args: { token: string | number } | [token: string | number ] | string | number, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: AutomationCallController.url(args, options),
    method: 'post',
})

export default AutomationCallController