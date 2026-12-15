import { nextRetryDelaySeconds } from '../connection/retrySchedule';

export type Timers = {
    setTimeout(callback: () => void, milliseconds: number): unknown;
    clearTimeout(handle: unknown): void;
};

/** The retries of one tab: the attempt count, and at most one pending timer. */
export class RetryState {
    private attempt = 0;
    private timer: unknown = null;
    private retry: (() => void) | null = null;

    public constructor(private readonly timers: Timers = { setTimeout: (callback, ms) => setTimeout(callback, ms), clearTimeout: (handle) => clearTimeout(handle as NodeJS.Timeout) }) {}

    public get isWaiting(): boolean {
        return this.timer !== null;
    }

    /** A load failed: waits the next delay, then runs `retry`. Returns the delay in seconds for the notice. */
    public failed(retry: () => void): number {
        this.cancelTimer();
        const seconds = nextRetryDelaySeconds(this.attempt++);
        this.retry = retry;
        this.timer = this.timers.setTimeout(() => this.fire(), seconds * 1000);
        return seconds;
    }

    /** "Try now": retries at once; the delay sequence goes on where it was. */
    public retryNow(): void {
        if (this.retry !== null) this.fire();
    }

    /** A load worked: no timer, and the delays start again. */
    public succeeded(): void {
        this.cancelTimer();
        this.retry = null;
        this.attempt = 0;
    }

    public dispose(): void {
        this.succeeded();
    }

    private fire(): void {
        const retry = this.retry;
        this.cancelTimer();
        retry?.();
    }

    private cancelTimer(): void {
        if (this.timer !== null) this.timers.clearTimeout(this.timer);
        this.timer = null;
    }
}
