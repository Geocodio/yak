import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { RetryState } from '../retry/RetryState';

describe('RetryState', () => {
    beforeEach(() => vi.useFakeTimers());
    afterEach(() => vi.useRealTimers());

    it('two failures leave one timer, with the next delay', () => {
        const state = new RetryState();
        const retry = vi.fn();
        expect(state.failed(retry)).toBe(2);
        expect(state.failed(retry)).toBe(4);
        expect(vi.getTimerCount()).toBe(1);
        vi.advanceTimersByTime(3_999);
        expect(retry).not.toHaveBeenCalled();
        vi.advanceTimersByTime(1);
        expect(retry).toHaveBeenCalledTimes(1);
        expect(vi.getTimerCount()).toBe(0);
    });

    it('Try now retries at once and keeps the delay sequence', () => {
        const state = new RetryState();
        const retry = vi.fn();
        state.failed(retry);
        state.retryNow();
        expect(retry).toHaveBeenCalledTimes(1);
        expect(vi.getTimerCount()).toBe(0);
        expect(state.failed(retry)).toBe(4);
    });

    it('success clears the timer and starts the delays again', () => {
        const state = new RetryState();
        state.failed(vi.fn());
        state.failed(vi.fn());
        state.succeeded();
        expect(vi.getTimerCount()).toBe(0);
        expect(state.failed(vi.fn())).toBe(2);
    });

    it('dispose stops everything, and Try now then does nothing', () => {
        const state = new RetryState();
        const retry = vi.fn();
        state.failed(retry);
        state.dispose();
        state.retryNow();
        vi.runAllTimers();
        expect(retry).not.toHaveBeenCalled();
        expect(state.isWaiting).toBe(false);
    });
});
