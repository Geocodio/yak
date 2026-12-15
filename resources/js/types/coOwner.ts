/** Mirrors the `Panel` shape in app/Http/Resources/CoOwnerPanelData.php. */
export type CoOwnerStatus = 'pending' | 'approved' | 'changes_requested' | 'rejected' | 'withdrawn' | 'expired' | 'superseded';

export type CoOwnerArea = {
    name: string;
    risk: string;
    rationale: string;
    files: { path: string; status: string }[];
};

export type CoOwnerAttempt = { entry: string; kind: string; outcome: string };

export type CoOwnerViewer = {
    isRequester: boolean;
    isLinked: boolean;
    login: string | null;
    /** A placeholder once the request is resolved. */
    access: 'write' | 'read' | 'unlinked' | 'error' | 'checking';
};

export type CoOwnerLinkError = {
    kind: 'taken' | 'failed';
    code: string | null;
    ownerName: string | null;
    ownerLogin: string | null;
};

export type CoOwnerData = {
    id: number;
    status: CoOwnerStatus;
    heldAt: string;
    expiresAt: string;
    decidedAt: string | null;
    decidedBy: string | null;
    feedback: string | null;
    repoName: string;
    branch: string | null;
    compareUrl: string;
    prUrl: string | null;
    areas: CoOwnerArea[];
    holdReasons: string[];
    stat: { additions: number; deletions: number; files: number };
    asked: string[];
    attempts: CoOwnerAttempt[];
    fallbackOwner: string | null;
    viewer: CoOwnerViewer;
    connectUrl: string;
    requesterName: string;
    linkError: CoOwnerLinkError | null;
    /** Thread page only: false when the viewer cannot drive the thread, so the panel shows no decision controls. */
    canDecide?: boolean;
    /** Thread page only: whether the viewer is one of the asked people. */
    viewerIsAsked?: boolean;
};

/** `errors.coOwner` after a refused decision. */
export type CoOwnerDecisionError = { reason: string; status: number | null; message: string };

/** Mirrors the `Notice` shape in app/Http/Resources/EarlyWarningData.php. */
export type EarlyWarningData = {
    areas: { name: string; risk: string }[];
    state: 'shown' | 'tagged' | 'declined';
    taggedName: string | null;
    fallbackName: string | null;
    repoName: string;
    canPick: boolean;
};

/** An entry of the deferred `earlyWarningCandidates` prop, sent to the requester only. */
export type EarlyWarningCandidate = { id: number; name: string };

/** `errors.earlyWarning` after a refused pick or decline. */
export type EarlyWarningError = { reason: string; message: string };
