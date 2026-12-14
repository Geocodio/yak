import { useForm, usePage } from '@inertiajs/react';
import { cn } from '@geocodio/console-ui';
import { CalendarClock } from 'lucide-react';
import { useEffect, useRef, type KeyboardEvent } from 'react';
import { YakMarkFace } from '@/components/brand/YakMark';
import { PROMPT_CARD, PromptButton, PromptExamples, PromptKeys } from '@/components/start/PromptParts';
import { RepositoryMenu } from '@/components/threads/start/RepositoryPicker';
import { RunsOnStrip } from '@/components/threads/start/RunsOnStrip';
import { store } from '@/routes/automations';
import type { AutomationsPageProps } from '@/types/automations';
import type { SharedProps } from '@/types/shared';
import { accountsFor, runsOnDefaults } from './automationText';
import { homeZone } from './schedule';
import { WhoIsItFor } from './WhoIsItFor';

const MAX_LENGTH = 2000;

/** Work that no built-in job does already. `text` is the button, `request` is what it writes in the box. */
const EXAMPLES = [
    {
        icon: CalendarClock,
        text: 'Find Linear issues that got stuck',
        request: 'Every weekday at 08:30, find Linear issues assigned to me that are in progress but have had no update for 5 days. Suggest the next step for each. Do not change anything in Linear. If there are none, report nothing.',
        needsLinear: true,
    },
    {
        icon: CalendarClock,
        text: 'Chase stale pull requests',
        request: 'Every weekday at 08:30, find open pull requests that nobody has touched for 3 days. Tell me which ones wait for a review, which have failing checks, and the next step for each. If there are none, report nothing.',
        needsLinear: false,
    },
    {
        icon: CalendarClock,
        text: 'Sum up what we merged every Friday',
        request: 'Every Friday at 15:00, sum up the pull requests that were merged this week, in plain words and grouped by theme. If nothing was merged, report nothing.',
        needsLinear: false,
    },
];

/** "What should Yak do, and when?" One sentence becomes a draft; nothing runs until someone turns it on. */
export function AutomationPromptBox({ picker, teamAccountIds, repositories, publicRepositories, shouldFocus, hasExamples, hasLinear }: Pick<AutomationsPageProps, 'picker' | 'teamAccountIds' | 'repositories' | 'publicRepositories'> & { shouldFocus: boolean; hasExamples: boolean; hasLinear: boolean }) {
    const { docs } = usePage<SharedProps>().props;
    const form = useForm<{ text: string; is_private: boolean; repository: string; claude_account_id: string; model: string | null; effort: string | null }>({ text: '', is_private: true, repository: '', claude_account_id: '', model: null, effort: null });
    const isPrivate = form.data.is_private;
    const textareaRef = useRef<HTMLTextAreaElement>(null);
    const canSubmit = form.data.text.trim().length >= 3 && !form.processing;
    const error = Object.values(form.errors)[0];
    const { defaultAccount, defaultLabel, model, effort } = runsOnDefaults(picker, teamAccountIds, { isPrivate, repository: form.data.repository, accountId: form.data.claude_account_id, model: form.data.model, effort: form.data.effort });

    useEffect(() => {
        // A focus on a touch screen would open the keyboard over the page.
        if (shouldFocus && window.matchMedia('(pointer: fine)').matches) {
            textareaRef.current?.focus();
        }
    }, [shouldFocus]);

    const submit = () => {
        if (canSubmit) {
            form.transform((data) => ({ ...data, timezone: homeZone() }));
            form.post(store.url(), { preserveScroll: true, onSuccess: () => form.reset('text') });
        }
    };

    const onKeyDown = (event: KeyboardEvent<HTMLTextAreaElement>) => {
        if ((event.metaKey || event.ctrlKey) && event.key === 'Enter') {
            event.preventDefault();
            submit();
        }
    };

    return (
        <div data-testid="automation-prompt-box">
            <div className={cn('overflow-hidden bg-panel', PROMPT_CARD)}>
                <div className="flex items-start gap-3 px-4 pb-1 pt-4">
                    <YakMarkFace className="-mt-px size-[30px] shrink-0" />
                    <textarea
                        ref={textareaRef}
                        rows={3}
                        value={form.data.text}
                        maxLength={MAX_LENGTH}
                        readOnly={form.processing}
                        onChange={(event) => form.setData('text', event.target.value)}
                        onKeyDown={onKeyDown}
                        aria-label="What should Yak do, and when?"
                        aria-invalid={form.errors.text ? true : undefined}
                        placeholder="What should Yak do, and when?"
                        className="min-h-[78px] w-full min-w-0 flex-1 resize-none border-0 bg-transparent px-0 py-[3px] text-[16px] leading-[1.5] tracking-[-0.006em] text-body caret-accent-text outline-none placeholder:text-faint read-only:opacity-70 focus:ring-0"
                        data-testid="automation-text"
                    />
                </div>
                <div className="flex items-center gap-2 px-3 pb-3 pt-2">
                    {error !== undefined && <span className="text-[12.5px] text-fail" role="alert">{error}</span>}
                    {form.data.text.length > MAX_LENGTH - 200 && <span className="text-[12px] text-muted">{MAX_LENGTH - form.data.text.length} left</span>}
                    <span className="ml-auto flex items-center gap-2">
                        <PromptKeys />
                        <PromptButton onClick={submit} isBusy={form.processing} disabled={!canSubmit} data-testid="automation-set-up">
                            {form.processing ? 'Reading it' : 'Set it up'}
                        </PromptButton>
                    </span>
                </div>
                <div className="flex flex-wrap items-center gap-x-3 gap-y-1.5 border-t border-hair px-3 py-2 text-[12.5px] text-muted" data-testid="automation-who">
                    <span>Who is it for?</span>
                    <WhoIsItFor
                        isPrivate={isPrivate}
                        canBeTeam={teamAccountIds[''] !== null}
                        disabled={form.processing}
                        onChange={(next) => form.setData((data) => ({ ...data, is_private: next, claude_account_id: accountsFor(picker, next).some((account) => String(account.id) === data.claude_account_id) ? data.claude_account_id : '' }))}
                    />
                </div>
                <RunsOnStrip
                    picker={{ ...picker, accounts: accountsFor(picker, isPrivate) }}
                    note={isPrivate ? undefined : 'A team automation runs on a shared account.'}
                    accountId={form.data.claude_account_id}
                    onAccountChange={(id) => form.setData('claude_account_id', id)}
                    model={model}
                    onModelChange={(next) => form.setData('model', next)}
                    effort={effort}
                    onEffortChange={(next) => form.setData('effort', next)}
                    disabled={form.processing}
                    accountsHelpUrl={`${docs.baseUrl.replace(/\/$/, '')}/claude-accounts/`}
                    defaultLabel={defaultLabel}
                    defaultAccount={defaultAccount}
                />
                <div className="flex flex-wrap items-center gap-x-2 gap-y-1.5 border-t border-hair px-3 py-2 text-[12.5px] text-muted">
                    <span className="mr-0.5">Repository</span>
                    <RepositoryMenu label="Repository" value={form.data.repository} none="" noneLabel="Any" noneTag="When needed" available={repositories} publicSlugs={publicRepositories} disabled={form.processing} onChange={(slug) => form.setData('repository', slug)} />
                </div>
            </div>
            {hasExamples && (
                <PromptExamples
                    examples={EXAMPLES.filter((example) => hasLinear || !example.needsLinear)}
                    onPick={({ request }) => {
                        form.setData('text', request);
                        textareaRef.current?.focus();
                    }}
                />
            )}
        </div>
    );
}
