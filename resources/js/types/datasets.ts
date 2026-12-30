/** `server` is a value from a `YAK_DATASET_SECRET_<NAME>` variable. `missing` is also a saved value that Yak can no longer decrypt. */
export type DatasetLoginState = 'saved' | 'server' | 'missing';

export type DatasetState = 'none' | 'removed' | 'blocked' | 'approval' | 'changed' | 'off' | 'updating' | 'missing_login' | 'paused' | 'failed' | 'queued' | 'ready';

export type DatasetLoginRequest = { name: string; state: DatasetLoginState; isNew: boolean };

/** Mirrors App\Http\Resources\RepositoryDatasetData::for(). */
export type RepositoryDataset = {
    state: DatasetState;
    name: string | null;
    mountPath: string | null;
    /** The download command, null for the S3 form. */
    command: string | null;
    prefix: string | null;
    /** The names an approval confirms. */
    loginNames: string[];
    logins: DatasetLoginRequest[];
    /** S3 settings that the server has no value for. */
    missingSettings: string[];
    /** Approved names that the repository no longer asks for. */
    droppedLogins: string[];
    sizeGb: number | null;
    /** What an admin approved; undefined while nobody did. */
    approvedSizeGb?: number | null;
    checkEveryHours: number;
    /** Why nothing runs, or what went wrong. */
    reason: string | null;
    /** When the data that sandboxes get was downloaded. */
    dataAt: string | null;
    checkedAt: string | null;
    nextCheckAt: string | null;
    failedAttempts: number;
    startedAt: string | null;
    downloadedBytes: number | null;
    /** The end of the newest download's output, with logins replaced. */
    output: string | null;
};

/** Mirrors App\Http\Resources\DatasetLoginData::rows(). */
export type DatasetLoginRow = {
    /** Null for a name that has no saved value. */
    id: number | null;
    name: string;
    state: DatasetLoginState;
    /** Repositories whose config names this login. */
    askedBy: { id: number; slug: string }[];
    /** How many more name it that the viewer cannot open. */
    hiddenAskers: number;
    changedAt: string | null;
    changedBy: string | null;
    /** The server also has a variable for this name. */
    isOnServer: boolean;
};

/** Links into the Datasets page of the docs. */
export type DatasetDocs = { overview: string; setUp: string; approve: string; status: string; failed: string };
