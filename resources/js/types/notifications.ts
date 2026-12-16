export type PushEventKey = 'needs_you' | 'turn_finished' | 'stack_usage' | 'pull_request' | 'request_started' | 'mention' | 'decision' | 'review_for_you' | 'ready_to_merge' | 'merged' | 'collecting_dust';

/** Mirrors the array shape documented on App\Http\Resources\NotificationSettingsData. */
export type PushDevice = {
    id: number;
    label: string | null;
    userAgent: string | null;
    isEnabled: boolean;
    lastUsedAt: string | null;
    lastError: string | null;
    isCurrent: boolean;
};

export type NotificationSettings = {
    events: Record<PushEventKey, boolean>;
    devices: PushDevice[];
    vapidPublicKey: string | null;
    isIosSupported: boolean;
    /** Quiet days before a thread collects dust; 0 is off. Absent from an older server. */
    dustAfterDays?: number;
};
