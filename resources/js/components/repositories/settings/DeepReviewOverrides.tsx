import { useForm } from '@inertiajs/react';
import { Button } from '@geocodio/console-ui';
import { DeepReviewFields } from '@/components/settings/DeepReviewFields';
import { SettingsCard } from '@/components/repositories/settings/SettingsCard';
import repos from '@/routes/repos';
import type { DeepReviewLayer, DeepReviewSettingsProps } from '@/types/reviewSettings';

/** The deep review values this repository overrides; everything else follows Settings › Review rules. */
export function DeepReviewOverrides({ slug, deepReview, canManage }: { slug: string; deepReview: DeepReviewSettingsProps; canManage: boolean }) {
    const form = useForm<{ layer: DeepReviewLayer }>({ layer: deepReview.overrides });

    return (
        <SettingsCard title="Deep review" description="Anything you change here applies to this repository only. The rest follows the values in Settings › Review rules." testId="deep-review-overrides">
            <fieldset disabled={!canManage} className="m-0 min-w-0 border-0 p-0">
                <DeepReviewFields data={deepReview} mode="repository" layer={form.data.layer} onChange={(layer) => form.setData('layer', layer)} />
            </fieldset>
            {canManage && (
                <div className="mt-4 flex items-center gap-2">
                    <Button
                        variant="primary"
                        pending={form.processing}
                        pendingLabel="Saving…"
                        disabled={!form.isDirty}
                        data-testid="deep-overrides-save"
                        onClick={() => {
                            form.transform((data) => data.layer);
                            form.put(repos.reviewDeep.update.url(slug), { preserveScroll: true, onSuccess: () => form.setDefaults() });
                        }}
                    >
                        Save overrides
                    </Button>
                    {form.isDirty && (
                        <Button variant="tertiary" onClick={() => form.reset()}>
                            Discard
                        </Button>
                    )}
                </div>
            )}
        </SettingsCard>
    );
}
