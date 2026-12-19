/** Mirrors `App\Services\DeepReview\DeepReviewSettings` and `App\Http\Resources\DeepReviewSettingsData`. */
export type SpecialistSettings = { model: string; runs: number; repeat_on_critical: boolean; enabled: boolean };

export type DeepReviewValues = {
    large_change_lines: number;
    max_account_usage: number;
    risk_trigger: boolean;
    specialists: Record<string, SpecialistSettings>;
};

/** A saved layer: only the values that differ from the one below, every key optional. */
export type DeepReviewLayer = {
    large_change_lines?: number;
    max_account_usage?: number;
    risk_trigger?: boolean;
    specialists?: Record<string, Partial<SpecialistSettings>>;
};

export type DeepReviewSettingsProps = {
    defaults: DeepReviewValues;
    global: DeepReviewValues;
    overrides: DeepReviewLayer;
    specialists: { name: string; isOptional: boolean }[];
    models: { value: string; label: string }[];
};
