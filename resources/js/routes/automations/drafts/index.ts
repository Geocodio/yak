import { queryParams, type RouteQueryOptions, type RouteDefinition, applyUrlDefaults } from './../../../wayfinder'
/**
* @see \App\Http\Controllers\Automations\AutomationDraftController::start
* @see app/Http/Controllers/Automations/AutomationDraftController.php:18
* @route '/automations/{automation}/drafts/{draft}/start'
*/
export const start = (args: { automation: string | { public_id: string }, draft: string | { public_id: string } } | [automation: string | { public_id: string }, draft: string | { public_id: string } ], options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: start.url(args, options),
    method: 'post',
})

start.definition = {
    methods: ["post"],
    url: '/automations/{automation}/drafts/{draft}/start',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Automations\AutomationDraftController::start
* @see app/Http/Controllers/Automations/AutomationDraftController.php:18
* @route '/automations/{automation}/drafts/{draft}/start'
*/
start.url = (args: { automation: string | { public_id: string }, draft: string | { public_id: string } } | [automation: string | { public_id: string }, draft: string | { public_id: string } ], options?: RouteQueryOptions) => {
    if (Array.isArray(args)) {
        args = {
            automation: args[0],
            draft: args[1],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        automation: typeof args.automation === 'object'
        ? args.automation.public_id
        : args.automation,
        draft: typeof args.draft === 'object'
        ? args.draft.public_id
        : args.draft,
    }

    return start.definition.url
            .replace('{automation}', parsedArgs.automation.toString())
            .replace('{draft}', parsedArgs.draft.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Automations\AutomationDraftController::start
* @see app/Http/Controllers/Automations/AutomationDraftController.php:18
* @route '/automations/{automation}/drafts/{draft}/start'
*/
start.post = (args: { automation: string | { public_id: string }, draft: string | { public_id: string } } | [automation: string | { public_id: string }, draft: string | { public_id: string } ], options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: start.url(args, options),
    method: 'post',
})

/**
* @see \App\Http\Controllers\Automations\AutomationDraftController::skip
* @see app/Http/Controllers/Automations/AutomationDraftController.php:25
* @route '/automations/{automation}/drafts/{draft}/skip'
*/
export const skip = (args: { automation: string | { public_id: string }, draft: string | { public_id: string } } | [automation: string | { public_id: string }, draft: string | { public_id: string } ], options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: skip.url(args, options),
    method: 'post',
})

skip.definition = {
    methods: ["post"],
    url: '/automations/{automation}/drafts/{draft}/skip',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Automations\AutomationDraftController::skip
* @see app/Http/Controllers/Automations/AutomationDraftController.php:25
* @route '/automations/{automation}/drafts/{draft}/skip'
*/
skip.url = (args: { automation: string | { public_id: string }, draft: string | { public_id: string } } | [automation: string | { public_id: string }, draft: string | { public_id: string } ], options?: RouteQueryOptions) => {
    if (Array.isArray(args)) {
        args = {
            automation: args[0],
            draft: args[1],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        automation: typeof args.automation === 'object'
        ? args.automation.public_id
        : args.automation,
        draft: typeof args.draft === 'object'
        ? args.draft.public_id
        : args.draft,
    }

    return skip.definition.url
            .replace('{automation}', parsedArgs.automation.toString())
            .replace('{draft}', parsedArgs.draft.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Automations\AutomationDraftController::skip
* @see app/Http/Controllers/Automations/AutomationDraftController.php:25
* @route '/automations/{automation}/drafts/{draft}/skip'
*/
skip.post = (args: { automation: string | { public_id: string }, draft: string | { public_id: string } } | [automation: string | { public_id: string }, draft: string | { public_id: string } ], options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: skip.url(args, options),
    method: 'post',
})

const drafts = {
    start: Object.assign(start, start),
    skip: Object.assign(skip, skip),
}

export default drafts