import { queryParams, type RouteQueryOptions, type RouteDefinition, applyUrlDefaults } from './../../../../../wayfinder'
/**
* @see \App\Http\Controllers\Automations\AutomationAdoptController::__invoke
* @see app/Http/Controllers/Automations/AutomationAdoptController.php:17
* @route '/automations/{automation}/adopt'
*/
const AutomationAdoptController = (args: { automation: string | { public_id: string } } | [automation: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: AutomationAdoptController.url(args, options),
    method: 'post',
})

AutomationAdoptController.definition = {
    methods: ["post"],
    url: '/automations/{automation}/adopt',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Automations\AutomationAdoptController::__invoke
* @see app/Http/Controllers/Automations/AutomationAdoptController.php:17
* @route '/automations/{automation}/adopt'
*/
AutomationAdoptController.url = (args: { automation: string | { public_id: string } } | [automation: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions) => {
    if (typeof args === 'string' || typeof args === 'number') {
        args = { automation: args }
    }

    if (typeof args === 'object' && !Array.isArray(args) && 'public_id' in args) {
        args = { automation: args.public_id }
    }

    if (Array.isArray(args)) {
        args = {
            automation: args[0],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        automation: typeof args.automation === 'object'
        ? args.automation.public_id
        : args.automation,
    }

    return AutomationAdoptController.definition.url
            .replace('{automation}', parsedArgs.automation.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Automations\AutomationAdoptController::__invoke
* @see app/Http/Controllers/Automations/AutomationAdoptController.php:17
* @route '/automations/{automation}/adopt'
*/
AutomationAdoptController.post = (args: { automation: string | { public_id: string } } | [automation: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: AutomationAdoptController.url(args, options),
    method: 'post',
})

export default AutomationAdoptController