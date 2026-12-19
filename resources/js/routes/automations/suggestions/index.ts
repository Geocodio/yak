import { queryParams, type RouteQueryOptions, type RouteDefinition, applyUrlDefaults } from './../../../wayfinder'
/**
* @see \App\Http\Controllers\Automations\AutomationSuggestionController::accept
* @see app/Http/Controllers/Automations/AutomationSuggestionController.php:20
* @route '/automations/{automation}/suggestions/{suggestion}/accept'
*/
export const accept = (args: { automation: string | { public_id: string }, suggestion: string | { public_id: string } } | [automation: string | { public_id: string }, suggestion: string | { public_id: string } ], options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: accept.url(args, options),
    method: 'post',
})

accept.definition = {
    methods: ["post"],
    url: '/automations/{automation}/suggestions/{suggestion}/accept',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Automations\AutomationSuggestionController::accept
* @see app/Http/Controllers/Automations/AutomationSuggestionController.php:20
* @route '/automations/{automation}/suggestions/{suggestion}/accept'
*/
accept.url = (args: { automation: string | { public_id: string }, suggestion: string | { public_id: string } } | [automation: string | { public_id: string }, suggestion: string | { public_id: string } ], options?: RouteQueryOptions) => {
    if (Array.isArray(args)) {
        args = {
            automation: args[0],
            suggestion: args[1],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        automation: typeof args.automation === 'object'
        ? args.automation.public_id
        : args.automation,
        suggestion: typeof args.suggestion === 'object'
        ? args.suggestion.public_id
        : args.suggestion,
    }

    return accept.definition.url
            .replace('{automation}', parsedArgs.automation.toString())
            .replace('{suggestion}', parsedArgs.suggestion.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Automations\AutomationSuggestionController::accept
* @see app/Http/Controllers/Automations/AutomationSuggestionController.php:20
* @route '/automations/{automation}/suggestions/{suggestion}/accept'
*/
accept.post = (args: { automation: string | { public_id: string }, suggestion: string | { public_id: string } } | [automation: string | { public_id: string }, suggestion: string | { public_id: string } ], options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: accept.url(args, options),
    method: 'post',
})

/**
* @see \App\Http\Controllers\Automations\AutomationSuggestionController::dismiss
* @see app/Http/Controllers/Automations/AutomationSuggestionController.php:38
* @route '/automations/{automation}/suggestions/{suggestion}/dismiss'
*/
export const dismiss = (args: { automation: string | { public_id: string }, suggestion: string | { public_id: string } } | [automation: string | { public_id: string }, suggestion: string | { public_id: string } ], options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: dismiss.url(args, options),
    method: 'post',
})

dismiss.definition = {
    methods: ["post"],
    url: '/automations/{automation}/suggestions/{suggestion}/dismiss',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Automations\AutomationSuggestionController::dismiss
* @see app/Http/Controllers/Automations/AutomationSuggestionController.php:38
* @route '/automations/{automation}/suggestions/{suggestion}/dismiss'
*/
dismiss.url = (args: { automation: string | { public_id: string }, suggestion: string | { public_id: string } } | [automation: string | { public_id: string }, suggestion: string | { public_id: string } ], options?: RouteQueryOptions) => {
    if (Array.isArray(args)) {
        args = {
            automation: args[0],
            suggestion: args[1],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        automation: typeof args.automation === 'object'
        ? args.automation.public_id
        : args.automation,
        suggestion: typeof args.suggestion === 'object'
        ? args.suggestion.public_id
        : args.suggestion,
    }

    return dismiss.definition.url
            .replace('{automation}', parsedArgs.automation.toString())
            .replace('{suggestion}', parsedArgs.suggestion.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Automations\AutomationSuggestionController::dismiss
* @see app/Http/Controllers/Automations/AutomationSuggestionController.php:38
* @route '/automations/{automation}/suggestions/{suggestion}/dismiss'
*/
dismiss.post = (args: { automation: string | { public_id: string }, suggestion: string | { public_id: string } } | [automation: string | { public_id: string }, suggestion: string | { public_id: string } ], options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: dismiss.url(args, options),
    method: 'post',
})

const suggestions = {
    accept: Object.assign(accept, accept),
    dismiss: Object.assign(dismiss, dismiss),
}

export default suggestions