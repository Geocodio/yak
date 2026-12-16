/** The text colour of an HTTP method in the request list and the address field. */
export function methodTone(method: string): string {
    switch (method) {
        case 'GET':
            return 'text-ok';
        case 'POST':
            return 'text-info';
        case 'DELETE':
            return 'text-fail';
        default:
            return 'text-warn';
    }
}

/** The text colour of a status code: 2xx and 3xx are fine, 4xx is the caller's, 5xx is the app's. */
export function statusTone(status: number): string {
    return status >= 500 ? 'text-fail' : status >= 400 ? 'text-warn' : 'text-ok';
}

/** The tinted pill background that goes with `statusTone`. */
export function statusBackground(status: number): string {
    return status >= 500 ? 'bg-fail-soft' : status >= 400 ? 'bg-warn-soft' : 'bg-ok-soft';
}
