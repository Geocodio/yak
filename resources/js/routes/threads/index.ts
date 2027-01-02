import { queryParams, type RouteQueryOptions, type RouteDefinition, applyUrlDefaults } from './../../wayfinder'
import messages from './messages'
import agents from './agents'
import claude from './claude'
import people from './people'
import comments from './comments'
import notes from './notes'
import openQuestions from './open-questions'
import decisions from './decisions'
import stepLimit from './step-limit'
import connections from './connections'
import secretRequests from './secret-requests'
import connectionRequests from './connection-requests'
import apiRequests from './api-requests'
import plan from './plan'
import checklist from './checklist'
import repositoryAnswer from './repository-answer'
import continueWork from './continue-work'
import ci from './ci'
import settings from './settings'
import usageLimit from './usage-limit'
import account from './account'
import walkthrough from './walkthrough'
import clarificationAnswers from './clarification-answers'
import holds from './holds'
import secrets from './secrets'
import allowances from './allowances'
import coOwner from './co-owner'
import queuedMessages from './queued-messages'
import queue from './queue'
import idea from './idea'
import wipRescue from './wip-rescue'
import restore from './restore'
import newMethodCa2948 from './new'
import project from './project'
import views from './views'
import snooze from './snooze'
import draft from './draft'
import title from './title'
import sharedFiles from './shared-files'
import diff from './diff'
import reviews from './reviews'
import reviewQuestions from './review-questions'
import reviewItemsDae946 from './review-items'
import feedback from './feedback'
import runs from './runs'
import tasks from './tasks'
import environment from './environment'
import pullRequest from './pull-request'
import linearIssues from './linear-issues'
import events from './events'
import share from './share'
import accessRequests from './access-requests'
import teleportRequest from './teleport-request'
import stack from './stack'
import preview from './preview'
import files from './files'
import stepImages from './step-images'
import terminalSessions from './terminal-sessions'
import repositoryAccessE0c408 from './repository-access'
import linearTicketsAc306f from './linear-tickets'
import linearPeopleFf978c from './linear-people'
import repositories from './repositories'
import pullRequests from './pull-requests'
import armedMerges from './armed-merges'
/**
* @see \App\Http\Controllers\Threads\ThreadMessageController::stop
* @see app/Http/Controllers/Threads/ThreadMessageController.php:90
* @route '/threads/{thread}/stop'
*/
export const stop = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: stop.url(args, options),
    method: 'post',
})

stop.definition = {
    methods: ["post"],
    url: '/threads/{thread}/stop',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Threads\ThreadMessageController::stop
* @see app/Http/Controllers/Threads/ThreadMessageController.php:90
* @route '/threads/{thread}/stop'
*/
stop.url = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions) => {
    if (typeof args === 'string' || typeof args === 'number') {
        args = { thread: args }
    }

    if (typeof args === 'object' && !Array.isArray(args) && 'public_id' in args) {
        args = { thread: args.public_id }
    }

    if (Array.isArray(args)) {
        args = {
            thread: args[0],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        thread: typeof args.thread === 'object'
        ? args.thread.public_id
        : args.thread,
    }

    return stop.definition.url
            .replace('{thread}', parsedArgs.thread.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Threads\ThreadMessageController::stop
* @see app/Http/Controllers/Threads/ThreadMessageController.php:90
* @route '/threads/{thread}/stop'
*/
stop.post = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: stop.url(args, options),
    method: 'post',
})

/**
* @see \App\Http\Controllers\Threads\ThreadTaskActionController::retry
* @see app/Http/Controllers/Threads/ThreadTaskActionController.php:40
* @route '/threads/{thread}/retry'
*/
export const retry = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: retry.url(args, options),
    method: 'post',
})

retry.definition = {
    methods: ["post"],
    url: '/threads/{thread}/retry',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Threads\ThreadTaskActionController::retry
* @see app/Http/Controllers/Threads/ThreadTaskActionController.php:40
* @route '/threads/{thread}/retry'
*/
retry.url = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions) => {
    if (typeof args === 'string' || typeof args === 'number') {
        args = { thread: args }
    }

    if (typeof args === 'object' && !Array.isArray(args) && 'public_id' in args) {
        args = { thread: args.public_id }
    }

    if (Array.isArray(args)) {
        args = {
            thread: args[0],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        thread: typeof args.thread === 'object'
        ? args.thread.public_id
        : args.thread,
    }

    return retry.definition.url
            .replace('{thread}', parsedArgs.thread.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Threads\ThreadTaskActionController::retry
* @see app/Http/Controllers/Threads/ThreadTaskActionController.php:40
* @route '/threads/{thread}/retry'
*/
retry.post = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: retry.url(args, options),
    method: 'post',
})

/**
* @see \App\Http\Controllers\Threads\ThreadTaskActionController::cancelRetry
* @see app/Http/Controllers/Threads/ThreadTaskActionController.php:53
* @route '/threads/{thread}/retry'
*/
export const cancelRetry = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'delete'> => ({
    url: cancelRetry.url(args, options),
    method: 'delete',
})

cancelRetry.definition = {
    methods: ["delete"],
    url: '/threads/{thread}/retry',
} satisfies RouteDefinition<["delete"]>

/**
* @see \App\Http\Controllers\Threads\ThreadTaskActionController::cancelRetry
* @see app/Http/Controllers/Threads/ThreadTaskActionController.php:53
* @route '/threads/{thread}/retry'
*/
cancelRetry.url = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions) => {
    if (typeof args === 'string' || typeof args === 'number') {
        args = { thread: args }
    }

    if (typeof args === 'object' && !Array.isArray(args) && 'public_id' in args) {
        args = { thread: args.public_id }
    }

    if (Array.isArray(args)) {
        args = {
            thread: args[0],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        thread: typeof args.thread === 'object'
        ? args.thread.public_id
        : args.thread,
    }

    return cancelRetry.definition.url
            .replace('{thread}', parsedArgs.thread.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Threads\ThreadTaskActionController::cancelRetry
* @see app/Http/Controllers/Threads/ThreadTaskActionController.php:53
* @route '/threads/{thread}/retry'
*/
cancelRetry.delete = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'delete'> => ({
    url: cancelRetry.url(args, options),
    method: 'delete',
})

/**
* @see \App\Http\Controllers\Threads\ThreadRunNextController::__invoke
* @see app/Http/Controllers/Threads/ThreadRunNextController.php:20
* @route '/threads/{thread}/run-next'
*/
export const runNext = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: runNext.url(args, options),
    method: 'post',
})

runNext.definition = {
    methods: ["post"],
    url: '/threads/{thread}/run-next',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Threads\ThreadRunNextController::__invoke
* @see app/Http/Controllers/Threads/ThreadRunNextController.php:20
* @route '/threads/{thread}/run-next'
*/
runNext.url = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions) => {
    if (typeof args === 'string' || typeof args === 'number') {
        args = { thread: args }
    }

    if (typeof args === 'object' && !Array.isArray(args) && 'public_id' in args) {
        args = { thread: args.public_id }
    }

    if (Array.isArray(args)) {
        args = {
            thread: args[0],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        thread: typeof args.thread === 'object'
        ? args.thread.public_id
        : args.thread,
    }

    return runNext.definition.url
            .replace('{thread}', parsedArgs.thread.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Threads\ThreadRunNextController::__invoke
* @see app/Http/Controllers/Threads/ThreadRunNextController.php:20
* @route '/threads/{thread}/run-next'
*/
runNext.post = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: runNext.url(args, options),
    method: 'post',
})

/**
* @see \App\Http\Controllers\Threads\ThreadTaskActionController::cancel
* @see app/Http/Controllers/Threads/ThreadTaskActionController.php:67
* @route '/threads/{thread}/cancel'
*/
export const cancel = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: cancel.url(args, options),
    method: 'post',
})

cancel.definition = {
    methods: ["post"],
    url: '/threads/{thread}/cancel',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Threads\ThreadTaskActionController::cancel
* @see app/Http/Controllers/Threads/ThreadTaskActionController.php:67
* @route '/threads/{thread}/cancel'
*/
cancel.url = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions) => {
    if (typeof args === 'string' || typeof args === 'number') {
        args = { thread: args }
    }

    if (typeof args === 'object' && !Array.isArray(args) && 'public_id' in args) {
        args = { thread: args.public_id }
    }

    if (Array.isArray(args)) {
        args = {
            thread: args[0],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        thread: typeof args.thread === 'object'
        ? args.thread.public_id
        : args.thread,
    }

    return cancel.definition.url
            .replace('{thread}', parsedArgs.thread.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Threads\ThreadTaskActionController::cancel
* @see app/Http/Controllers/Threads/ThreadTaskActionController.php:67
* @route '/threads/{thread}/cancel'
*/
cancel.post = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: cancel.url(args, options),
    method: 'post',
})

/**
* @see \App\Http\Controllers\Threads\ThreadTaskActionController::move
* @see app/Http/Controllers/Threads/ThreadTaskActionController.php:72
* @route '/threads/{thread}/move'
*/
export const move = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: move.url(args, options),
    method: 'post',
})

move.definition = {
    methods: ["post"],
    url: '/threads/{thread}/move',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Threads\ThreadTaskActionController::move
* @see app/Http/Controllers/Threads/ThreadTaskActionController.php:72
* @route '/threads/{thread}/move'
*/
move.url = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions) => {
    if (typeof args === 'string' || typeof args === 'number') {
        args = { thread: args }
    }

    if (typeof args === 'object' && !Array.isArray(args) && 'public_id' in args) {
        args = { thread: args.public_id }
    }

    if (Array.isArray(args)) {
        args = {
            thread: args[0],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        thread: typeof args.thread === 'object'
        ? args.thread.public_id
        : args.thread,
    }

    return move.definition.url
            .replace('{thread}', parsedArgs.thread.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Threads\ThreadTaskActionController::move
* @see app/Http/Controllers/Threads/ThreadTaskActionController.php:72
* @route '/threads/{thread}/move'
*/
move.post = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: move.url(args, options),
    method: 'post',
})

/**
* @see \App\Http\Controllers\Threads\ThreadTaskActionController::setupAndContinue
* @see app/Http/Controllers/Threads/ThreadTaskActionController.php:62
* @route '/threads/{thread}/setup-and-continue'
*/
export const setupAndContinue = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: setupAndContinue.url(args, options),
    method: 'post',
})

setupAndContinue.definition = {
    methods: ["post"],
    url: '/threads/{thread}/setup-and-continue',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Threads\ThreadTaskActionController::setupAndContinue
* @see app/Http/Controllers/Threads/ThreadTaskActionController.php:62
* @route '/threads/{thread}/setup-and-continue'
*/
setupAndContinue.url = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions) => {
    if (typeof args === 'string' || typeof args === 'number') {
        args = { thread: args }
    }

    if (typeof args === 'object' && !Array.isArray(args) && 'public_id' in args) {
        args = { thread: args.public_id }
    }

    if (Array.isArray(args)) {
        args = {
            thread: args[0],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        thread: typeof args.thread === 'object'
        ? args.thread.public_id
        : args.thread,
    }

    return setupAndContinue.definition.url
            .replace('{thread}', parsedArgs.thread.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Threads\ThreadTaskActionController::setupAndContinue
* @see app/Http/Controllers/Threads/ThreadTaskActionController.php:62
* @route '/threads/{thread}/setup-and-continue'
*/
setupAndContinue.post = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: setupAndContinue.url(args, options),
    method: 'post',
})

/**
* @see \App\Http\Controllers\Threads\ThreadTaskActionController::requestReview
* @see app/Http/Controllers/Threads/ThreadTaskActionController.php:89
* @route '/threads/{thread}/request-review'
*/
export const requestReview = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: requestReview.url(args, options),
    method: 'post',
})

requestReview.definition = {
    methods: ["post"],
    url: '/threads/{thread}/request-review',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Threads\ThreadTaskActionController::requestReview
* @see app/Http/Controllers/Threads/ThreadTaskActionController.php:89
* @route '/threads/{thread}/request-review'
*/
requestReview.url = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions) => {
    if (typeof args === 'string' || typeof args === 'number') {
        args = { thread: args }
    }

    if (typeof args === 'object' && !Array.isArray(args) && 'public_id' in args) {
        args = { thread: args.public_id }
    }

    if (Array.isArray(args)) {
        args = {
            thread: args[0],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        thread: typeof args.thread === 'object'
        ? args.thread.public_id
        : args.thread,
    }

    return requestReview.definition.url
            .replace('{thread}', parsedArgs.thread.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Threads\ThreadTaskActionController::requestReview
* @see app/Http/Controllers/Threads/ThreadTaskActionController.php:89
* @route '/threads/{thread}/request-review'
*/
requestReview.post = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: requestReview.url(args, options),
    method: 'post',
})

/**
* @see \App\Http\Controllers\Threads\ThreadTaskActionController::retryRender
* @see app/Http/Controllers/Threads/ThreadTaskActionController.php:99
* @route '/threads/{thread}/retry-render'
*/
export const retryRender = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: retryRender.url(args, options),
    method: 'post',
})

retryRender.definition = {
    methods: ["post"],
    url: '/threads/{thread}/retry-render',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Threads\ThreadTaskActionController::retryRender
* @see app/Http/Controllers/Threads/ThreadTaskActionController.php:99
* @route '/threads/{thread}/retry-render'
*/
retryRender.url = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions) => {
    if (typeof args === 'string' || typeof args === 'number') {
        args = { thread: args }
    }

    if (typeof args === 'object' && !Array.isArray(args) && 'public_id' in args) {
        args = { thread: args.public_id }
    }

    if (Array.isArray(args)) {
        args = {
            thread: args[0],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        thread: typeof args.thread === 'object'
        ? args.thread.public_id
        : args.thread,
    }

    return retryRender.definition.url
            .replace('{thread}', parsedArgs.thread.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Threads\ThreadTaskActionController::retryRender
* @see app/Http/Controllers/Threads/ThreadTaskActionController.php:99
* @route '/threads/{thread}/retry-render'
*/
retryRender.post = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: retryRender.url(args, options),
    method: 'post',
})

/**
* @see \App\Http\Controllers\Threads\ContinueTurnController::__invoke
* @see app/Http/Controllers/Threads/ContinueTurnController.php:16
* @route '/threads/{thread}/continue'
*/
export const continueMethod = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: continueMethod.url(args, options),
    method: 'post',
})

continueMethod.definition = {
    methods: ["post"],
    url: '/threads/{thread}/continue',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Threads\ContinueTurnController::__invoke
* @see app/Http/Controllers/Threads/ContinueTurnController.php:16
* @route '/threads/{thread}/continue'
*/
continueMethod.url = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions) => {
    if (typeof args === 'string' || typeof args === 'number') {
        args = { thread: args }
    }

    if (typeof args === 'object' && !Array.isArray(args) && 'public_id' in args) {
        args = { thread: args.public_id }
    }

    if (Array.isArray(args)) {
        args = {
            thread: args[0],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        thread: typeof args.thread === 'object'
        ? args.thread.public_id
        : args.thread,
    }

    return continueMethod.definition.url
            .replace('{thread}', parsedArgs.thread.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Threads\ContinueTurnController::__invoke
* @see app/Http/Controllers/Threads/ContinueTurnController.php:16
* @route '/threads/{thread}/continue'
*/
continueMethod.post = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: continueMethod.url(args, options),
    method: 'post',
})

/**
* @see \App\Http\Controllers\Threads\RebuildElsewhereController::__invoke
* @see app/Http/Controllers/Threads/RebuildElsewhereController.php:16
* @route '/threads/{thread}/rebuild-elsewhere'
*/
export const rebuildElsewhere = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: rebuildElsewhere.url(args, options),
    method: 'post',
})

rebuildElsewhere.definition = {
    methods: ["post"],
    url: '/threads/{thread}/rebuild-elsewhere',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Threads\RebuildElsewhereController::__invoke
* @see app/Http/Controllers/Threads/RebuildElsewhereController.php:16
* @route '/threads/{thread}/rebuild-elsewhere'
*/
rebuildElsewhere.url = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions) => {
    if (typeof args === 'string' || typeof args === 'number') {
        args = { thread: args }
    }

    if (typeof args === 'object' && !Array.isArray(args) && 'public_id' in args) {
        args = { thread: args.public_id }
    }

    if (Array.isArray(args)) {
        args = {
            thread: args[0],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        thread: typeof args.thread === 'object'
        ? args.thread.public_id
        : args.thread,
    }

    return rebuildElsewhere.definition.url
            .replace('{thread}', parsedArgs.thread.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Threads\RebuildElsewhereController::__invoke
* @see app/Http/Controllers/Threads/RebuildElsewhereController.php:16
* @route '/threads/{thread}/rebuild-elsewhere'
*/
rebuildElsewhere.post = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: rebuildElsewhere.url(args, options),
    method: 'post',
})

/**
* @see \App\Http\Controllers\Threads\ThreadLogController::__invoke
* @see app/Http/Controllers/Threads/ThreadLogController.php:20
* @route '/threads/log'
*/
export const log = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: log.url(options),
    method: 'get',
})

log.definition = {
    methods: ["get","head"],
    url: '/threads/log',
} satisfies RouteDefinition<["get","head"]>

/**
* @see \App\Http\Controllers\Threads\ThreadLogController::__invoke
* @see app/Http/Controllers/Threads/ThreadLogController.php:20
* @route '/threads/log'
*/
log.url = (options?: RouteQueryOptions) => {
    return log.definition.url + queryParams(options)
}

/**
* @see \App\Http\Controllers\Threads\ThreadLogController::__invoke
* @see app/Http/Controllers/Threads/ThreadLogController.php:20
* @route '/threads/log'
*/
log.get = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: log.url(options),
    method: 'get',
})

/**
* @see \App\Http\Controllers\Threads\ThreadLogController::__invoke
* @see app/Http/Controllers/Threads/ThreadLogController.php:20
* @route '/threads/log'
*/
log.head = (options?: RouteQueryOptions): RouteDefinition<'head'> => ({
    url: log.url(options),
    method: 'head',
})

/**
* @see \App\Http\Controllers\Threads\NewThreadController::__invoke
* @see app/Http/Controllers/Threads/NewThreadController.php:19
* @route '/threads/new'
*/
export const newMethod = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: newMethod.url(options),
    method: 'get',
})

newMethod.definition = {
    methods: ["get","head"],
    url: '/threads/new',
} satisfies RouteDefinition<["get","head"]>

/**
* @see \App\Http\Controllers\Threads\NewThreadController::__invoke
* @see app/Http/Controllers/Threads/NewThreadController.php:19
* @route '/threads/new'
*/
newMethod.url = (options?: RouteQueryOptions) => {
    return newMethod.definition.url + queryParams(options)
}

/**
* @see \App\Http\Controllers\Threads\NewThreadController::__invoke
* @see app/Http/Controllers/Threads/NewThreadController.php:19
* @route '/threads/new'
*/
newMethod.get = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: newMethod.url(options),
    method: 'get',
})

/**
* @see \App\Http\Controllers\Threads\NewThreadController::__invoke
* @see app/Http/Controllers/Threads/NewThreadController.php:19
* @route '/threads/new'
*/
newMethod.head = (options?: RouteQueryOptions): RouteDefinition<'head'> => ({
    url: newMethod.url(options),
    method: 'head',
})

/**
* @see \App\Http\Controllers\Threads\StoreThreadController::__invoke
* @see app/Http/Controllers/Threads/StoreThreadController.php:30
* @route '/threads'
*/
export const store = (options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: store.url(options),
    method: 'post',
})

store.definition = {
    methods: ["post"],
    url: '/threads',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Threads\StoreThreadController::__invoke
* @see app/Http/Controllers/Threads/StoreThreadController.php:30
* @route '/threads'
*/
store.url = (options?: RouteQueryOptions) => {
    return store.definition.url + queryParams(options)
}

/**
* @see \App\Http\Controllers\Threads\StoreThreadController::__invoke
* @see app/Http/Controllers/Threads/StoreThreadController.php:30
* @route '/threads'
*/
store.post = (options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: store.url(options),
    method: 'post',
})

/**
* @see \App\Http\Controllers\Threads\ThreadController::show
* @see app/Http/Controllers/Threads/ThreadController.php:68
* @route '/threads/{thread}'
*/
export const show = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: show.url(args, options),
    method: 'get',
})

show.definition = {
    methods: ["get","head"],
    url: '/threads/{thread}',
} satisfies RouteDefinition<["get","head"]>

/**
* @see \App\Http\Controllers\Threads\ThreadController::show
* @see app/Http/Controllers/Threads/ThreadController.php:68
* @route '/threads/{thread}'
*/
show.url = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions) => {
    if (typeof args === 'string' || typeof args === 'number') {
        args = { thread: args }
    }

    if (typeof args === 'object' && !Array.isArray(args) && 'public_id' in args) {
        args = { thread: args.public_id }
    }

    if (Array.isArray(args)) {
        args = {
            thread: args[0],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        thread: typeof args.thread === 'object'
        ? args.thread.public_id
        : args.thread,
    }

    return show.definition.url
            .replace('{thread}', parsedArgs.thread.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Threads\ThreadController::show
* @see app/Http/Controllers/Threads/ThreadController.php:68
* @route '/threads/{thread}'
*/
show.get = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: show.url(args, options),
    method: 'get',
})

/**
* @see \App\Http\Controllers\Threads\ThreadController::show
* @see app/Http/Controllers/Threads/ThreadController.php:68
* @route '/threads/{thread}'
*/
show.head = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'head'> => ({
    url: show.url(args, options),
    method: 'head',
})

/**
* @see \App\Http\Controllers\Threads\ThreadListController::__invoke
* @see app/Http/Controllers/Threads/ThreadListController.php:15
* @route '/threads/list'
*/
export const list = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: list.url(options),
    method: 'get',
})

list.definition = {
    methods: ["get","head"],
    url: '/threads/list',
} satisfies RouteDefinition<["get","head"]>

/**
* @see \App\Http\Controllers\Threads\ThreadListController::__invoke
* @see app/Http/Controllers/Threads/ThreadListController.php:15
* @route '/threads/list'
*/
list.url = (options?: RouteQueryOptions) => {
    return list.definition.url + queryParams(options)
}

/**
* @see \App\Http\Controllers\Threads\ThreadListController::__invoke
* @see app/Http/Controllers/Threads/ThreadListController.php:15
* @route '/threads/list'
*/
list.get = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: list.url(options),
    method: 'get',
})

/**
* @see \App\Http\Controllers\Threads\ThreadListController::__invoke
* @see app/Http/Controllers/Threads/ThreadListController.php:15
* @route '/threads/list'
*/
list.head = (options?: RouteQueryOptions): RouteDefinition<'head'> => ({
    url: list.url(options),
    method: 'head',
})

/**
* @see \App\Http\Controllers\Threads\ThreadSeenController::__invoke
* @see app/Http/Controllers/Threads/ThreadSeenController.php:15
* @route '/threads/{thread}/seen'
*/
export const seen = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: seen.url(args, options),
    method: 'post',
})

seen.definition = {
    methods: ["post"],
    url: '/threads/{thread}/seen',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Threads\ThreadSeenController::__invoke
* @see app/Http/Controllers/Threads/ThreadSeenController.php:15
* @route '/threads/{thread}/seen'
*/
seen.url = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions) => {
    if (typeof args === 'string' || typeof args === 'number') {
        args = { thread: args }
    }

    if (typeof args === 'object' && !Array.isArray(args) && 'public_id' in args) {
        args = { thread: args.public_id }
    }

    if (Array.isArray(args)) {
        args = {
            thread: args[0],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        thread: typeof args.thread === 'object'
        ? args.thread.public_id
        : args.thread,
    }

    return seen.definition.url
            .replace('{thread}', parsedArgs.thread.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Threads\ThreadSeenController::__invoke
* @see app/Http/Controllers/Threads/ThreadSeenController.php:15
* @route '/threads/{thread}/seen'
*/
seen.post = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: seen.url(args, options),
    method: 'post',
})

/**
* @see \App\Http\Controllers\Threads\ThreadStarController::__invoke
* @see app/Http/Controllers/Threads/ThreadStarController.php:17
* @route '/threads/{thread}/star'
*/
export const star = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: star.url(args, options),
    method: 'post',
})

star.definition = {
    methods: ["post"],
    url: '/threads/{thread}/star',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Threads\ThreadStarController::__invoke
* @see app/Http/Controllers/Threads/ThreadStarController.php:17
* @route '/threads/{thread}/star'
*/
star.url = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions) => {
    if (typeof args === 'string' || typeof args === 'number') {
        args = { thread: args }
    }

    if (typeof args === 'object' && !Array.isArray(args) && 'public_id' in args) {
        args = { thread: args.public_id }
    }

    if (Array.isArray(args)) {
        args = {
            thread: args[0],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        thread: typeof args.thread === 'object'
        ? args.thread.public_id
        : args.thread,
    }

    return star.definition.url
            .replace('{thread}', parsedArgs.thread.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Threads\ThreadStarController::__invoke
* @see app/Http/Controllers/Threads/ThreadStarController.php:17
* @route '/threads/{thread}/star'
*/
star.post = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: star.url(args, options),
    method: 'post',
})

/**
* @see \App\Http\Controllers\Threads\ThreadClaimController::__invoke
* @see app/Http/Controllers/Threads/ThreadClaimController.php:18
* @route '/threads/{thread}/claim'
*/
export const claim = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: claim.url(args, options),
    method: 'post',
})

claim.definition = {
    methods: ["post"],
    url: '/threads/{thread}/claim',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Threads\ThreadClaimController::__invoke
* @see app/Http/Controllers/Threads/ThreadClaimController.php:18
* @route '/threads/{thread}/claim'
*/
claim.url = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions) => {
    if (typeof args === 'string' || typeof args === 'number') {
        args = { thread: args }
    }

    if (typeof args === 'object' && !Array.isArray(args) && 'public_id' in args) {
        args = { thread: args.public_id }
    }

    if (Array.isArray(args)) {
        args = {
            thread: args[0],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        thread: typeof args.thread === 'object'
        ? args.thread.public_id
        : args.thread,
    }

    return claim.definition.url
            .replace('{thread}', parsedArgs.thread.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Threads\ThreadClaimController::__invoke
* @see app/Http/Controllers/Threads/ThreadClaimController.php:18
* @route '/threads/{thread}/claim'
*/
claim.post = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: claim.url(args, options),
    method: 'post',
})

/**
* @see \App\Http\Controllers\Threads\ThreadCloseController::__invoke
* @see app/Http/Controllers/Threads/ThreadCloseController.php:18
* @route '/threads/{thread}/close'
*/
export const close = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: close.url(args, options),
    method: 'post',
})

close.definition = {
    methods: ["post"],
    url: '/threads/{thread}/close',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Threads\ThreadCloseController::__invoke
* @see app/Http/Controllers/Threads/ThreadCloseController.php:18
* @route '/threads/{thread}/close'
*/
close.url = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions) => {
    if (typeof args === 'string' || typeof args === 'number') {
        args = { thread: args }
    }

    if (typeof args === 'object' && !Array.isArray(args) && 'public_id' in args) {
        args = { thread: args.public_id }
    }

    if (Array.isArray(args)) {
        args = {
            thread: args[0],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        thread: typeof args.thread === 'object'
        ? args.thread.public_id
        : args.thread,
    }

    return close.definition.url
            .replace('{thread}', parsedArgs.thread.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Threads\ThreadCloseController::__invoke
* @see app/Http/Controllers/Threads/ThreadCloseController.php:18
* @route '/threads/{thread}/close'
*/
close.post = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: close.url(args, options),
    method: 'post',
})

/**
* @see \App\Http\Controllers\Threads\ThreadReopenController::__invoke
* @see app/Http/Controllers/Threads/ThreadReopenController.php:13
* @route '/threads/{thread}/reopen'
*/
export const reopen = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: reopen.url(args, options),
    method: 'post',
})

reopen.definition = {
    methods: ["post"],
    url: '/threads/{thread}/reopen',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Threads\ThreadReopenController::__invoke
* @see app/Http/Controllers/Threads/ThreadReopenController.php:13
* @route '/threads/{thread}/reopen'
*/
reopen.url = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions) => {
    if (typeof args === 'string' || typeof args === 'number') {
        args = { thread: args }
    }

    if (typeof args === 'object' && !Array.isArray(args) && 'public_id' in args) {
        args = { thread: args.public_id }
    }

    if (Array.isArray(args)) {
        args = {
            thread: args[0],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        thread: typeof args.thread === 'object'
        ? args.thread.public_id
        : args.thread,
    }

    return reopen.definition.url
            .replace('{thread}', parsedArgs.thread.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Threads\ThreadReopenController::__invoke
* @see app/Http/Controllers/Threads/ThreadReopenController.php:13
* @route '/threads/{thread}/reopen'
*/
reopen.post = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: reopen.url(args, options),
    method: 'post',
})

/**
* @see \App\Http\Controllers\Threads\ThreadDestroyController::__invoke
* @see app/Http/Controllers/Threads/ThreadDestroyController.php:17
* @route '/threads/{thread}'
*/
export const destroy = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'delete'> => ({
    url: destroy.url(args, options),
    method: 'delete',
})

destroy.definition = {
    methods: ["delete"],
    url: '/threads/{thread}',
} satisfies RouteDefinition<["delete"]>

/**
* @see \App\Http\Controllers\Threads\ThreadDestroyController::__invoke
* @see app/Http/Controllers/Threads/ThreadDestroyController.php:17
* @route '/threads/{thread}'
*/
destroy.url = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions) => {
    if (typeof args === 'string' || typeof args === 'number') {
        args = { thread: args }
    }

    if (typeof args === 'object' && !Array.isArray(args) && 'public_id' in args) {
        args = { thread: args.public_id }
    }

    if (Array.isArray(args)) {
        args = {
            thread: args[0],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        thread: typeof args.thread === 'object'
        ? args.thread.public_id
        : args.thread,
    }

    return destroy.definition.url
            .replace('{thread}', parsedArgs.thread.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Threads\ThreadDestroyController::__invoke
* @see app/Http/Controllers/Threads/ThreadDestroyController.php:17
* @route '/threads/{thread}'
*/
destroy.delete = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'delete'> => ({
    url: destroy.url(args, options),
    method: 'delete',
})

/**
* @see \App\Http\Controllers\Threads\ThreadReviewAddressController::reviewItems
* @see app/Http/Controllers/Threads/ThreadReviewAddressController.php:88
* @route '/threads/{thread}/review-items'
*/
export const reviewItems = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: reviewItems.url(args, options),
    method: 'post',
})

reviewItems.definition = {
    methods: ["post"],
    url: '/threads/{thread}/review-items',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Threads\ThreadReviewAddressController::reviewItems
* @see app/Http/Controllers/Threads/ThreadReviewAddressController.php:88
* @route '/threads/{thread}/review-items'
*/
reviewItems.url = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions) => {
    if (typeof args === 'string' || typeof args === 'number') {
        args = { thread: args }
    }

    if (typeof args === 'object' && !Array.isArray(args) && 'public_id' in args) {
        args = { thread: args.public_id }
    }

    if (Array.isArray(args)) {
        args = {
            thread: args[0],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        thread: typeof args.thread === 'object'
        ? args.thread.public_id
        : args.thread,
    }

    return reviewItems.definition.url
            .replace('{thread}', parsedArgs.thread.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Threads\ThreadReviewAddressController::reviewItems
* @see app/Http/Controllers/Threads/ThreadReviewAddressController.php:88
* @route '/threads/{thread}/review-items'
*/
reviewItems.post = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: reviewItems.url(args, options),
    method: 'post',
})

/**
* @see \App\Http\Controllers\Threads\ThreadReviewAddressController::reviewLoop
* @see app/Http/Controllers/Threads/ThreadReviewAddressController.php:123
* @route '/threads/{thread}/review-loop'
*/
export const reviewLoop = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: reviewLoop.url(args, options),
    method: 'post',
})

reviewLoop.definition = {
    methods: ["post"],
    url: '/threads/{thread}/review-loop',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Threads\ThreadReviewAddressController::reviewLoop
* @see app/Http/Controllers/Threads/ThreadReviewAddressController.php:123
* @route '/threads/{thread}/review-loop'
*/
reviewLoop.url = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions) => {
    if (typeof args === 'string' || typeof args === 'number') {
        args = { thread: args }
    }

    if (typeof args === 'object' && !Array.isArray(args) && 'public_id' in args) {
        args = { thread: args.public_id }
    }

    if (Array.isArray(args)) {
        args = {
            thread: args[0],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        thread: typeof args.thread === 'object'
        ? args.thread.public_id
        : args.thread,
    }

    return reviewLoop.definition.url
            .replace('{thread}', parsedArgs.thread.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Threads\ThreadReviewAddressController::reviewLoop
* @see app/Http/Controllers/Threads/ThreadReviewAddressController.php:123
* @route '/threads/{thread}/review-loop'
*/
reviewLoop.post = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: reviewLoop.url(args, options),
    method: 'post',
})

/**
* @see \App\Http\Controllers\Threads\LocalTurnsController::__invoke
* @see app/Http/Controllers/Threads/LocalTurnsController.php:14
* @route '/threads/{thread}/local-turns'
*/
export const localTurns = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: localTurns.url(args, options),
    method: 'get',
})

localTurns.definition = {
    methods: ["get","head"],
    url: '/threads/{thread}/local-turns',
} satisfies RouteDefinition<["get","head"]>

/**
* @see \App\Http\Controllers\Threads\LocalTurnsController::__invoke
* @see app/Http/Controllers/Threads/LocalTurnsController.php:14
* @route '/threads/{thread}/local-turns'
*/
localTurns.url = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions) => {
    if (typeof args === 'string' || typeof args === 'number') {
        args = { thread: args }
    }

    if (typeof args === 'object' && !Array.isArray(args) && 'public_id' in args) {
        args = { thread: args.public_id }
    }

    if (Array.isArray(args)) {
        args = {
            thread: args[0],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        thread: typeof args.thread === 'object'
        ? args.thread.public_id
        : args.thread,
    }

    return localTurns.definition.url
            .replace('{thread}', parsedArgs.thread.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Threads\LocalTurnsController::__invoke
* @see app/Http/Controllers/Threads/LocalTurnsController.php:14
* @route '/threads/{thread}/local-turns'
*/
localTurns.get = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: localTurns.url(args, options),
    method: 'get',
})

/**
* @see \App\Http\Controllers\Threads\LocalTurnsController::__invoke
* @see app/Http/Controllers/Threads/LocalTurnsController.php:14
* @route '/threads/{thread}/local-turns'
*/
localTurns.head = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'head'> => ({
    url: localTurns.url(args, options),
    method: 'head',
})

/**
* @see \App\Http\Controllers\Threads\Stack\ChildOverrideController::rerun
* @see app/Http/Controllers/Threads/Stack/ChildOverrideController.php:39
* @route '/threads/{thread}/rerun'
*/
export const rerun = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: rerun.url(args, options),
    method: 'post',
})

rerun.definition = {
    methods: ["post"],
    url: '/threads/{thread}/rerun',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Threads\Stack\ChildOverrideController::rerun
* @see app/Http/Controllers/Threads/Stack/ChildOverrideController.php:39
* @route '/threads/{thread}/rerun'
*/
rerun.url = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions) => {
    if (typeof args === 'string' || typeof args === 'number') {
        args = { thread: args }
    }

    if (typeof args === 'object' && !Array.isArray(args) && 'public_id' in args) {
        args = { thread: args.public_id }
    }

    if (Array.isArray(args)) {
        args = {
            thread: args[0],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        thread: typeof args.thread === 'object'
        ? args.thread.public_id
        : args.thread,
    }

    return rerun.definition.url
            .replace('{thread}', parsedArgs.thread.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Threads\Stack\ChildOverrideController::rerun
* @see app/Http/Controllers/Threads/Stack/ChildOverrideController.php:39
* @route '/threads/{thread}/rerun'
*/
rerun.post = (args: { thread: string | { public_id: string } } | [thread: string | { public_id: string } ] | string | { public_id: string }, options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: rerun.url(args, options),
    method: 'post',
})

/**
* @see \App\Http\Controllers\Threads\RepositoryAccessController::__invoke
* @see app/Http/Controllers/Threads/RepositoryAccessController.php:16
* @route '/threads/new/repository-access'
*/
export const repositoryAccess = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: repositoryAccess.url(options),
    method: 'get',
})

repositoryAccess.definition = {
    methods: ["get","head"],
    url: '/threads/new/repository-access',
} satisfies RouteDefinition<["get","head"]>

/**
* @see \App\Http\Controllers\Threads\RepositoryAccessController::__invoke
* @see app/Http/Controllers/Threads/RepositoryAccessController.php:16
* @route '/threads/new/repository-access'
*/
repositoryAccess.url = (options?: RouteQueryOptions) => {
    return repositoryAccess.definition.url + queryParams(options)
}

/**
* @see \App\Http\Controllers\Threads\RepositoryAccessController::__invoke
* @see app/Http/Controllers/Threads/RepositoryAccessController.php:16
* @route '/threads/new/repository-access'
*/
repositoryAccess.get = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: repositoryAccess.url(options),
    method: 'get',
})

/**
* @see \App\Http\Controllers\Threads\RepositoryAccessController::__invoke
* @see app/Http/Controllers/Threads/RepositoryAccessController.php:16
* @route '/threads/new/repository-access'
*/
repositoryAccess.head = (options?: RouteQueryOptions): RouteDefinition<'head'> => ({
    url: repositoryAccess.url(options),
    method: 'head',
})

/**
* @see \App\Http\Controllers\Threads\ExistingWorkController::existingWork
* @see app/Http/Controllers/Threads/ExistingWorkController.php:29
* @route '/threads/new/existing-work'
*/
export const existingWork = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: existingWork.url(options),
    method: 'get',
})

existingWork.definition = {
    methods: ["get","head"],
    url: '/threads/new/existing-work',
} satisfies RouteDefinition<["get","head"]>

/**
* @see \App\Http\Controllers\Threads\ExistingWorkController::existingWork
* @see app/Http/Controllers/Threads/ExistingWorkController.php:29
* @route '/threads/new/existing-work'
*/
existingWork.url = (options?: RouteQueryOptions) => {
    return existingWork.definition.url + queryParams(options)
}

/**
* @see \App\Http\Controllers\Threads\ExistingWorkController::existingWork
* @see app/Http/Controllers/Threads/ExistingWorkController.php:29
* @route '/threads/new/existing-work'
*/
existingWork.get = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: existingWork.url(options),
    method: 'get',
})

/**
* @see \App\Http\Controllers\Threads\ExistingWorkController::existingWork
* @see app/Http/Controllers/Threads/ExistingWorkController.php:29
* @route '/threads/new/existing-work'
*/
existingWork.head = (options?: RouteQueryOptions): RouteDefinition<'head'> => ({
    url: existingWork.url(options),
    method: 'head',
})

/**
* @see \App\Http\Controllers\Threads\ExistingWorkController::myPullRequests
* @see app/Http/Controllers/Threads/ExistingWorkController.php:57
* @route '/threads/new/my-pull-requests'
*/
export const myPullRequests = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: myPullRequests.url(options),
    method: 'get',
})

myPullRequests.definition = {
    methods: ["get","head"],
    url: '/threads/new/my-pull-requests',
} satisfies RouteDefinition<["get","head"]>

/**
* @see \App\Http\Controllers\Threads\ExistingWorkController::myPullRequests
* @see app/Http/Controllers/Threads/ExistingWorkController.php:57
* @route '/threads/new/my-pull-requests'
*/
myPullRequests.url = (options?: RouteQueryOptions) => {
    return myPullRequests.definition.url + queryParams(options)
}

/**
* @see \App\Http\Controllers\Threads\ExistingWorkController::myPullRequests
* @see app/Http/Controllers/Threads/ExistingWorkController.php:57
* @route '/threads/new/my-pull-requests'
*/
myPullRequests.get = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: myPullRequests.url(options),
    method: 'get',
})

/**
* @see \App\Http\Controllers\Threads\ExistingWorkController::myPullRequests
* @see app/Http/Controllers/Threads/ExistingWorkController.php:57
* @route '/threads/new/my-pull-requests'
*/
myPullRequests.head = (options?: RouteQueryOptions): RouteDefinition<'head'> => ({
    url: myPullRequests.url(options),
    method: 'head',
})

/**
* @see \App\Http\Controllers\Threads\LinearTicketController::linearTickets
* @see app/Http/Controllers/Threads/LinearTicketController.php:20
* @route '/threads/new/linear-tickets'
*/
export const linearTickets = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: linearTickets.url(options),
    method: 'get',
})

linearTickets.definition = {
    methods: ["get","head"],
    url: '/threads/new/linear-tickets',
} satisfies RouteDefinition<["get","head"]>

/**
* @see \App\Http\Controllers\Threads\LinearTicketController::linearTickets
* @see app/Http/Controllers/Threads/LinearTicketController.php:20
* @route '/threads/new/linear-tickets'
*/
linearTickets.url = (options?: RouteQueryOptions) => {
    return linearTickets.definition.url + queryParams(options)
}

/**
* @see \App\Http\Controllers\Threads\LinearTicketController::linearTickets
* @see app/Http/Controllers/Threads/LinearTicketController.php:20
* @route '/threads/new/linear-tickets'
*/
linearTickets.get = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: linearTickets.url(options),
    method: 'get',
})

/**
* @see \App\Http\Controllers\Threads\LinearTicketController::linearTickets
* @see app/Http/Controllers/Threads/LinearTicketController.php:20
* @route '/threads/new/linear-tickets'
*/
linearTickets.head = (options?: RouteQueryOptions): RouteDefinition<'head'> => ({
    url: linearTickets.url(options),
    method: 'head',
})

/**
* @see \App\Http\Controllers\Threads\LinearTicketController::linearPeople
* @see app/Http/Controllers/Threads/LinearTicketController.php:49
* @route '/threads/new/linear-people'
*/
export const linearPeople = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: linearPeople.url(options),
    method: 'get',
})

linearPeople.definition = {
    methods: ["get","head"],
    url: '/threads/new/linear-people',
} satisfies RouteDefinition<["get","head"]>

/**
* @see \App\Http\Controllers\Threads\LinearTicketController::linearPeople
* @see app/Http/Controllers/Threads/LinearTicketController.php:49
* @route '/threads/new/linear-people'
*/
linearPeople.url = (options?: RouteQueryOptions) => {
    return linearPeople.definition.url + queryParams(options)
}

/**
* @see \App\Http\Controllers\Threads\LinearTicketController::linearPeople
* @see app/Http/Controllers/Threads/LinearTicketController.php:49
* @route '/threads/new/linear-people'
*/
linearPeople.get = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: linearPeople.url(options),
    method: 'get',
})

/**
* @see \App\Http\Controllers\Threads\LinearTicketController::linearPeople
* @see app/Http/Controllers/Threads/LinearTicketController.php:49
* @route '/threads/new/linear-people'
*/
linearPeople.head = (options?: RouteQueryOptions): RouteDefinition<'head'> => ({
    url: linearPeople.url(options),
    method: 'head',
})

/**
* @see \App\Http\Controllers\Threads\RepositorySetupStatusController::__invoke
* @see app/Http/Controllers/Threads/RepositorySetupStatusController.php:16
* @route '/threads/new/repository-setup'
*/
export const repositorySetup = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: repositorySetup.url(options),
    method: 'get',
})

repositorySetup.definition = {
    methods: ["get","head"],
    url: '/threads/new/repository-setup',
} satisfies RouteDefinition<["get","head"]>

/**
* @see \App\Http\Controllers\Threads\RepositorySetupStatusController::__invoke
* @see app/Http/Controllers/Threads/RepositorySetupStatusController.php:16
* @route '/threads/new/repository-setup'
*/
repositorySetup.url = (options?: RouteQueryOptions) => {
    return repositorySetup.definition.url + queryParams(options)
}

/**
* @see \App\Http\Controllers\Threads\RepositorySetupStatusController::__invoke
* @see app/Http/Controllers/Threads/RepositorySetupStatusController.php:16
* @route '/threads/new/repository-setup'
*/
repositorySetup.get = (options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: repositorySetup.url(options),
    method: 'get',
})

/**
* @see \App\Http\Controllers\Threads\RepositorySetupStatusController::__invoke
* @see app/Http/Controllers/Threads/RepositorySetupStatusController.php:16
* @route '/threads/new/repository-setup'
*/
repositorySetup.head = (options?: RouteQueryOptions): RouteDefinition<'head'> => ({
    url: repositorySetup.url(options),
    method: 'head',
})

/**
* @see routes/web.php:1009
* @route '/threads/{unknownThread}'
*/
export const unknown = (args: { unknownThread: string | number } | [unknownThread: string | number ] | string | number, options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: unknown.url(args, options),
    method: 'get',
})

unknown.definition = {
    methods: ["get","head"],
    url: '/threads/{unknownThread}',
} satisfies RouteDefinition<["get","head"]>

/**
* @see routes/web.php:1009
* @route '/threads/{unknownThread}'
*/
unknown.url = (args: { unknownThread: string | number } | [unknownThread: string | number ] | string | number, options?: RouteQueryOptions) => {
    if (typeof args === 'string' || typeof args === 'number') {
        args = { unknownThread: args }
    }

    if (Array.isArray(args)) {
        args = {
            unknownThread: args[0],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        unknownThread: args.unknownThread,
    }

    return unknown.definition.url
            .replace('{unknownThread}', parsedArgs.unknownThread.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see routes/web.php:1009
* @route '/threads/{unknownThread}'
*/
unknown.get = (args: { unknownThread: string | number } | [unknownThread: string | number ] | string | number, options?: RouteQueryOptions): RouteDefinition<'get'> => ({
    url: unknown.url(args, options),
    method: 'get',
})

/**
* @see routes/web.php:1009
* @route '/threads/{unknownThread}'
*/
unknown.head = (args: { unknownThread: string | number } | [unknownThread: string | number ] | string | number, options?: RouteQueryOptions): RouteDefinition<'head'> => ({
    url: unknown.url(args, options),
    method: 'head',
})

const threads = {
    messages: Object.assign(messages, messages),
    agents: Object.assign(agents, agents),
    stop: Object.assign(stop, stop),
    claude: Object.assign(claude, claude),
    people: Object.assign(people, people),
    comments: Object.assign(comments, comments),
    notes: Object.assign(notes, notes),
    openQuestions: Object.assign(openQuestions, openQuestions),
    decisions: Object.assign(decisions, decisions),
    stepLimit: Object.assign(stepLimit, stepLimit),
    connections: Object.assign(connections, connections),
    secretRequests: Object.assign(secretRequests, secretRequests),
    connectionRequests: Object.assign(connectionRequests, connectionRequests),
    apiRequests: Object.assign(apiRequests, apiRequests),
    plan: Object.assign(plan, plan),
    checklist: Object.assign(checklist, checklist),
    repositoryAnswer: Object.assign(repositoryAnswer, repositoryAnswer),
    retry: Object.assign(retry, retry),
    cancelRetry: Object.assign(cancelRetry, cancelRetry),
    continueWork: Object.assign(continueWork, continueWork),
    ci: Object.assign(ci, ci),
    settings: Object.assign(settings, settings),
    usageLimit: Object.assign(usageLimit, usageLimit),
    account: Object.assign(account, account),
    runNext: Object.assign(runNext, runNext),
    cancel: Object.assign(cancel, cancel),
    move: Object.assign(move, move),
    setupAndContinue: Object.assign(setupAndContinue, setupAndContinue),
    requestReview: Object.assign(requestReview, requestReview),
    walkthrough: Object.assign(walkthrough, walkthrough),
    retryRender: Object.assign(retryRender, retryRender),
    clarificationAnswers: Object.assign(clarificationAnswers, clarificationAnswers),
    holds: Object.assign(holds, holds),
    secrets: Object.assign(secrets, secrets),
    allowances: Object.assign(allowances, allowances),
    coOwner: Object.assign(coOwner, coOwner),
    queuedMessages: Object.assign(queuedMessages, queuedMessages),
    queue: Object.assign(queue, queue),
    idea: Object.assign(idea, idea),
    continue: Object.assign(continueMethod, continueMethod),
    wipRescue: Object.assign(wipRescue, wipRescue),
    restore: Object.assign(restore, restore),
    rebuildElsewhere: Object.assign(rebuildElsewhere, rebuildElsewhere),
    log: Object.assign(log, log),
    new: Object.assign(newMethod, newMethodCa2948),
    store: Object.assign(store, store),
    show: Object.assign(show, show),
    project: Object.assign(project, project),
    list: Object.assign(list, list),
    views: Object.assign(views, views),
    seen: Object.assign(seen, seen),
    star: Object.assign(star, star),
    snooze: Object.assign(snooze, snooze),
    claim: Object.assign(claim, claim),
    draft: Object.assign(draft, draft),
    title: Object.assign(title, title),
    close: Object.assign(close, close),
    reopen: Object.assign(reopen, reopen),
    destroy: Object.assign(destroy, destroy),
    sharedFiles: Object.assign(sharedFiles, sharedFiles),
    diff: Object.assign(diff, diff),
    reviews: Object.assign(reviews, reviews),
    reviewQuestions: Object.assign(reviewQuestions, reviewQuestions),
    reviewItems: Object.assign(reviewItems, reviewItemsDae946),
    feedback: Object.assign(feedback, feedback),
    reviewLoop: Object.assign(reviewLoop, reviewLoop),
    runs: Object.assign(runs, runs),
    tasks: Object.assign(tasks, tasks),
    localTurns: Object.assign(localTurns, localTurns),
    environment: Object.assign(environment, environment),
    pullRequest: Object.assign(pullRequest, pullRequest),
    linearIssues: Object.assign(linearIssues, linearIssues),
    events: Object.assign(events, events),
    share: Object.assign(share, share),
    accessRequests: Object.assign(accessRequests, accessRequests),
    teleportRequest: Object.assign(teleportRequest, teleportRequest),
    stack: Object.assign(stack, stack),
    rerun: Object.assign(rerun, rerun),
    preview: Object.assign(preview, preview),
    files: Object.assign(files, files),
    stepImages: Object.assign(stepImages, stepImages),
    terminalSessions: Object.assign(terminalSessions, terminalSessions),
    repositoryAccess: Object.assign(repositoryAccess, repositoryAccessE0c408),
    existingWork: Object.assign(existingWork, existingWork),
    myPullRequests: Object.assign(myPullRequests, myPullRequests),
    linearTickets: Object.assign(linearTickets, linearTicketsAc306f),
    linearPeople: Object.assign(linearPeople, linearPeopleFf978c),
    repositorySetup: Object.assign(repositorySetup, repositorySetup),
    repositories: Object.assign(repositories, repositories),
    pullRequests: Object.assign(pullRequests, pullRequests),
    armedMerges: Object.assign(armedMerges, armedMerges),
    unknown: Object.assign(unknown, unknown),
}

export default threads