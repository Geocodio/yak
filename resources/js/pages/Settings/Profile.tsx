import { Head, useForm } from '@inertiajs/react';
import { Button, Dialog, Field, TextInput, Toggle } from '@geocodio/console-ui';
import { Lock, Users } from 'lucide-react';
import { useState, type ReactNode } from 'react';
import { Segmented } from '@/components/connections/Segmented';
import { EmailToYakCard } from '@/components/settings/EmailToYakCard';
import { GitHubAccountCard } from '@/components/settings/GitHubAccountCard';
import { useRouterAction } from '@/lib/useRouterAction';
import { AppLayout } from '@/layouts/AppLayout';
import { SettingsLayout } from '@/layouts/SettingsLayout';
import { destroy } from '@/routes/account';
import { update } from '@/routes/profile';
import { update as updateDefaultThreadVisibility } from '@/routes/profile/default-thread-visibility';
import { update as updateDirectMessages } from '@/routes/profile/direct-messages';
import { resend } from '@/routes/verification';
import type { PageProps } from '@/types/shared';
import type { ProfileData } from '@/types/settings';

type Props = PageProps<{ profile: ProfileData }>;

function Card({ id, children, className }: { id?: string; children: ReactNode; className?: string }) {
    return <div id={id} className={`rounded-card border border-hair bg-panel p-4 shadow-card ${className ?? ''}`}>{children}</div>;
}

function DeleteAccountDialog({ open, onOpenChange }: { open: boolean; onOpenChange: (open: boolean) => void }) {
    const form = useForm({ password: '' });

    const submit = () => {
        form.delete(destroy.url(), {
            onSuccess: () => onOpenChange(false),
        });
    };

    return (
        <Dialog
            open={open}
            onOpenChange={onOpenChange}
            title="Are you sure you want to delete your account?"
            description="Once your account is deleted, all of its resources and data will be permanently deleted. Please enter your password to confirm you would like to permanently delete your account."
            footer={
                <div className="flex justify-end gap-2">
                    <Button onClick={() => onOpenChange(false)}>Cancel</Button>
                    <Button variant="destructive" pending={form.processing} onClick={submit}>
                        Delete account
                    </Button>
                </div>
            }
        >
            <Field label="Password" error={form.errors.password}>
                <TextInput type="password" value={form.data.password} onChange={(e) => form.setData('password', e.target.value)} autoFocus />
            </Field>
        </Dialog>
    );
}

export default function Profile({ profile, isDesktopSession }: Props) {
    const action = useRouterAction();
    const form = useForm({ name: profile.name, email: profile.email });
    const [confirmOpen, setConfirmOpen] = useState(false);

    const submit = () => {
        form.patch(update.url(), { preserveScroll: true });
    };

    const toggleDirectMessages = (checked: boolean) => {
        action.run('direct-messages', 'patch', updateDirectMessages.url(), { directMessagesEnabled: checked });
    };

    return (
        <>
            <Head title="Profile settings" />

            <div className="flex flex-col gap-4">
                <Card className="flex flex-col gap-4">
                    <Field label="Name" error={form.errors.name}>
                        <TextInput value={form.data.name} onChange={(e) => form.setData('name', e.target.value)} autoFocus autoComplete="name" />
                    </Field>
                    <Field label="Email" error={form.errors.email}>
                        <TextInput type="email" value={form.data.email} onChange={(e) => form.setData('email', e.target.value)} autoComplete="email" readOnly={isDesktopSession} />
                    </Field>
                    {profile.hasUnverifiedEmail && (
                        <p className="text-[12px] text-muted">
                            Your email address is unverified.{' '}
                            <button
                                type="button"
                                className="cursor-pointer underline disabled:cursor-default disabled:no-underline disabled:opacity-60"
                                disabled={action.isPending('resend')}
                                onClick={() => action.run('resend', 'post', resend.url())}
                            >
                                {action.isPending('resend') ? 'Sending…' : 'Click here to re-send the verification email.'}
                            </button>
                        </p>
                    )}
                    <div className="flex items-center justify-end border-t border-hair pt-3">
                        <Button variant="primary" pending={form.processing} onClick={submit}>
                            Save
                        </Button>
                    </div>
                </Card>
                <Card id="profile-slack" className="flex flex-wrap items-start justify-between gap-x-6 gap-y-2">
                    <div className="max-w-md">
                        <div className="text-[13px] font-medium">Slack direct messages</div>
                        <div className="mt-0.5 text-[12px] text-muted">
                            Yak messages you in Slack when a task you started needs an answer, has a PR ready, or failed. Mentions in Slack threads
                            are not affected.
                        </div>
                    </div>
                    <Toggle
                        checked={profile.directMessagesEnabled}
                        onCheckedChange={toggleDirectMessages}
                        label="Slack direct messages"
                        data-testid="direct-messages-toggle"
                    />
                </Card>
                <Card id="profile-new-threads" className="flex flex-wrap items-start justify-between gap-x-6 gap-y-2">
                    <div className="max-w-md">
                        <div className="text-[13px] font-medium">New threads start as</div>
                        <div className="mt-0.5 text-[12px] text-muted" data-testid="default-thread-visibility-line">
                            {profile.defaultThreadVisibility === 'private'
                                ? 'Only you see threads you start until you share them.'
                                : 'Everyone on the team can see and join threads you start.'}{' '}
                            You can change this for each thread when you start it.
                        </div>
                    </div>
                    <Segmented
                        label="New threads start as"
                        value={profile.defaultThreadVisibility}
                        disabled={action.isPending('default-thread-visibility')}
                        options={[
                            { value: 'team', label: 'Team', icon: <Users size={14} aria-hidden="true" /> },
                            { value: 'private', label: 'Only me', icon: <Lock size={14} aria-hidden="true" /> },
                        ]}
                        onChange={(value) => action.run('default-thread-visibility', 'patch', updateDefaultThreadVisibility.url(), { defaultThreadVisibility: value })}
                    />
                </Card>
                {profile.emailToYak && <div id="profile-email-to-yak"><EmailToYakCard signInEmail={profile.email} emailToYak={profile.emailToYak} isDesktopSession={isDesktopSession} /></div>}
                <div id="profile-github"><GitHubAccountCard github={profile.github} isDesktopSession={isDesktopSession} /></div>
                <Card id="profile-delete" className="flex flex-wrap items-center justify-between gap-y-2 border-fail/30">
                    <div>
                        <div className="text-[13px] font-medium">Delete account</div>
                        <div className="text-[12px] text-muted">Delete your account and all of its resources</div>
                    </div>
                    <Button variant="destructive" onClick={() => setConfirmOpen(true)}>
                        Delete account
                    </Button>
                </Card>
            </div>

            <DeleteAccountDialog open={confirmOpen} onOpenChange={setConfirmOpen} />
        </>
    );
}

Profile.layout = (page: ReactNode) => <AppLayout><SettingsLayout slug="profile">{page}</SettingsLayout></AppLayout>;
