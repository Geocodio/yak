/**
 * The next value of the limit stepper. 0 means "as many as fit", so it stands above the largest number, not below one:
 * more than the largest number is 0, and fewer than 0 is the largest number.
 */
export function steppedLimit(limit: number, step: 1 | -1, max: number): number {
    if (limit === 0) {
        return step === 1 ? 0 : Math.max(1, max);
    }

    if (step === 1) {
        return limit >= max ? 0 : limit + 1;
    }

    return Math.max(1, Math.min(limit - 1, max));
}
