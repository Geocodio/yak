export type DeploymentTone = 'ok' | 'warn' | 'fail' | 'info' | 'idle';

export type DeploymentRow = {
    id: string;
    repoSlug: string;
    branch: string;
    status: string;
    statusLabel: string;
    tone: DeploymentTone;
    hostname: string;
    lastAccessedAgo: string | null;
    longLived: boolean;
    hibernatesAfter: string;
};

export type DeploymentFilters = {
    /** `active` leaves out the previews that are gone. */
    scope: 'active' | 'all';
    status: string[];
    repo: string[];
    sort: 'last_accessed' | 'branch';
    options: { statuses: { value: string; label: string }[]; repos: string[] };
};

export type DeploymentDetail = {
    id: string;
    hostname: string;
    url: string;
    repoSlug: string;
    branch: string;
    status: string;
    statusLabel: string;
    tone: DeploymentTone;
    commit: string | null;
    commitUrl: string | null;
    templateVersion: number;
    repoTemplateVersion: number;
    lastAccessedAgo: string | null;
    failure: string | null;
};

export type DeploymentApp = {
    name: string;
    url: string | null;
    shareUrl: string | null;
    isDefault: boolean;
    needsRebuild: boolean;
};

export type HibernationData = {
    longLived: boolean;
    autoLongLived: boolean;
    timeout: string;
    destroyDays: number;
};

export type ShareLinkData = {
    active: boolean;
    expiresAgo: string | null;
} | null;

export type DeploymentLogEntry = {
    id?: number | string;
    at: string;
    phase: string | null;
    message: string;
    output: string;
    error: boolean;
};

