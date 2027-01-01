import { router } from '@inertiajs/react';
import { useEffect, useRef } from 'react';
import { getEcho } from '@/threads/realtime/echo';
import { pollWhileVisible } from '@/threads/realtime/pollWhileVisible';
import { WAITING_POLL_MS } from './asyncState';

/** Several components on one page may listen on the same channel; it is left only when the last one goes. */
const listenersByChannel = new Map<string, number>();

/** Keeps a channel open until the returned function is called, also when another listener on the page leaves it. */
export function holdChannel(channel: string): () => void {
    listenersByChannel.set(channel, (listenersByChannel.get(channel) ?? 0) + 1);

    return () => {
        const remaining = (listenersByChannel.get(channel) ?? 1) - 1;

        if (remaining <= 0) {
            listenersByChannel.delete(channel);
            getEcho()?.leave(channel);
        } else {
            listenersByChannel.set(channel, remaining);
        }
    };
}

type Options = {
    /** `user.{id}` or `repository.{id}`; null on a thread page, which already reloads on thread events. */
    channel: string | null;
    /** The Inertia props this page backs with outside data. */
    props: string[];
    /** True while something is loading, refreshing or pending: also polls every 15 seconds. */
    isWaiting: boolean;
    /** Reload only for an event that names one of the props. For a listener that sits on every page. */
    isNamedOnly?: boolean;
    /** The broadcast to listen for. */
    event?: 'remote.changed' | 'pull-requests.changed';
    /** Reads the data in another way than a reload of the props, for a host that fetched it beside the page. */
    onReload?: () => void;
};

/**
 * Reloads only the named props when a `remote.changed` event arrives on the channel, and polls as a
 * fallback while the page waits, so a dead socket never leaves a skeleton up.
 */
export function useLiveProps({ channel, props, isWaiting, isNamedOnly = false, event = 'remote.changed', onReload }: Options): void {
    const propsKey = props.join(',');
    const propsRef = useRef(props);
    propsRef.current = props;
    const isWaitingRef = useRef(isWaiting);
    isWaitingRef.current = isWaiting;
    const reload = (only: string[]) => (onReload === undefined ? router.reload({ only }) : onReload());
    const reloadRef = useRef(reload);
    reloadRef.current = reload;

    useEffect(() => {
        if (channel === null) {
            return undefined;
        }

        const echo = getEcho();

        if (echo === null) {
            return undefined;
        }

        const onChanged = (broadcast: { props?: string[] }) => {
            const changed = (broadcast.props ?? []).filter((name) => propsRef.current.includes(name));
            if (changed.length === 0 && isNamedOnly) {
                return;
            }

            reloadRef.current(changed.length > 0 ? changed : propsRef.current);
        };
        // An event sent before the subscription is confirmed is lost, so a waiting page reads once it is in.
        const onSubscribed = () => {
            if (isWaitingRef.current) {
                reloadRef.current(propsRef.current);
            }
        };
        const subscription = echo.private(channel).listen('.pusher:subscription_succeeded', onSubscribed).listen(`.${event}`, onChanged);
        const release = holdChannel(channel);

        return () => {
            subscription.stopListening(`.${event}`, onChanged);
            subscription.stopListening('.pusher:subscription_succeeded', onSubscribed);
            release();
        };
    }, [channel, isNamedOnly, event]);

    useEffect(() => {
        if (!isWaiting) {
            return undefined;
        }

        return pollWhileVisible(() => reloadRef.current(propsRef.current), { intervalMs: WAITING_POLL_MS });
    }, [isWaiting, propsKey]);
}
