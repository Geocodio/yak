import { queryParams, type RouteQueryOptions, type RouteDefinition, applyUrlDefaults } from './../../../wayfinder'
/**
* @see \App\Http\Controllers\Automations\AutomationProposalController::__invoke
* @see app/Http/Controllers/Automations/AutomationProposalController.php:39
* @route '/automations/{automation}/proposal/turn-on'
*/
export const turnOn = (args: { automation: string | { public_id: string } } | [automation: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: turnOn.url(args, options),
    method: 'post',
})

turnOn.definition = {
    methods: ["post"],
    url: '/automations/{automation}/proposal/turn-on',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Automations\AutomationProposalController::__invoke
* @see app/Http/Controllers/Automations/AutomationProposalController.php:39
* @route '/automations/{automation}/proposal/turn-on'
*/
turnOn.url = (args: { automation: string | { public_id: string } } | [automation: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions) => {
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

    return turnOn.definition.url
            .replace('{automation}', parsedArgs.automation.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Automations\AutomationProposalController::__invoke
* @see app/Http/Controllers/Automations/AutomationProposalController.php:39
* @route '/automations/{automation}/proposal/turn-on'
*/
turnOn.post = (args: { automation: string | { public_id: string } } | [automation: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: turnOn.url(args, options),
    method: 'post',
})

/**
* @see \App\Http\Controllers\Automations\AutomationProposalController::dismiss
* @see app/Http/Controllers/Automations/AutomationProposalController.php:107
* @route '/automations/{automation}/proposal'
*/
export const dismiss = (args: { automation: string | { public_id: string } } | [automation: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'delete'> => ({
    url: dismiss.url(args, options),
    method: 'delete',
})

dismiss.definition = {
    methods: ["delete"],
    url: '/automations/{automation}/proposal',
} satisfies RouteDefinition<["delete"]>

/**
* @see \App\Http\Controllers\Automations\AutomationProposalController::dismiss
* @see app/Http/Controllers/Automations/AutomationProposalController.php:107
* @route '/automations/{automation}/proposal'
*/
dismiss.url = (args: { automation: string | { public_id: string } } | [automation: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions) => {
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

    return dismiss.definition.url
            .replace('{automation}', parsedArgs.automation.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Automations\AutomationProposalController::dismiss
* @see app/Http/Controllers/Automations/AutomationProposalController.php:107
* @route '/automations/{automation}/proposal'
*/
dismiss.delete = (args: { automation: string | { public_id: string } } | [automation: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'delete'> => ({
    url: dismiss.url(args, options),
    method: 'delete',
})

const proposal = {
    turnOn: Object.assign(turnOn, turnOn),
    dismiss: Object.assign(dismiss, dismiss),
}

export default proposal