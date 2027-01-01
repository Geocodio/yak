export type AccountKind = 'setup_token' | 'api_key';
export type AccountStatus = 'active' | 'invalid' | 'expired' | 'checking';
export type AccountIconName =
    | 'briefcase' | 'user' | 'home' | 'building' | 'flask' | 'code' | 'rocket' | 'zap'
    | 'sparkles' | 'shield' | 'bot' | 'terminal' | 'globe' | 'coffee' | 'school' | 'heart';
export type AccountColorName = 'violet' | 'blue' | 'teal' | 'green' | 'amber' | 'plum' | 'slate';

export type EffortLevel = 'low' | 'medium' | 'high' | 'xhigh' | 'max';

export type Appearance = { icon: AccountIconName; color: AccountColorName };

/** Mirrors the array shape documented on App\Http\Resources\ClaudeAccountData. */
export type ClaudeAccount = Appearance & {
    id: number;
    name: string;
    kind: AccountKind;
    isSystem: boolean;
    isDefault: boolean;
    defaultModel: string | null;
    defaultEffort: string | null;
    maxConcurrentTurns: number;
    maxConcurrentDeepReviews: number;
    status: AccountStatus;
    validatedAt: string | null;
    expiresAt: string | null;
    expiresSoon: boolean;
    lastUsedAt: string | null;
    lastError: string | null;
    routes: { repo: string; work: TeamWork }[];
};

/** The subset an account picker needs; matches App\Http\Resources\AccountPickerData accounts. */
export type PickerAccount = Appearance & Pick<ClaudeAccount, 'id' | 'name' | 'kind' | 'isSystem' | 'isDefault' | 'defaultModel' | 'defaultEffort' | 'status'> & {
    usable?: boolean;
    /** Null without a recent reading, or when the account has no such limit. */
    fiveHour: RouteMeter | null;
    weekly: RouteMeter | null;
};

export type AccountPickerProps = {
    /** The selected account id, or the empty string for "use the default". */
    value: string;
    accounts: PickerAccount[];
    onChange: (id: string) => void;
    disabled?: boolean;
    label: string;
    className?: string;
    defaultLabel?: string;
    defaultAccount?: PickerAccount;
    /** `chip` is the raised composer chip with the account's mark and a Default tag. */
    variant?: 'plain' | 'chip';
};

/** One model family in a picker: `latest` is the family alias, `older` are exact ids newest first. Mirrors App\Services\ClaudeAccounts\ClaudeModelCatalog::families(). */
export type ModelFamily = {
    family: string;
    latest: { value: string; label: string; description: string; efforts: EffortLevel[] };
    older: { value: string; label: string; efforts: EffortLevel[] }[];
};

/** The work an admin routes for the whole team. `threads` are the ones each person starts. */
export type TeamWork = 'reviews' | 'observations' | 'setup';
export type RoutedWork = TeamWork | 'threads';

/** `accountId` runs the work; `routeId` is the choice made in this very row, null when it follows the other rows. */
export type RouteCell = { accountId: number | null; routeId: number | null };
export type RouteCells = Record<RoutedWork, RouteCell>;

export type RouteMeter = { percent: number; resetsAt: string };

export type RoutedAccount = Appearance & {
    id: number;
    name: string;
    isShared: boolean;
    isMine: boolean;
    canManage: boolean;
    usable: boolean;
    fiveHour: RouteMeter | null;
    weekly: RouteMeter | null;
    stop: { reason: 'limit' | 'secret'; window: 'five_hour' | 'seven_day' | null; resetsAt: string | null } | null;
    standIn: { accountId: number; until: string } | null;
    stoppedReviews: { repo: string; number: number }[];
    /** Threads blocked at the limit of this account; 0 for one this person does not manage. */
    waitingThreads: number;
};

export type RoutedRepository = { slug: string; cells: RouteCells; costs: Record<TeamWork, number> };

/** Mirrors the array shape documented on App\Http\Resources\ClaudeAccountRoutesData. */
export type Routing = {
    accounts: RoutedAccount[];
    defaults: RouteCells;
    repositories: RoutedRepository[];
    sharedAccountId: number | null;
    /** The account, shared or an admin's own, that takes team work while another waits for its limit; null while that is off. */
    fallbackAccountId: number | null;
    canRouteTeamWork: boolean;
};
