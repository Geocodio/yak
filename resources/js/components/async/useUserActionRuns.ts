import { usePage } from '@inertiajs/react';
import type { ActionRun } from '@/types/async';
import type { SharedProps } from '@/types/shared';
import { useLiveProps } from './useLiveProps';

type UserActionRuns = {
    /** The signed-in person's recent runs by kind, newest per kind. */
    runs: Record<string, ActionRun>;
    /** The newest run of one kind, if there was one lately. */
    runOf: (kind: string) => ActionRun | undefined;
    /** True while any run (or any run whose kind starts with the prefix) is pending. */
    isPending: (kindPrefix?: string) => boolean;
};

/**
 * The settings actions this person started lately, kept live: a page reloads its data props and the runs when a
 * job tells the person's channel, and polls while any run is pending. The caller names the data props the
 * jobs change.
 */
export function useUserActionRuns(dataProps: string[] = [], isAlsoWaiting = false): UserActionRuns {
    const page = usePage<SharedProps>().props;
    const runs = page.userActionRuns ?? {};
    const userId = page.auth.user?.id;
    const isAnyPending = Object.values(runs).some((run) => run.status === 'pending');

    useLiveProps({
        channel: userId === undefined ? null : `user.${userId}`,
        props: ['userActionRuns', ...dataProps],
        isWaiting: isAnyPending || isAlsoWaiting,
    });

    return {
        runs,
        runOf: (kind) => runs[kind],
        isPending: (kindPrefix) => Object.entries(runs).some(([kind, run]) => run.status === 'pending' && (kindPrefix === undefined || kind.startsWith(kindPrefix))),
    };
}
