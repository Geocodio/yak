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
    docs: { baseUrl: string; addServer: string; serverTrouble: string; telemetry: string };
};

export type ServerState = 'active' | 'preparing' | 'problem' | 'unreachable' | 'never';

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
