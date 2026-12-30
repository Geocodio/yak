import { Link } from '@inertiajs/react';
import { cn } from '@geocodio/console-ui';
import { Check, ChevronDown, Paperclip, Plus, TriangleAlert, X } from 'lucide-react';
import { useEffect, useLayoutEffect, useRef } from 'react';
import { PromptButton, PromptKeys } from '@/components/start/PromptParts';
import { CHIP_TRIGGER } from '@/components/threads/start/chipStyles';
import { ChoiceSwitch } from '@/components/threads/start/ChoiceSwitch';
import { RepositorySearchMenu } from '@/components/threads/start/RepositoryPicker';
import { VisibilitySwitch } from '@/components/threads/start/VisibilitySwitch';
import { RepositoryAvatar } from '@/components/threads/RepositoryAvatar';
import { WORK_TYPES } from '@/components/threads/threadMarks';
import { claudeAccounts } from '@/routes/settings';
import { connect } from '@/routes/settings/github';
import type { AskSetup } from '@/types/ask';
import { Trail } from './AskLandscape';
import { changeDraft, type ThreadDraft } from './askStore';
import { isCalm, SOFT_SPRING } from './motion';
import { isTyping } from './page';
import { PictureThumb, Thumb } from './Picture';

const KINDS = [{ value: 'fix' as const, ...WORK_TYPES.change }, { value: 'research' as const, ...WORK_TYPES.research }];

/** The name of the repository, with its owner less loud. */
function RepositoryName({ slug }: { slug: string }) {
    const name = slug.split('/').pop() ?? slug;

    return <span className="min-w-0 truncate"><span className="font-normal text-muted">{slug.slice(0, slug.length - name.length)}</span>{name}</span>;
}

/** The thread as its readers will see it, before anybody can read it. `onCancel` closes it; the same form comes back with its words. */
export function ThreadDraftForm({ id, draft, setup, sensitiveConnections = [], onStart, onCancel }: { id: string; /** Connections that make the thread private, whatever the person prefers. */ sensitiveConnections?: string[]; draft: ThreadDraft; setup: AskSetup | null; onStart: () => void; onCancel: () => void }) {
    const form = useRef<HTMLFormElement>(null);
    const title = useRef<HTMLTextAreaElement>(null);
    const repositoryPicker = useRef<HTMLSpanElement>(null);
    const repositories = setup?.repositories ?? [];
    const repository = repositories.find((candidate) => candidate.slug === draft.repo);
    const isBusy = draft.isStarting;
    const isHeldPrivate = sensitiveConnections.length > 0;
    const visibility = isHeldPrivate ? 'private' : (draft.visibility ?? (setup?.isPrivateByDefault === false ? 'team' : 'private'));
    const hasNoRepository = setup !== null && repositories.length === 0;

    // It unfolds from the link that opened it, while the conversation around it glides to its new place.
    useLayoutEffect(() => {
        const element = form.current;

        if (element === null || isCalm()) {
            return;
        }
        element.animate([{ clipPath: 'inset(0 0 100% 0 round 16px)', transform: 'translateY(-8px)' }, { clipPath: 'inset(0 -60px -80px -60px round 16px)', transform: 'none' }], { duration: 520, easing: SOFT_SPRING });
        element.querySelectorAll('[data-rise]').forEach((part, index) => part.animate([{ opacity: 0, transform: 'translateY(6px)' }, { opacity: 1, transform: 'none' }], { duration: 300, delay: 80 + Math.min(index, 8) * 28, easing: 'ease-out', fill: 'backwards' }));
    }, []);

    useEffect(() => {
        // A form that Yak prepared opens by itself, also while the person writes the next question.
        if (isTyping()) {
            return;
        }
        title.current?.focus({ preventScroll: true });
        title.current?.setSelectionRange(title.current.value.length, title.current.value.length);
    }, []);

    // When it opens, and when a line about a problem makes it taller, its button stays in view. Before paint, so that a conversation
    // which opens at another question moves there last.
    useLayoutEffect(() => {
        form.current?.scrollIntoView({ block: 'nearest', behavior: isCalm() ? 'auto' : 'smooth' });
    }, [draft.error]);

    /** What is missing gets the attention, so Start never does nothing. */
    const start = () => {
        if (isBusy) {
            return;
        }

        if (draft.title.trim() === '') {
            title.current?.focus();
        } else if (draft.repo === null) {
            repositoryPicker.current?.querySelector('button')?.click();
        } else {
            // The thread starts with what stands here, also when the preference changed meanwhile.
            changeDraft(id, { visibility, hasSeenTitle: true });
            onStart();
        }
    };

    return (
        <form
            ref={form}
            className="ask-draft relative mt-3.5 scroll-mb-4 rounded-2xl border border-hair bg-panel focus-within:border-[var(--accent-edge)]"
            aria-label="New thread"
            aria-busy={isBusy || undefined}
            data-testid="ask-draft"
            onSubmit={(event) => {
                event.preventDefault();
                start();
            }}
            onKeyDown={(event) => {
                // Keys of the open list of repositories come here too, through React.
                if (!form.current?.contains(event.target as Node) || event.nativeEvent.isComposing) {
                    return;
                }

                if (event.key === 'Enter' && (event.metaKey || event.ctrlKey)) {
                    event.preventDefault();
                    start();
                } else if (event.key === 'Escape' && !isBusy) {
                    event.preventDefault();
                    onCancel();
                }
            }}
        >
            <textarea
                ref={title}
                rows={1}
                value={draft.title}
                maxLength={120}
                readOnly={isBusy}
                aria-label="Title"
                placeholder="What should happen?"
                enterKeyHint="done"
                onChange={(event) => changeDraft(id, { title: event.target.value.replace(/\n/g, ' ') })}
                onKeyDown={(event) => event.key === 'Enter' && !event.metaKey && !event.ctrlKey && event.preventDefault()}
                className={cn('ask-field block w-full resize-none bg-transparent pt-[18px] pr-12 pb-1 pl-5 text-[18px] leading-snug font-semibold tracking-[-0.01em] text-body outline-none placeholder:font-medium placeholder:text-faint max-sm:pl-4', isBusy && 'opacity-55')}
                data-testid="ask-draft-title"
            />
            {!isBusy && <button type="button" onClick={onCancel} aria-label="Close without starting" title="Close without starting" className="absolute top-3 right-2.5 grid size-9 cursor-pointer place-items-center rounded-[9px] text-faint hover:bg-panel-2 hover:text-body max-lg:size-10" data-testid="ask-draft-close"><X size={15} aria-hidden="true" /></button>}
            {hasNoRepository ? (
                <p className="px-5 pt-2 pb-5 text-[14px] text-muted max-sm:px-4" data-testid="ask-draft-no-repository">You can open no repository yet. <a href={connect.url({ query: { return: window.location.pathname } })} className="text-accent-text underline underline-offset-[3px]">Connect GitHub</a> to see yours.</p>
            ) : (
                <fieldset disabled={isBusy} className={cn('min-w-0 px-3 pt-1.5 pb-2.5 transition-opacity duration-200 motion-reduce:transition-none max-sm:px-2', isBusy && 'opacity-55')}>
                    <div className="flex flex-wrap items-center gap-x-2 gap-y-1.5 pb-1.5 pl-2" data-rise>
                        <span className="text-[13px] text-muted" data-testid="ask-draft-readers">{visibility === 'private' ? 'Only you read this' : 'Your team reads this'}{isHeldPrivate && `, because the conversation read ${sensitiveConnections.join(' and ')}`}{repository?.isPublic && '. The repository is public, so its pull request will be too.'}</span>
                        <VisibilitySwitch value={visibility} onChange={(picked) => changeDraft(id, { visibility: picked })} isLocked={isHeldPrivate} lockedReason="Sensitive data keeps this thread private. You can share it later with people who may use the connection." className="ml-auto max-sm:[&>button]:px-2" />
                    </div>
                    {draft.facts.map((fact, index) => (
                        <button
                            key={index}
                            type="button"
                            role="checkbox"
                            aria-checked={fact.isTaken}
                            data-rise
                            onClick={() => changeDraft(id, { facts: draft.facts.map((other, position) => (position === index ? { ...other, isTaken: !other.isTaken } : other)) })}
                            className="ask-fact flex w-full cursor-pointer items-start gap-2.5 rounded-lg px-2 py-[5px] text-left text-[14px] leading-normal text-body hover:bg-panel-2/60 aria-[checked=false]:text-faint max-lg:py-[9px]"
                            data-testid="ask-draft-fact"
                        >
                            <span className="ask-tick mt-[2.5px] grid size-4 shrink-0 place-items-center rounded-[5px] border-[1.5px] border-hair-strong" aria-hidden="true"><Check size={11} strokeWidth={3.2} /></span>
                            {fact.picture !== undefined && <PictureThumb picture={fact.picture} />}
                            {fact.file !== undefined && (fact.file.isImage ? <Thumb url={fact.file.url} /> : <Paperclip size={14} className="mt-[3.5px] shrink-0 text-muted" aria-hidden="true" />)}
                            <span className={cn('min-w-0 [overflow-wrap:anywhere]', (fact.picture !== undefined || fact.file?.isImage) && 'self-center')}><span className="ask-words">{fact.text}</span></span>
                        </button>
                    ))}
                    <label className="flex items-start gap-2.5 px-2 py-[5px] text-muted max-lg:py-[9px]" data-rise>
                        <Plus size={14} className="mx-px mt-1 shrink-0" aria-hidden="true" />
                        <textarea rows={1} value={draft.added} maxLength={4000} aria-label="Add something" placeholder={draft.facts.length > 0 ? 'Add something, such as what you want instead' : 'Say what you want, and where to look if you know'} onChange={(event) => changeDraft(id, { added: event.target.value })} className="ask-field min-w-0 flex-1 resize-none bg-transparent text-[14px] leading-normal text-body outline-none placeholder:text-muted" data-testid="ask-draft-added" />
                    </label>
                </fieldset>
            )}
            {draft.error !== null && (
                <p role="alert" className="mx-3 mb-3 flex gap-2.5 rounded-[10px] bg-fail-soft px-3 py-2.5 text-[13px]" data-testid="ask-draft-error">
                    <TriangleAlert size={14} className="mt-[3px] shrink-0 text-fail" aria-hidden="true" />
                    <span>The thread did not start. {draft.error} Your words are still here.{draft.isAccountProblem && <> <Link href={claudeAccounts.url()} className="underline underline-offset-[3px]">Look at your accounts</Link></>}</span>
                </p>
            )}
            {isBusy ? (
                <div role="status" className="flex items-center gap-3.5 border-t border-hair px-5 py-3 text-[13px] text-muted max-sm:px-4" data-testid="ask-draft-starting"><span className="shrink-0">Starting in {draft.repo}</span><span className="min-w-0 flex-1"><Trail /></span></div>
            ) : !hasNoRepository && (
                <div className="flex flex-wrap items-center gap-2 border-t border-hair px-3 py-2.5 max-sm:gap-2.5" data-rise>
                    <span ref={repositoryPicker} className="flex min-w-0 max-sm:w-full">
                        <RepositorySearchMenu
                            label={draft.repo === null ? 'Pick a repository' : `Repository ${draft.repo}`}
                            disabled={setup === null}
                            slugs={repositories.map(({ slug }) => slug)}
                            publicSlugs={repositories.filter(({ isPublic }) => isPublic).map(({ slug }) => slug)}
                            value={draft.repo ?? undefined}
                            onPick={(repo) => changeDraft(id, { repo })}
                            triggerClassName={cn(CHIP_TRIGGER, 'h-9 min-w-0 gap-[7px] rounded-[10px] pr-2 pl-1.5 text-[13px] max-sm:h-11 max-sm:w-full', draft.repo === null && 'border-dashed border-[var(--accent-edge)] bg-[var(--accent-tint)] pl-2.5 text-accent-text')}
                            trigger={<>{draft.repo === null ? 'Pick a repository' : <><RepositoryAvatar repo={draft.repo} variant="owner" /><RepositoryName slug={draft.repo} /></>}<ChevronDown size={14} className={cn('shrink-0 max-sm:ml-auto', draft.repo !== null && 'text-faint')} aria-hidden="true" /></>}
                        />
                    </span>
                    <ChoiceSwitch label="Kind of work" testId="ask-draft-mode" value={draft.mode} onChange={(mode) => changeDraft(id, { mode })} choices={KINDS} className="max-sm:w-full max-sm:[&>button]:h-9 max-sm:[&>button]:flex-1" />
                    <span className="ml-auto flex items-center gap-2 max-sm:w-full max-sm:[&>button]:h-11 max-sm:[&>button]:w-full max-sm:[&>button]:justify-center">
                        <PromptKeys />
                        <PromptButton isBusy={false} onClick={start} data-testid="ask-draft-start">{draft.error === null ? 'Start' : 'Try again'}</PromptButton>
                    </span>
                </div>
            )}
        </form>
    );
}
