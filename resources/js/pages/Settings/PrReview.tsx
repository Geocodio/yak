import { Head, router, useForm } from '@inertiajs/react';
import { Button } from '@geocodio/console-ui';
import type { ReactNode } from 'react';
import { Card } from '@/components/accounts/AccountsSection';
import { DeepReviewFields } from '@/components/settings/DeepReviewFields';
import { AppLayout } from '@/layouts/AppLayout';
import { SettingsLayout } from '@/layouts/SettingsLayout';
import prReview from '@/routes/settings/pr-review';
import type { PageProps } from '@/types/shared';
import type { DeepReviewLayer, DeepReviewSettingsProps } from '@/types/reviewSettings';

type Props = PageProps<{ deepReview: DeepReviewSettingsProps }>;

export default function PrReview({ deepReview }: Props) {
    const form = useForm<{ layer: DeepReviewLayer }>({ layer: deepReview.global });
    const hasSaved = Object.keys(deepReview.overrides).length > 0;

    return (
        <>
            <Head title="Review rules" />
            <form
                className="flex flex-col gap-4 text-[13px]"
                onSubmit={(event) => {
                    event.preventDefault();
                    form.transform((data) => data.layer);
                    form.put(prReview.update.url(), { preserveScroll: true, onSuccess: () => form.setDefaults() });
                }}
            >
                <h3 className="text-[14px] font-semibold">Deep review</h3>
                <Card className="p-4">
                    <DeepReviewFields data={deepReview} mode="global" layer={form.data.layer} onChange={(layer) => form.setData('layer', layer)} />
                </Card>
                {Object.keys(form.errors).length > 0 && (
                    <p role="alert" className="text-[12px] text-fail" data-testid="pr-review-errors">
                        {Object.values(form.errors).join(' ')}
                    </p>
                )}
                <div className="flex items-center gap-2">
                    <Button type="submit" variant="primary" pending={form.processing} pendingLabel="Saving…" disabled={!form.isDirty} data-testid="pr-review-save">
                        Save
                    </Button>
                    {hasSaved && (
                        <Button variant="tertiary" data-testid="pr-review-reset-all" onClick={() => router.post(prReview.reset.url(), {}, { preserveScroll: true })}>
                            Reset to the defaults
                        </Button>
                    )}
                </div>
            </form>
        </>
    );
}

PrReview.layout = (page: ReactNode) => <AppLayout><SettingsLayout slug="pr-review">{page}</SettingsLayout></AppLayout>;
