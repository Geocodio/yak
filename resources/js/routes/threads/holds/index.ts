import { queryParams, type RouteQueryOptions, type RouteDefinition, applyUrlDefaults } from './../../../wayfinder'
/**
* @see \App\Http\Controllers\Threads\StepHoldAnswerController::__invoke
* @see app/Http/Controllers/Threads/StepHoldAnswerController.php:24
* @route '/threads/{thread}/holds/{hold}/answer'
*/
export const answer = (args: { thread: string | { public_id: string }, hold: string | { public_id: string } } | [thread: string | { public_id: string }, hold: string | { public_id: string } ], options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: answer.url(args, options),
    method: 'post',
})

answer.definition = {
    methods: ["post"],
    url: '/threads/{thread}/holds/{hold}/answer',
} satisfies RouteDefinition<["post"]>

/**
* @see \App\Http\Controllers\Threads\StepHoldAnswerController::__invoke
* @see app/Http/Controllers/Threads/StepHoldAnswerController.php:24
* @route '/threads/{thread}/holds/{hold}/answer'
*/
answer.url = (args: { thread: string | { public_id: string }, hold: string | { public_id: string } } | [thread: string | { public_id: string }, hold: string | { public_id: string } ], options?: RouteQueryOptions) => {
    if (Array.isArray(args)) {
        args = {
            thread: args[0],
            hold: args[1],
        }
    }

    args = applyUrlDefaults(args)

    const parsedArgs = {
        thread: typeof args.thread === 'object'
        ? args.thread.public_id
        : args.thread,
        hold: typeof args.hold === 'object'
        ? args.hold.public_id
        : args.hold,
    }

    return answer.definition.url
            .replace('{thread}', parsedArgs.thread.toString())
            .replace('{hold}', parsedArgs.hold.toString())
            .replace(/\/+$/, '') + queryParams(options)
}

/**
* @see \App\Http\Controllers\Threads\StepHoldAnswerController::__invoke
* @see app/Http/Controllers/Threads/StepHoldAnswerController.php:24
* @route '/threads/{thread}/holds/{hold}/answer'
*/
answer.post = (args: { thread: string | { public_id: string }, hold: string | { public_id: string } } | [thread: string | { public_id: string }, hold: string | { public_id: string } ], options?: RouteQueryOptions): RouteDefinition<'post'> => ({
    url: answer.url(args, options),
    method: 'post',
})

const holds = {
    answer: Object.assign(answer, answer),
}

export default holds