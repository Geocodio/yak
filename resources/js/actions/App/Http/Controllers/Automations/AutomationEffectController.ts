import { queryParams, type RouteQueryOptions, type RouteDefinition, applyUrlDefaults } from './../../../../../wayfinder'
/**
* @see \App\Http\Controllers\Automations\AutomationEffectController::undo
* @see app/Http/Controllers/Automations/AutomationEffectController.php:20
* @route '/automations/{automation}/effects/{effect}/undo'
*/
export const undo = (args: { automation: string | { public_id: string }, effect: number | { id: number } } | [automation: string | { public_id: string }, effect: number | { id: number } ], options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: undo.url(args, options),
    method: 'post',
})

undo.definition = {
    methods: ["post"],
    url: '/automations/{automation}/effects/{effect}/undo',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Automations\AutomationEffectController::undo
* @see app/Http/Controllers/Automations/AutomationEffectController.php:20
* @route '/automations/{automation}/effects/{effect}/undo'
*/
undo.url = (args: { automation: string | { public_id: string }, effect: number | { id: number } } | [automation: string | { public_id: string }, effect: number | { id: number } ], options?: RouteQueryOptions) => {
    if (Array.isArray(args)) {
        args = {
            automation: args[0],
            effect: args[1],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        automation: typeof args.automation === 'object'
        ? args.automation.public_id
        : args.automation,
        effect: typeof args.effect === 'object'
        ? args.effect.id
        : args.effect,
    }

    return undo.definition.url
            .replace('{automation}', parsedArgs.automation.toString())
            .replace('{effect}', parsedArgs.effect.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Automations\AutomationEffectController::undo
* @see app/Http/Controllers/Automations/AutomationEffectController.php:20
* @route '/automations/{automation}/effects/{effect}/undo'
*/
undo.post = (args: { automation: string | { public_id: string }, effect: number | { id: number } } | [automation: string | { public_id: string }, effect: number | { id: number } ], options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: undo.url(args, options),
    method: 'post',
})

const AutomationEffectController = { undo }

export default AutomationEffectController