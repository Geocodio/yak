import { useForm } from '@inertiajs/react';
import { Button, TextInput, Toggle } from '@geocodio/console-ui';
import { Card } from '@/components/accounts/AccountsSection';
import { Segmented } from '@/components/connections/Segmented';
import { update } from '@/routes/settings/digest';
import { DIGEST_CHANNELS, isClockTime } from './limits';
import { homeZone } from './schedule';

export type DigestValues = { isEnabled: boolean; sendAt: string; channel: 'slack' | 'email'; timezone: string | null };

/** When and where one person gets the daily digest of their automations. Everybody sees it; it is theirs alone. */
export function DigestSettings({ digest }: { digest: DigestValues }) {
    const form = useForm({ is_enabled: digest.isEnabled, send_at: digest.sendAt, channel: digest.channel });
    const isTimeValid = isClockTime(form.data.send_at);
    const channel = DIGEST_CHANNELS.find((option) => option.value === form.data.channel);

    return (
        <section aria-labelledby="digest-heading" className="flex flex-col gap-2" data-testid="digest-settings">
            <h3 id="digest-heading" className="text-[14px] font-semibold">Your daily digest</h3>
            <p className="text-[12.5px] text-muted">One message a day by Slack or email, with a count of what needs you, what happened and which runs were quiet. In Yak, the number on Automations shows what needs you.</p>
            <form
                onSubmit={(event) => {
                    event.preventDefault();
                    form.transform((data) => ({ ...data, timezone: digest.timezone ?? homeZone() }));
                    form.put(update.url(), { preserveScroll: true, onSuccess: () => form.setDefaults() });
                }}
            >
                <Card className="divide-y divide-hair overflow-hidden">
                    <div className="flex items-center justify-between gap-4 px-3.5 py-3">
                        <div className="min-w-0">
                            <div className="font-medium">Send me the digest</div>
                            <div className="text-[12px] text-muted">{form.data.is_enabled ? 'Sent once a day, when something happened or waits for you.' : 'You still get a notice for a question or a pause, right away.'}</div>
                        </div>
                        <Toggle checked={form.data.is_enabled} onCheckedChange={(isOn) => form.setData('is_enabled', isOn)} label="Send me the digest" />
                    </div>
                    <div className="grid gap-3 px-3.5 py-3 transition-opacity duration-150 motion-reduce:transition-none aria-disabled:opacity-50" aria-disabled={!form.data.is_enabled || undefined}>
                        <div className="flex flex-wrap items-center justify-between gap-x-4 gap-y-1.5">
                            <label htmlFor="digest-time" className="font-medium">At</label>
                            <span className="flex items-center gap-2">
                                <TextInput id="digest-time" type="time" value={form.data.send_at} disabled={!form.data.is_enabled} onChange={(event) => form.setData('send_at', event.target.value)} aria-invalid={!isTimeValid || undefined} className="w-[110px]" data-testid="digest-time" />
                                <span className="text-[12px] text-muted">{(digest.timezone ?? homeZone()).replaceAll('_', ' ')}</span>
                            </span>
                        </div>
                        <div className="flex flex-wrap items-center justify-between gap-x-4 gap-y-1.5">
                            <span className="font-medium">Through</span>
                            <Segmented label="Send the digest through" value={form.data.channel} disabled={!form.data.is_enabled} options={DIGEST_CHANNELS.map((option) => ({ value: option.value, label: option.label }))} onChange={(value) => form.setData('channel', value)} />
                        </div>
                        {channel !== undefined && <p className="text-[12px] text-muted" aria-live="polite">{channel.help}</p>}
                    </div>
                    {Object.values(form.errors)[0] !== undefined && <p role="alert" className="px-3.5 py-2.5 text-[12.5px] text-fail">{Object.values(form.errors)[0]}</p>}
                </Card>
                <div className="mt-3"><Button type="submit" variant="primary" pending={form.processing} disabled={!form.isDirty || !isTimeValid} data-testid="digest-save">Save digest</Button></div>
            </form>
        </section>
    );
}
