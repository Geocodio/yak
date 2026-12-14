export type DeviceKind = 'computer' | 'phone' | 'mac';

export type DeviceApprovalState = 'enter' | 'enter-error' | 'confirm' | 'approved' | 'denied' | 'expired';

/** Mirrors the array shape documented on App\Http\Resources\DeviceApprovalData. */
export type DeviceApproval = {
    state: DeviceApprovalState;
    code: string | null;
    name: string | null;
    kind: DeviceKind;
    model: string | null;
    app_version: string | null;
    os: string | null;
    arch: 'arm64' | 'x86_64' | null;
    cli_version: string | null;
    requested_at: string | null;
    email: string;
    /** True when the page was opened from the Mac app, which cannot approve a device. */
    isDesktopSession: boolean;
};

/** Mirrors the array shape documented on App\Http\Resources\DeviceData. */
export type Device = {
    id: number;
    name: string;
    kind: DeviceKind;
    model: string | null;
    app_version: string | null;
    os: string | null;
    arch: string | null;
    cli_version: string | null;
    paired_at: string;
    last_seen_at: string | null;
    is_stale: boolean;
    stale_days: number | null;
    last_teleport: { thread_id: string; title: string; at: string } | null;
    owned_threads: { id: string; title: string }[];
};

/** Mirrors the JSON returned by DevicePairingCodeController::store. */
export type PairingCode = { id: string; qrPayload: string; qrSvg: string; expiresAt: string; expiresInSeconds: number };

/** Mirrors the JSON returned by DevicePairingCodeController::show. */
export type PairingState = { state: 'waiting' | 'paired' | 'expired'; device: Device | null };
