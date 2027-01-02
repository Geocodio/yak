import type { ActionRun } from './async';
import type { AwakeSlots } from './system';

/** Mirrors the props ServersController passes to `System/Servers`; the source of truth is `ServersData::for()`. */
export type ServersPageProps = {
    telemetryBase: string;
    telemetryEnabled: boolean;
    /** The telemetry service of the main server, for the panels of the package. */
    mainService: string;
    servers: Server[];
    selected: string | null;
    awakeSlots: AwakeSlots | null;
    /** Null unless an admin looks at a runner. */
    copies: TemplateCopy[] | null;
    /** Null unless an admin looks at a runner. */
    controls: ServerControls | null;
    /** Null unless an admin looks at all of several servers. Absent in a page that the browser kept from before a deploy. */
    routing?: ThreadRouting | null;
    docs: { baseUrl: string; addServer: string; serverTrouble: string; telemetry: string };
};

export type ServerState = 'active' | 'preparing' | 'problem' | 'unreachable' | 'never' | 'draining' | 'empty';

export type ServerSettings = { acceptsThreads: boolean; awakeLimit: number | null; reviewLimit: number | null; defaultAwakeLimit: number };

/** What is left on a server that drains. `held` are the threads that stay until somebody helps. */
export type ServerDrain = { working: number; idle: number; reviews: number; held: Array<{ id: number; title: string; url: string | null; reason: string }> };

export type ServerControls = {
    /** The awake and the stopped ones: a drain deletes them all. */
    sandboxes: number;
    /** Null while the server drains. */
    settings: ServerSettings | null;
    /** Null unless the server drains. */
    drain: ServerDrain | null;
};

export type Server = {
    name: string;
    label: string;
    state: ServerState;
    awake: number;
    awakeCap: number;
    memory: { percent: number; total: number } | null;
    cpu: { percent: number; threads: number } | null;
    disk: { percent: number; total: number } | null;
    unreachableSince: string | null;
    templates: { ready: number; total: number } | null;
    /** Set for the state `problem` only. */
    problem: string | null;
    problemCount: number;
    /** PR reviews that run on this server now. */
    reviews: number;
};

export type TemplateCopy = {
    id: number;
    name: string;
    state: 'pending' | 'copying' | 'ready' | 'failed' | 'deleting';
    error: string | null;
    note: string | null;
    /** Ready since, copying since, or the last try. */
    at: string | null;
    attempts: number;
    nextTryAt: string | null;
    retry: ActionRun | null;
};

export type ComparedServer = {
    label: string;
    isChosen: boolean;
    awake: number;
    cap: number;
    /** Percent, null when the server gave no reading. `full` is the highest of places, CPU and memory. */
    cpu: number | null;
    memory: number | null;
    full: number | null;
    result: string;
};

export type RoutedThread = {
    key: string;
    at: string;
    /** Null when the viewer cannot open the repository on GitHub. */
    title: string | null;
    repo: string | null;
    isSubThread: boolean;
    url: string | null;
    /** Null while the thread waits. */
    server: string | null;
    label: string;
    why: string;
    /** Empty when Yak had no servers to compare. */
    compared: ComparedServer[];
};

/** Mirrors `ThreadRoutingData::for()`. */
export type ThreadRouting = {
    /** New sandboxes of the last 24 hours. */
    share: Array<{ label: string; count: number }>;
    threads: RoutedThread[];
    /** Waiting threads that the list leaves out. */
    moreWaiting: number;
};
