import { queryParams, type RouteQueryOptions, type RouteDefinition, applyUrlDefaults } from './../../wayfinder'
/**
* @see \App\Http\Controllers\Automations\AutomationCallController::__invoke
* @see app/Http/Controllers/Automations/AutomationCallController.php:25
* @route '/webhooks/automations/{token}'
*/
export const automations = (args: { token: string | number } | [token: string | number ] | string | number, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: automations.url(args, options),
    method: 'post',
})

automations.definition = {
    methods: ["post"],
    url: '/webhooks/automations/{token}',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Automations\AutomationCallController::__invoke
* @see app/Http/Controllers/Automations/AutomationCallController.php:25
* @route '/webhooks/automations/{token}'
*/
automations.url = (args: { token: string | number } | [token: string | number ] | string | number, options?: RouteQueryOptions) => {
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

    return automations.definition.url
            .replace('{token}', parsedArgs.token.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Automations\AutomationCallController::__invoke
* @see app/Http/Controllers/Automations/AutomationCallController.php:25
* @route '/webhooks/automations/{token}'
*/
automations.post = (args: { token: string | number } | [token: string | number ] | string | number, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: automations.url(args, options),
    method: 'post',
})

const webhooks = {
    automations: Object.assign(automations, automations),
}

export default webhooks