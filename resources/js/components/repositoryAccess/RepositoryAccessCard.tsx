import { Link, router, usePage } from '@inertiajs/react';
import { Button, cn } from '@geocodio/console-ui';
import { IconBrandGithub } from '@tabler/icons-react';
import { Check, CircleAlert, FolderSearch, Laptop, Loader2, Plus, RefreshCw, Wrench } from 'lucide-react';
import { useId, useState, type ReactNode } from 'react';
import { YakMark } from '@/components/brand/YakMark';
import { useDocsUrl } from '@/lib/docsUrl';
import type { AccessView } from '@/repositoryAccess/accessView';
import { CHECK_RUN, viewInApp } from '@/repositoryAccess/accessView';
import { create as addRepository } from '@/routes/repos';
import { check as checkAccess } from '@/routes/repository-access';
import { connect } from '@/routes/settings/github';
import type { SharedProps } from '@/types/shared';

type Props = {
    view: AccessView;
    /** Offers to go on without a repository, where a thread can start that way. */
    onStartWithoutRepository?: () => void;
    /** Closes the dialog that holds the card. */
    onDismiss?: () => void;
    className?: string;
};

/** A full page navigation: the route goes on to GitHub, and GitHub comes back to this page. */
function startConnecting(): void {
    window.location.assign(connect.url({ query: { return: window.location.pathname + window.location.search } }));
}

/** GitHub and Yak side by side; the line between them moves while the two get connected. */
function ConnectMark({ state }: { state: 'idle' | 'connecting' | 'problem' }) {
    return (
        <div className="mb-5 flex items-center justify-center" aria-hidden="true">
            <span className="grid size-12 place-items-center rounded-card border border-hair bg-app text-body"><IconBrandGithub size={24} stroke={1.7} /></span>
            <span className={cn('access-link', state === 'connecting' && 'access-link-moving', state === 'problem' && 'access-link-broken')} />
            <span className="grid size-12 place-items-center rounded-card border border-hair bg-app"><YakMark className="size-8" /></span>
        </div>
    );
}

function StateIcon({ children, tone = 'neutral' }: { children: ReactNode; tone?: 'neutral' | 'warn' }) {
    return <span className={cn('mx-auto mb-4 grid size-11 place-items-center rounded-pill', tone === 'warn' ? 'bg-warn-soft text-warn' : 'bg-brand-soft text-brand')} aria-hidden="true">{children}</span>;
}

/**
 * What stands between a person and their repositories, with the one thing to do about it. For somebody new it is the
 * first thing Yak says, so it explains why Yak asks and what GitHub will say. It replaces the content it blocks, and the
 * page behind it changes by itself once the reason is gone.
 */
export function RepositoryAccessCard({ view: reason, onStartWithoutRepository, onDismiss, className }: Props) {
    const titleId = useId();
    const { userActionRuns, isDesktopSession } = usePage<SharedProps>().props;
    const view = isDesktopSession ? viewInApp(reason) : reason;
    const [isLeaving, setIsLeaving] = useState(false);
    const [isSending, setIsSending] = useState(false);
    const installDocs = useDocsUrl('channels/#user-sign-in-with-github');
    const checkRun = userActionRuns?.[CHECK_RUN];
    const isChecking = isSending || checkRun?.status === 'pending';
    const hasChecked = checkRun?.status === 'done' && !isChecking;
    const hasCheckFailed = checkRun?.status === 'failed' && !isChecking;

    const connectButton = (label: string) => (
        <Button
            variant="primary"
            icon={<IconBrandGithub size={16} stroke={1.8} aria-hidden="true" />}
            pending={isLeaving}
            pendingLabel="Opening GitHub…"
            onClick={() => {
                setIsLeaving(true);
                startConnecting();
            }}
            data-testid="access-connect"
        >
            {isLeaving ? 'Opening GitHub…' : label}
        </Button>
    );
    const checkButton = (
        <Button
            icon={<RefreshCw size={14} aria-hidden="true" />}
            pending={isChecking}
            pendingLabel="Asking GitHub…"
            disabled={isChecking}
            onClick={() => router.post(checkAccess.url(), {}, { preserveScroll: true, preserveState: true, onStart: () => setIsSending(true), onFinish: () => setIsSending(false) })}
            data-testid="access-check"
        >
            {isChecking ? 'Asking GitHub…' : 'Check again'}
        </Button>
    );

    const content: { mark: ReactNode; title: string; text: ReactNode; actions?: ReactNode; note?: ReactNode } = (() => {
        switch (view.kind) {
            case 'connect':
                return {
                    mark: <ConnectMark state="idle" />,
                    title: 'Connect your GitHub account',
                    text: 'Yak works in the repositories that you can open on GitHub, so it has to know who you are there.',
                    actions: connectButton('Connect GitHub'),
                    note: <ConnectFacts />,
                };
            case 'reconnect':
                return {
                    mark: <ConnectMark state="problem" />,
                    title: 'Connect GitHub once more',
                    text: 'Your last sign-in ran out. Yak needs a new one to see which repositories you administer.',
                    actions: connectButton('Connect GitHub'),
                };
            case 'connecting':
                return {
                    mark: <ConnectMark state="connecting" />,
                    title: 'Connecting your account',
                    text: `${view.step ?? 'Looking up your repositories'}. This takes a few seconds.`,
                };
            case 'cancelled':
                return {
                    mark: <ConnectMark state="problem" />,
                    title: 'You are not connected yet',
                    text: 'You came back from GitHub without finishing. Yak saved nothing. Try again whenever you like.',
                    actions: connectButton('Connect GitHub'),
                    note: <ConnectFacts />,
                };
            case 'failed':
                return {
                    mark: <ConnectMark state="problem" />,
                    title: 'GitHub did not connect',
                    text: `${view.message.replace(/ Try again\.$/, '')} Nothing was saved.`,
                    actions: connectButton('Try again'),
                };
            case 'taken':
                return {
                    mark: <ConnectMark state="problem" />,
                    title: `${view.login} belongs to ${view.name}`,
                    text: `A GitHub account can belong to one person in Yak. Sign in to GitHub with your own account and try again, or ask ${view.name.split(' ')[0]} to disconnect it in Settings.`,
                    actions: connectButton('Use another account'),
                };
            case 'sign_in_missing':
                return {
                    mark: <StateIcon tone="warn"><Wrench size={20} /></StateIcon>,
                    title: 'GitHub sign-in is not set up yet',
                    text: 'Yak shows people the repositories that they can open on GitHub. An admin has to finish the setup of the GitHub App before anyone can connect.',
                    actions: <a href={installDocs} target="_blank" rel="noreferrer" className="text-[13px] font-medium text-accent-text hover:underline">How to set it up</a>,
                };
            case 'use_browser':
                return {
                    mark: <StateIcon><Laptop size={20} /></StateIcon>,
                    title: 'Connect GitHub in your browser',
                    text: 'The Yak app cannot connect accounts. Open Yak in your browser, connect GitHub there, and come back. Your repositories then show up here.',
                };
            case 'reading':
                return {
                    mark: <StateIcon><Loader2 size={20} className="animate-spin motion-reduce:animate-none" /></StateIcon>,
                    title: 'Looking up your repositories',
                    text: 'Yak asks GitHub what you can open. This takes a few seconds, and only happens once.',
                };
            case 'unreachable':
                return {
                    mark: <StateIcon tone="warn"><CircleAlert size={20} /></StateIcon>,
                    title: 'GitHub does not answer',
                    text: 'Yak cannot check which repositories are yours, so it shows none. It keeps trying, and this page updates by itself.',
                    actions: checkButton,
                    note: hasCheckFailed ? <p role="status">Yak just asked again, and GitHub still does not answer.</p> : undefined,
                };
            case 'empty':
                return {
                    mark: <StateIcon><FolderSearch size={20} /></StateIcon>,
                    title: 'None of your repositories are on Yak yet',
                    text: (
                        <>
                            You are connected as <span className="font-medium text-body">{view.login}</span>. Add a repository that you administer on GitHub, or ask for access to one that your team uses here.
                        </>
                    ),
                    actions: (
                        <>
                            <Link href={addRepository.url()} data-testid="access-add-repository">
                                <Button variant="primary" icon={<Plus size={14} aria-hidden="true" />} tabIndex={-1}>Add a repository</Button>
                            </Link>
                            {checkButton}
                        </>
                    ),
                    note: hasCheckFailed ? (
                        <p role="status" className="flex items-center justify-center gap-1.5 text-warn"><CircleAlert size={14} className="shrink-0" aria-hidden="true" />{checkRun?.message ?? 'The check did not finish. Try again.'}</p>
                    ) : hasChecked ? (
                        <p role="status">GitHub gives {view.login} no access to a repository on Yak. New access can take a minute to arrive.</p>
                    ) : undefined,
                };
        }
    })();

    return (
        <section
            aria-labelledby={titleId}
            className={cn('access-card mx-auto w-full max-w-[460px] rounded-card border border-hair bg-panel px-6 py-8 text-center shadow-card max-sm:px-5', className)}
            data-testid="repository-access"
            data-view={view.kind}
        >
            {/* Each state enters on its own, and is read out when it replaces the last one. */}
            <div key={view.kind} className="access-card-state" aria-live="polite">
                {content.mark}
                <h2 id={titleId} className="text-balance text-[18px] font-semibold tracking-[-0.01em] text-body">{content.title}</h2>
                <p className="mx-auto mt-2 max-w-[42ch] text-pretty text-[13.5px] leading-[1.55] text-muted">{content.text}</p>
                {content.actions !== undefined && <div className="mt-5 flex flex-wrap items-center justify-center gap-2 max-sm:[&_button]:h-11">{content.actions}</div>}
                {content.note !== undefined && <div className="mt-5 text-[12.5px] leading-normal text-muted">{content.note}</div>}
            </div>
            {(onStartWithoutRepository !== undefined || onDismiss !== undefined) && view.kind !== 'connecting' && (
                <div className="mt-6 flex flex-wrap items-center justify-center gap-x-4 gap-y-1 border-t border-hair pt-4 text-[13px]">
                    {onStartWithoutRepository !== undefined && (
                        <button type="button" onClick={onStartWithoutRepository} className="cursor-pointer rounded-control px-2 py-1.5 font-medium text-muted hover:text-body" data-testid="access-without-repository">
                            Start without a repository
                        </button>
                    )}
                    {onDismiss !== undefined && (
                        <button type="button" onClick={onDismiss} className="cursor-pointer rounded-control px-2 py-1.5 font-medium text-muted hover:text-body" data-testid="new-thread-not-now">
                            Not now
                        </button>
                    )}
                </div>
            )}
        </section>
    );
}

/** What connecting does and does not do, for the moment GitHub asks for more than people expect. */
function ConnectFacts() {
    return (
        <>
            <ul className="mx-auto flex max-w-[46ch] flex-col gap-1.5 text-left">
                {[
                    'You see the repositories that you can open on GitHub, and their threads.',
                    'Pull requests that you ask for open under your name.',
                    'GitHub says that Yak can “act on your behalf”. That never goes further than your own access.',
                ].map((fact) => (
                    <li key={fact} className="flex items-start gap-2">
                        <Check size={14} className="mt-[2px] shrink-0 text-ok" aria-hidden="true" />
                        <span>{fact}</span>
                    </li>
                ))}
            </ul>
            <p className="mt-4">
                New to GitHub? <a href="https://github.com/signup" target="_blank" rel="noopener noreferrer" className="font-medium text-accent-text hover:underline">Create an account</a>, then ask your team to invite it.
            </p>
        </>
    );
}
