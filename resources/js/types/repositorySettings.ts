import type { SentryPolicyValues } from '@/types/automations';
import type { RepositoryDetail } from '@/types/repositories';
export type ApprovalHeaderMode = 'off' | 'shadow' | 'enforce';

export type SettingsSectionSlug = 'general' | 'review' | 'approvals' | 'previews' | 'sandbox' | 'dataset' | 'runs' | 'accounts' | 'danger';

/** Mirrors RepositorySettingsData::header(). */
export type RepositorySettingsHeader = {
    id: number;
    slug: string;
    name: string;
    githubUrl: string | null;
    /** Yak applies the limits of a public repo: GitHub says public, or Yak does not know yet. */
    isPublic: boolean;
    isVisibilityUnknown: boolean;
    isActive: boolean;
    /** Only admins change a repository; everyone else reads the settings. */
    canEdit: boolean;
    prReviewEnabled: boolean;
    deploymentsEnabled: boolean;
    /** Its dataset waits for an admin. False for people who are no admin of Yak. */
    needsDatasetApproval: boolean;
    approval: { level: 1 | 2 | 3 | 4 | 5; mode: ApprovalHeaderMode };
    configDocsUrl: string;
    sections: { slug: SettingsSectionSlug; label: string; url: string }[];
};

/** Mirrors the section props documented on RepositorySettingsData. */
export type GeneralRepository = Pick<
    RepositoryDetail,
    | 'slug' | 'name' | 'description' | 'agentInstructions' | 'gitUrl' | 'path' | 'defaultBranch' | 'publicSiteUrl' | 'isActive' | 'isDefault'
    | 'defaultResponsibleUserId' | 'ciSystem' | 'sentryProjects' | 'sentryPolicy' | 'prReviewEnabled' | 'githubFullName' | 'githubUrl' | 'githubNameDiverged'
>;

/** The Sentry props of the general section, next to `repository.sentryPolicy`. */
export type GeneralSentryProps = {
    sentryDefaults: SentryPolicyValues;
    sentryAlerts: { projectSlug: string; status: 'pending' | 'active' | 'failed' | 'disabled'; error: string | null }[];
    /** `waiting` is null: Yak does not ask Sentry while it builds the page. */
    sentryToday: { started: number; waiting: number | null };
};

export type ReviewRepository = Pick<RepositoryDetail, 'slug' | 'defaultBranch' | 'prReviewEnabled' | 'pathExcludes'>;

export type PreviewsRepository = Pick<RepositoryDetail, 'slug' | 'deploymentsEnabled' | 'previewRepairEnabled'> & {
    previewNotesPolicyRewriteEnabled?: boolean;
};
