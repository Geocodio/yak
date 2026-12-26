import type { ActionRun } from '@/types/async';

/** What Yak read of the viewer's 1Password vault: names only. Mirrors App\Http\Resources\ThreadSecretsData. */
export type SecretVault = {
    state: 'loading' | 'ready' | 'failed';
    name: string;
    error: string | null;
    items: { id: string; title: string }[];
    /** The item Yak suggests or the person picked. */
    item: { id: string; title: string } | null;
    fieldsState: 'loading' | 'ready' | 'failed';
    /** The ones that hold a secret come first. */
    fields: { id: string; label: string; isSecret: boolean }[];
    /** The field Yak suggests for the key, and for each variable that comes along. */
    fieldId: string | null;
    also: { variable: string; fieldId: string | null }[];
};

/** A card that asks one person for a key. */
export type SecretRequest = {
    id: number;
    label: string;
    /** Completes "To …". */
    reason: string;
    personName: string | null;
    isForViewer: boolean;
    variable: string;
    /** More variables from the same item, such as an account id. Claude sees their values. */
    also: string[];
    /** The websites the key may go to; empty when Claude must see it. */
    hosts: string[];
    visibleBecause: string | null;
    isPublicRepo: boolean;
    hasBrokenVault: boolean;
    /** Null for everybody but the asked person, and without a working vault. */
    vault: SecretVault | null;
    run: ActionRun | null;
};

/** A key the thread has now. */
export type SharedSecret = {
    id: number;
    label: string;
    variable: string;
    isHidden: boolean;
    hosts: string[];
    isForPersonOnly: boolean;
    personName: string | null;
    at: string;
    canRemove: boolean;
};
