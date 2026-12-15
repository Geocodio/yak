import { router } from '@inertiajs/react';
import { useEffect, useRef } from 'react';
import { getEcho } from '@/threads/realtime/echo';
import { pollWhileVisible } from '@/threads/realtime/pollWhileVisible';
import { WAITING_POLL_MS } from './asyncState';

type Options = {
    /** `user.{id}` or `repository.{id}`; null on a thread page, which already reloads on thread events. */
    channel: string | null;
    /** The Inertia props this page backs with outside data. */
    props: string[];
    /** True while something is loading, refreshing or pending: also polls every 15 seconds. */
    isWaiting: boolean;
};

/**
 * Reloads only the named props when a `remote.changed` event arrives on the channel, and polls as a
 * fallback while the page waits, so a dead socket never leaves a skeleton up.
 */
export function useLiveProps({ channel, props, isWaiting }: Options): void {
    const propsKey = props.join(',');
    const propsRef = useRef(props);
    propsRef.current = props;

    useEffect(() => {
        if (channel === null) {
            return undefined;
        }

        const echo = getEcho();

        if (echo === null) {
            return undefined;
        }

        const subscription = echo.private(channel).listen('.remote.changed', (event: { props?: string[] }) => {
            const changed = (event.props ?? []).filter((name) => propsRef.current.includes(name));
            const only = changed.length > 0 ? changed : propsRef.current;

            router.reload({ only });
        });

        return () => {
            subscription.stopListening('.remote.changed');
            echo.leave(channel);
        };
    }, [channel]);

    useEffect(() => {
        if (!isWaiting) {
            return undefined;
        }

        return pollWhileVisible(() => router.reload({ only: propsRef.current }), { intervalMs: WAITING_POLL_MS });
    }, [isWaiting, propsKey]);
}
