import { router, useForm, usePage } from '@inertiajs/react';
import { cn } from '@geocodio/console-ui';
import { ArrowUpRight, CornerDownRight } from 'lucide-react';
import { useEffect, useLayoutEffect, useRef, useState, type KeyboardEvent } from 'react';
import { YakMarkFace } from '@/components/brand/YakMark';
import { PROMPT_CARD, PromptButton, PromptKeys } from '@/components/start/PromptParts';
import { ComposerTicket, ComposerTicketEffect } from '@/components/start/linear/ComposerTicket';
import { useStartField, type StartExample, type StartWork } from '@/components/start/StartFieldContext';
import { useLinearAnswer } from '@/components/threads/linear/useLinearAnswer';
import { AttachButton, AttachmentDropOverlay, DraftAttachments } from '@/components/attachments/Attachments';
import { AttachmentTextarea, type AttachmentTextareaHandle } from '@/components/attachments/AttachmentTextarea';
import { useAttachmentDraft } from '@/components/attachments/useAttachmentDraft';
import { useIdeaFiles } from '@/components/ideas/screen/useIdeaFiles';
import { ProjectPick } from '@/components/projects/ProjectPick';
import { PublicRepoStrip } from '@/components/repositories/PublicRepoStrip';
import { RunsOnStrip } from './RunsOnStrip';
import { AtRepositoryMenu, filterRepositories, findAtMention, findRepositoryMentions } from './AtRepositoryMenu';
import { StartErrorBanner } from './StartErrorBanner';
import { AccountMismatchNote, BrokenDefaultNote, NoOwnAccountNote, resolveAccountNote } from './accountNotes';
import { ExistingThreadPanel } from './ExistingThreadPanel';
import { MAX_REPOSITORIES, NO_REPOSITORY, RepositoryPicker, checkRepositoryAccess, type PickerRepository } from './RepositoryPicker';
import { leadingRepo, repositoryMix } from './repositoryMix';
import { WorkPicker } from './WorkPicker';
import { useWarmSandbox } from './useWarmSandbox';
import { VisibilitySwitch } from './VisibilitySwitch';
import { EMPTY_DRAFT, accountMismatches, draftOfForm, onRepository, startPicks, withLastPicks, readStartDraft, restoreStartDraft, saveStartDraft, type StartDraft, type StartMode } from './startDraft';
import { threadIdOfUrl } from '@/components/shell/threadUrl';
import { WORK_TYPES } from '@/components/threads/threadMarks';
import { CONTOUR } from '@/lib/contour';
import { readRemote } from '@/lib/readRemote';
import { existingWork, store } from '@/routes/threads';
import { show as showTicket } from '@/routes/threads/linear-tickets';
import { claudeAccounts } from '@/routes/settings';
import { addedPullRequestLink, startWorkLabel, workNote, workOfPullRequest, type PullRequestLink } from '@/threads/existingWork';
import type { OpenWorkList, PickedWork } from '@/types/existing-work';
import type { LinearTicketText, PickedTicket } from '@/types/linear';
import type { ProjectRef } from '@/types/projects';
import type { SharedProps } from '@/types/shared';
import type { IdeaStart, NewThreadPageData } from '@/types/threads';

/** Mirrors `RepositoryMix::ONE_THREAD_EACH`. */
const ONE_THREAD_EACH = 'Start one thread for each public repo.';

/** Mirrors the limit in `StoreThreadRequest`. */
const MAX_DESCRIPTION = 10_000;

const MODES: ({ mode: StartMode } & (typeof WORK_TYPES)['change'])[] = [
    { mode: 'fix', ...WORK_TYPES.change },
    { mode: 'research', ...WORK_TYPES.research },
    { mode: 'idea', ...WORK_TYPES.idea },
];

/**
 * The start-a-thread form shared by the Threads/New page and the dialog:
 * description, repo, mode, attachments, and the "Runs on / with" account and
 * model pickers. Changing the repo re-resolves the defaults from
 * `picker.defaultsByRepo`.
 */
export function StartThreadForm({
    repos,
    picker,
    defaultRepo,
    defaultVisibility,
    lastPicks,
    initialRepository: latestInitialRepository,
    onStarted,
    autoFocus,
    onRepoChange,
    isQueueing = false,
    example,
    startWork,
    pickedTicket = null,
    onTicketDrop,
    initialDescription = '',
    initialMode,
    initialPullRequest,
    initialProject,
    isEmbedded = false,
    isSheet = false,
    idea,
}: Omit<NewThreadPageData, 'emailToYakAddress'> & {
    /** Shown in a bottom sheet: the form fills it and Start is a wide button pinned to its bottom. */
    isSheet?: boolean;
    /** The description is the text of an idea, which may be private: the form neither starts from the draft kept in this browser nor writes to it. The new thread is a build of it. */
    idea?: IdeaStart;
    onStarted?: () => void;
    autoFocus?: boolean;
    /** Renders without its own card edge, for a host that already draws one (the New thread dialog). */
    isEmbedded?: boolean;
    /** The repository the form was opened for, e.g. from a pull request link; it wins over the saved draft's repository. */
    initialRepository?: string;
    /** Called with the selected repository, so a wrapper can show that repository's setup state. */
    onRepoChange?: (slug: string) => void;
    /** The selected repository's setup is running or has to run again: the thread is created now and starts when setup is done. */
    isQueueing?: boolean;
    /** A request an example chip dropped in: it replaces the description and mode, and the composer takes focus. */
    example?: StartExample;
    /** A pull request picked outside the composer, which the thread continues. */
    startWork?: StartWork;
    /** The Linear ticket the thread starts from. */
    pickedTicket?: PickedTicket | null;
    onTicketDrop?: () => void;
    /** Text the description starts with. */
    initialDescription?: string;
    /** The mode the form opens with; it wins over the saved draft's mode. */
    initialMode?: StartMode;
    /** A pull request the thread continues, looked up and picked once the composer opens. */
    initialPullRequest?: PullRequestLink;
    /** The project the form was opened for. */
    initialProject?: ProjectRef;
}) {
    const { docs, follows = null } = usePage<SharedProps & { follows?: { id: string; title: string; isPrivate: boolean } | null }>().props;
    const field = useStartField();
    const isFromIdea = idea !== undefined;
    const [firstInitialRepository] = useState(latestInitialRepository);
    /** A second press of "New thread" names another repository or none, and leaves the form as it is. The one of an idea is found in the data, which can arrive later. */
    const initialRepository = isFromIdea ? latestInitialRepository : firstInitialRepository;
    const [savedDraft, setSavedDraft] = useState(() => (isFromIdea ? EMPTY_DRAFT : withLastPicks(readStartDraft(), lastPicks)));
    const startOf = (draft: StartDraft) =>
        restoreStartDraft(draft, {
            repos: repos.map((repo) => repo.slug),
            accountIds: picker.accounts.filter((account) => account.usable !== false).map((account) => String(account.id)),
            defaultRepo,
            initialRepository,
            initialMode,
            noRepository: NO_REPOSITORY,
        });
    /** What the picks of the form started from. The draft is measured against this, not against data that arrived later. */
    const [start, setStart] = useState(() => ({ picks: startPicks(startOf(savedDraft)), defaultRepo }));
    const form = useForm<{ repo: string; mode: StartMode; description: string; claude_account_id: string; model: string | null; effort: string | null; attachments: File[]; attachment_refs: string[]; repositories: PickerRepository[] }>({
        ...startOf(savedDraft),
        description: initialDescription || savedDraft.description,
        attachments: [],
        attachment_refs: [],
    });
    /** A default that arrives while the form is open may make the thread private, but never opens it to the team by itself. */
    const [startVisibility, setStartVisibility] = useState(defaultVisibility);
    if (defaultVisibility === 'private' && startVisibility !== 'private') {
        setStartVisibility('private');
    }
    /** Null until the person picks one. */
    const [pickedVisibility, setPickedVisibility] = useState<typeof defaultVisibility | null>(null);
    /** An idea is for the person alone until they say otherwise, whatever their default is. */
    const [ideaVisibility, setIdeaVisibility] = useState<typeof defaultVisibility>('private');
    const isIdea = form.data.mode === 'idea';
    const [project, setProject] = useState<ProjectRef | null>(initialProject ?? null);
    /** A ticket of a private Linear team, or of one that the list says nothing about, starts a thread for the person alone, unless they pick Team after they picked the ticket. */
    const isPrivateForTicket = !isIdea && pickedTicket !== null && pickedTicket.ticket.isTeamPrivate !== false && pickedVisibility === null;
    const visibility = follows?.isPrivate === true ? 'private' : project !== null ? 'team' : isIdea ? ideaVisibility : isPrivateForTicket ? 'private' : (pickedVisibility ?? startVisibility);
    const [isBlocked, setIsBlocked] = useState(false);
    /** Extra repositories restored from the draft are checked again: access can change while the draft waits. */
    const [isCheckingRestored, setIsCheckingRestored] = useState(() => form.data.repositories.length > 0);
    useEffect(() => {
        const restored = form.data.repositories;
        if (restored.length === 0) {
            return;
        }
        let isCurrent = true;
        void Promise.all(restored.map((extra) => checkRepositoryAccess(extra.repo).catch(() => ({ ...extra, blocked: `Could not check access to ${extra.repo}.` }))))
            .then((checked) => {
                if (!isCurrent) {
                    return;
                }
                const blockedBy = new Map(checked.flatMap((extra) => (extra.blocked === undefined ? [] : [[extra.repo, extra.blocked] as const])));
                form.setData((data) => ({ ...data, repositories: data.repositories.map((extra) => (blockedBy.has(extra.repo) ? { ...extra, blocked: blockedBy.get(extra.repo) } : extra)) }));
            })
            .finally(() => isCurrent && setIsCheckingRestored(false));

        return () => {
            isCurrent = false;
        };
        // oxlint-disable-next-line react-hooks/exhaustive-deps -- only the repositories the form started with are checked again; later picks are checked when they are added
    }, [start.picks]);
    const [pickedWork, setPickedWork] = useState<PickedWork | null>(null);
    /** The person saw that the picked work has a thread, and starts another one. */
    const [isStartingAnyway, setIsStartingAnyway] = useState(false);
    const [findingNumber, setFindingNumber] = useState<number | null>(null);
    const [linkProblem, setLinkProblem] = useState<string | null>(null);
    const lookups = useRef(0);
    /**
     * The data of the form is read again while it is open: another default, newer last picks, one more repository. A form
     * whose picks are still the ones it started with moves along; one pick of the person keeps them all.
     */
    const isWaiting = findingNumber !== null || form.processing;
    const hasPickedWork = pickedWork !== null;
    const freshDraft = isFromIdea ? savedDraft : withLastPicks(savedDraft, lastPicks);
    const freshPicks = startPicks(startOf(freshDraft));
    useEffect(() => {
        const hasNewLastPicks = freshDraft.basedOn !== savedDraft.basedOn;
        if (isWaiting || (freshPicks === start.picks && defaultRepo === start.defaultRepo && !hasNewLastPicks)) {
            return;
        }
        if (hasPickedWork || startPicks(form.data) !== start.picks) {
            // The person picked over these last picks too, so the next form must not put them back.
            if (hasNewLastPicks) {
                setSavedDraft(freshDraft);
            }

            return;
        }
        if (freshPicks !== start.picks) {
            const { mode: _mode, ...fresh } = startOf(freshDraft);
            form.setData((data) => ({ ...data, ...fresh }));
            setIsCheckingRestored(fresh.repositories.length > 0);
        }
        setSavedDraft(freshDraft);
        setStart({ picks: freshPicks, defaultRepo });
        // oxlint-disable-next-line react-hooks/exhaustive-deps -- only fresh data moves the form, or the end of a lookup that held it back
    }, [freshPicks, defaultRepo, freshDraft.basedOn, isWaiting, hasPickedWork]);
    /** The repository the thread starts in. An idea has none, and the one picked for another mode waits in the form. */
    const activeRepo = isIdea ? NO_REPOSITORY : form.data.repo;
    useEffect(() => onRepoChange?.(activeRepo), [activeRepo, onRepoChange]);
    const editorRef = useRef<AttachmentTextareaHandle>(null);
    const textareaRef = useRef<HTMLTextAreaElement>(null);
    const lastLength = useRef(0);
    /**
     * Where the caret goes once the description a pick or an example wrote is on screen. It is placed in the same commit,
     * before the browser handles more input: a caret moved a frame later would collapse a selection the person made
     * meanwhile, and text typed over it would land after the old text instead of replacing it.
     */
    const pendingCaret = useRef<number | null>(null);
    const draft = useAttachmentDraft({ enabled: true, onAdd: (added) => editorRef.current?.insertTokens(added) });
    const broughtFiles = useIdeaFiles(idea?.files, (files) => {
        // The marks of the files go behind the request, so its first words stay the first words of the thread.
        const end = textareaRef.current?.value.length ?? 0;
        textareaRef.current?.setSelectionRange(end, end);

        return draft.add(files);
    });
    const errors = form.errors as Record<string, string | undefined>;

    const noAccounts = picker.accounts.every((account) => account.usable === false);
    const noRepos = repos.length === 0;
    const isPublicByRepo = new Map(repos.map((repo) => [repo.slug, repo.isPublic]));
    const extras = isIdea ? [] : form.data.repositories;
    const chosenRepos = [activeRepo, ...extras.map((extra) => extra.repo)].filter((repo) => isPublicByRepo.has(repo)).map((repo) => ({ repo, isPublic: isPublicByRepo.get(repo) === true }));
    const defaults = picker.defaultsByRepo[leadingRepo(activeRepo, chosenRepos)] ?? picker.defaultsByRepo[NO_REPOSITORY];
    const accountNote = resolveAccountNote(picker.accounts, defaults?.brokenDefaultAccountId ?? null);
    const defaultAccount = picker.accounts.find((account) => account.id === defaults?.accountId);
    const chosenAccount = picker.accounts.find((account) => String(account.id) === form.data.claude_account_id);
    const effectiveModel = form.data.model ?? chosenAccount?.defaultModel ?? defaults?.model ?? null;
    const effectiveEffort = form.data.effort ?? chosenAccount?.defaultEffort ?? defaults?.effort ?? null;
    // Work belongs to one repository, so another primary repository puts it aside.
    const work = !isIdea && pickedWork?.repo === form.data.repo ? pickedWork : null;
    // An idea starts from nothing but a thought, so the ticket waits until the person picks another mode.
    const ticket = isIdea ? null : pickedTicket;
    const { answer: ticketAnswer, retry: retryTicket } = useLinearAnswer<LinearTicketText>(pickedTicket === null ? null : showTicket.url(pickedTicket.ticket.identifier));
    // Text that is read again can hold a newer edit or comment, so the start waits for it.
    const hasTicketText = ticketAnswer?.data != null && ticketAnswer.state !== 'refreshing';
    const existingThread = work !== null && !isStartingAnyway ? work.thread : null;
    const badgedSlugs = repos.filter((repo) => repo.isPublic && !repo.isVisibilityUnknown).map((repo) => repo.slug);
    const mix = repositoryMix(chosenRepos);
    const mismatches = accountMismatches(picker, [activeRepo, ...extras.map((extra) => extra.repo)].filter((slug) => slug !== NO_REPOSITORY), (chosenAccount ?? defaultAccount)?.id);
    const hasSeveralPublic = mix.kind === 'several_public';
    const hasUsableRepository = existingThread === null && findingNumber === null && !noRepos && form.data.repo !== '' && !isBlocked && !isCheckingRestored && !hasSeveralPublic;
    const characters = [...form.data.description].length;
    const isTooLong = characters > MAX_DESCRIPTION;
    const text = form.data.description.trim();
    /** A change on a pull request has a default request: fix the failed CI and address the feedback. */
    const isTextOptional = form.data.mode === 'fix' && work !== null && work.pullRequest !== null;
    const canSubmit = !noAccounts && !isTooLong && !broughtFiles.isLoading && (ticket === null ? text.length >= 3 || (isTextOptional && text === '') : hasTicketText) && (isIdea || hasUsableRepository);

    const isResearch = form.data.mode === 'research';
    const contextRepos = extras.filter((extra) => isResearch || extra.role === 'context');
    const expectedPullRequests = (work?.pullRequest ? 0 : 1) + extras.filter((extra) => extra.role === 'changes').length;
    const isStarting = form.processing;
    /** The started thread took the warm sandbox, and its text is no draft any more. */
    const [hasSent, setHasSent] = useState(false);
    const { description, repo, mode, repositories, claude_account_id: claudeAccountId, model, effort } = form.data;
    useEffect(() => {
        if (!hasSent && !isFromIdea) {
            saveStartDraft(draftOfForm({ description, repo, mode, repositories, claude_account_id: claudeAccountId, model, effort }, { defaultRepo: start.defaultRepo, initialRepository: latestInitialRepository ?? initialRepository, saved: savedDraft }));
        }
    }, [description, repo, mode, repositories, claudeAccountId, model, effort, start.defaultRepo, latestInitialRepository, initialRepository, savedDraft, hasSent, isFromIdea]);
    useWarmSandbox({ repo: activeRepo === '' || activeRepo === NO_REPOSITORY ? null : activeRepo, description: form.data.description, isSent: isStarting || hasSent });

    useEffect(() => {
        if (example === undefined) {
            return;
        }
        pendingCaret.current = example.text.length;
        form.setData((data) => ({ ...data, description: example.text, mode: example.mode }));
        lastLength.current = example.text.length;
        field?.wave();
        // Only a new example id should replace the description.
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [example?.id]);

    useLayoutEffect(() => {
        const caret = pendingCaret.current;

        if (caret === null) {
            return;
        }

        pendingCaret.current = null;
        textareaRef.current?.focus();
        textareaRef.current?.setSelectionRange(caret, caret);
    }, [form.data.description]);

    const pickWork = (next: PickedWork | null) => {
        lookups.current += 1;
        setFindingNumber(null);
        setLinkProblem(null);
        setIsStartingAnyway(false);
        setPickedWork(next);
        form.clearErrors();
        if (next !== null) {
            form.setData((data) => onRepository(data, next.repo));
        }
    };

    useEffect(() => {
        if (startWork !== undefined) {
            pickWork(startWork.work);
            // An idea continues no pull request, so the pick is for a change.
            form.setData((data) => ({ ...data, mode: data.mode === 'idea' ? 'fix' : data.mode }));
            textareaRef.current?.focus();
            field?.wave();
        }
        // Only a new id is a new pick.
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [startWork?.id]);

    /** The repository before the ticket, for when the person drops the ticket again. */
    const repositoryBeforeTicket = useRef<string | null>(null);
    useEffect(() => {
        if (pickedTicket === null) {
            return;
        }
        repositoryBeforeTicket.current ??= form.data.repo;
        // A ticket of a team that the person never worked for says nothing about its code, so they choose.
        const suggested = repos.find(({ slug }) => slug === pickedTicket.repository)?.slug ?? (repos.length === 1 ? repos[0].slug : '');
        if (pickedTicket.ticket.isTeamPrivate !== false) {
            setPickedVisibility((picked) => (picked === 'team' ? null : picked));
            // The whole team sees the threads of a project, so that takes a pick after the ticket too.
            setProject(null);
        }
        form.clearErrors();
        form.setData((data) => ({ ...onRepository(data, suggested), mode: data.mode === 'idea' ? 'fix' : data.mode }));
        textareaRef.current?.focus();
        field?.wave();
        // Only another ticket is a new pick.
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [pickedTicket?.ticket.id]);

    const dropTicket = () => {
        const before = repositoryBeforeTicket.current;
        repositoryBeforeTicket.current = null;
        form.clearErrors();
        form.setData((data) => (data.repo === '' && before !== null ? onRepository(data, before) : data));
        onTicketDrop?.();
        textareaRef.current?.focus();
    };

    /** Picks the pull request of a link, and gives the reason when the thread cannot continue it. A later pick wins. */
    const pickLink = async ({ repo: linkedRepo, number }: PullRequestLink): Promise<string | null> => {
        const repo = repos.find(({ slug }) => slug.toLowerCase() === linkedRepo.toLowerCase())?.slug;

        if (repo === undefined) {
            return `${linkedRepo} is not a repository in Yak.`;
        }

        const lookup = ++lookups.current;
        setFindingNumber(number);
        try {
            const list = await readRemote<OpenWorkList & { state: 'loading' | 'ready' | 'refreshing' | 'unreachable'; data: OpenWorkList | null }>(existingWork.url({ query: { repo, number } }));

            if (list.state === 'unreachable' && list.data === null) {
                throw new Error('GitHub did not answer');
            }

            const pullRequest = list.pullRequests.find((candidate) => candidate.number === number);

            if (lookup !== lookups.current) {
                return null;
            }
            if (pullRequest === undefined) {
                return `Pull request #${number} is not open in ${repo}.`;
            }
            if (pullRequest.isFork) {
                return `#${number} comes from a fork, and Yak cannot push to a fork.`;
            }
            pickWork(workOfPullRequest(pullRequest));

            return null;
        } catch {
            return lookup === lookups.current ? `GitHub did not answer, so #${number} is not picked. Try again.` : null;
        } finally {
            if (lookup === lookups.current) {
                setFindingNumber(null);
            }
        }
    };

    const initialPullRequestKey = initialPullRequest === undefined ? null : `${initialPullRequest.repo}#${initialPullRequest.number}`;
    const isInitialRepositoryKnown = initialPullRequest !== undefined && repos.some(({ slug }) => slug.toLowerCase() === initialPullRequest.repo.toLowerCase());
    const triedPullRequestKey = useRef<string | null>(null);
    useEffect(() => {
        // The repository can come with data that arrives later; the pick then runs again, unless the person chose other work or another repository.
        const isAgain = triedPullRequestKey.current === initialPullRequestKey;
        triedPullRequestKey.current = initialPullRequestKey;
        if (initialPullRequest !== undefined && (!isAgain || (isInitialRepositoryKnown && pickedWork === null && form.data.repo.toLowerCase() === initialPullRequest.repo.toLowerCase()))) {
            setLinkProblem(null);
            void pickLink(initialPullRequest).then((problem) => problem !== null && setLinkProblem(`${problem} Yak starts a new branch.`));
        }
        // oxlint-disable-next-line react-hooks/exhaustive-deps -- only another pull request, or its repository arriving, is a new pick
    }, [initialPullRequestKey, isInitialRepositoryKnown]);

    const [mention, setMention] = useState<{ start: number; query: string } | null>(null);
    const [activeIndex, setActiveIndex] = useState(0);
    const mentionSlugs = mention ? filterRepositories(repos.map((repo) => repo.slug), mention.query) : [];

    /** Repositories picked through `@` in this draft; the first one becomes the primary, later ones are added next to it. */
    const mentionedSlugs = useRef(new Set<string>());

    const repositoryMentions = isIdea ? [] : findRepositoryMentions(form.data.description, [form.data.repo, ...extras.map((extra) => extra.repo)]);

    /** Completes the `@query` to `@owner/name`, which shows as a pill, and attaches the repository to the thread. */
    const pickMention = (slug: string) => {
        if (!mention) {
            return;
        }
        const before = form.data.description.slice(0, mention.start) + '@' + slug;
        const rest = form.data.description.slice(mention.start + 1 + mention.query.length);
        const after = rest.startsWith(' ') ? rest : ' ' + rest;
        const next = before + after;
        const caret = before.length + 1;
        const isAttached = form.data.repo === slug || form.data.repositories.some((extra) => extra.repo === slug);
        const isAddingExtra = !isAttached && mentionedSlugs.current.has(form.data.repo);
        mentionedSlugs.current.add(slug);

        if (isAttached || isAddingExtra) {
            form.setData('description', next);
        } else {
            form.setData((data) => ({ ...onRepository(data, slug), description: next }));
        }
        if (isAddingExtra && form.data.repositories.length + 1 < MAX_REPOSITORIES) {
            void checkRepositoryAccess(slug)
                .then((extra) => form.setData((data) => (data.repositories.some((existing) => existing.repo === slug) ? data : { ...data, repositories: [...data.repositories, extra] })))
                .catch(() => undefined);
        }
        lastLength.current = next.length;
        pendingCaret.current = caret;
        setMention(null);
    };

    const changeDescription = (value: string) => {
        // A link to a repository that Yak does not know is only a reference.
        const link = !isIdea && value.length - lastLength.current > 1 && pickedWork === null ? addedPullRequestLink(form.data.description, value) : null;
        if (link !== null && repos.some(({ slug }) => slug.toLowerCase() === link.repo.toLowerCase())) {
            setLinkProblem(null);
            void pickLink(link).then((problem) => problem !== null && setLinkProblem(`${problem} Yak starts a new branch.`));
        }
        form.setData('description', value);
        const nextMention = isIdea ? null : findAtMention(value, textareaRef.current?.selectionStart ?? value.length);
        if (nextMention?.query !== mention?.query) {
            setActiveIndex(0);
        }
        setMention(nextMention);
        if (value.length > lastLength.current && value.length % CONTOUR.typeEvery === 0) {
            field?.wave();
        }
        lastLength.current = value.length;
    };

    const submit = () => {
        if (!canSubmit || form.processing) {
            return;
        }
        form.transform((data) => ({
            ...data,
            repo: activeRepo,
            repositories: extras.map(({ repo, role }) => ({ repo, role })),
            claude_account_id: data.claude_account_id === '' ? null : data.claude_account_id,
            attachments: draft.files,
            attachment_refs: draft.refs,
            visibility,
            ...(follows === null ? {} : { follows: follows.id }),
            ...(project === null ? {} : { project: project.id }),
            ...(idea === undefined ? {} : { idea: idea.id, idea_request: idea.request, idea_request_version: idea.version }),
            ...(ticket === null ? {} : { linear_issue: ticket.ticket.identifier }),
            ...(work === null ? {} : work.pullRequest === null ? { branch: work.branch } : { pull_request: work.pullRequest.number }),
        }));
        const finishStart = () => {
            setHasSent(true);
            if (!isFromIdea) {
                saveStartDraft(EMPTY_DRAFT);
            }
            onStarted?.();
        };
        // When Yak was updated since this page loaded, Inertia loads the new thread as a whole page and never calls `onSuccess`.
        // A start that failed leads back to this page, and one without a session to the login page: those keep the draft.
        const stopWatching = router.on('location', ({ detail: { url } }) => {
            if (threadIdOfUrl(url.pathname) !== null && url.pathname !== window.location.pathname) {
                finishStart();
            }
        });
        form.post(store.url(), { onSuccess: finishStart, onFinish: stopWatching });
    };

    const onKeyDown = (event: KeyboardEvent<HTMLTextAreaElement>) => {
        if (mention && !event.metaKey && !event.ctrlKey) {
            if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
                event.preventDefault();
                const step = event.key === 'ArrowDown' ? 1 : -1;
                setActiveIndex((index) => (mentionSlugs.length === 0 ? 0 : (index + step + mentionSlugs.length) % mentionSlugs.length));
                return;
            }
            if ((event.key === 'Enter' || event.key === 'Tab') && mentionSlugs.length > 0) {
                event.preventDefault();
                pickMention(mentionSlugs[Math.min(activeIndex, mentionSlugs.length - 1)]);
                return;
            }
            if (event.key === 'Escape') {
                event.preventDefault();
                event.stopPropagation();
                setMention(null);
                return;
            }
        }
        if ((event.metaKey || event.ctrlKey) && event.key === 'Enter') {
            event.preventDefault();
            submit();
        }
    };

    const error = Object.entries(errors).find(([key]) => key.startsWith('repositories'))?.[1] ?? errors.repos ?? errors.claude_account_id ?? errors.pull_request ?? errors.branch ?? errors.repo ?? errors.linear_issue ?? errors.project ?? errors.description ?? errors.model ?? errors.effort ?? errors.mode ?? errors.follows;

    const startLabel = isIdea ? 'Start idea' : work !== null ? startWorkLabel(work, isResearch, isQueueing) : `${isQueueing ? 'Queue' : 'Start'} ${isResearch ? 'research' : 'change'}`;
    const isStartDisabled = !canSubmit || isStarting;

    return (
        <div className={cn(isSheet && 'flex flex-1 flex-col')} data-testid="start-thread-form">
            {follows !== null && (
                <p className="mb-2 flex min-w-0 items-center gap-1.5 px-1 text-[12.5px] text-muted" data-testid="start-follows">
                    <CornerDownRight className="size-3.5 shrink-0" aria-hidden />
                    <span className="shrink-0">Follows</span>
                    <span className="truncate text-body" title={follows.title}>{follows.title}</span>
                </p>
            )}
            <div
                className={cn('relative overflow-hidden bg-panel', !isEmbedded && PROMPT_CARD)}
                {...draft.dropzoneProps}
            >
                <AttachmentDropOverlay draft={draft} />
                {ticket !== null && <ComposerTicket picked={ticket} answer={ticketAnswer} onRetry={retryTicket} onDrop={dropTicket} canStart={!isStartDisabled} onStartAnyway={submit} />}
                <div className="flex items-start gap-3 px-4 pb-1 pt-4">
                    <YakMarkFace className="-mt-px size-[30px] shrink-0" />
                    <AttachmentTextarea
                        ref={editorRef}
                        inputRef={textareaRef}
                        draft={draft}
                        mentions={repositoryMentions}
                        rows={3}
                        autoFocus={autoFocus}
                        placeholder={isIdea ? 'What if customers could...' : ticket !== null ? 'Anything to add?' : work !== null ? `What should Yak do next?${isTextOptional ? ' (optional)' : ''}` : 'What should Yak do?'}
                        value={form.data.description}
                        onValueChange={changeDescription}
                        onFocus={() => field?.wave()}
                        onKeyDown={onKeyDown}
                        onPaste={draft.onPaste}
                        aria-invalid={errors.description ? true : undefined}
                        wrapperClassName="min-w-0 flex-1"
                        className="min-h-[78px] w-full resize-none rounded-none border-0 bg-transparent px-0 py-[3px] text-[16px] leading-[1.5] tracking-[-0.006em] shadow-none outline-none caret-accent-text hover:border-0 focus:shadow-none focus:ring-0"
                        data-testid="start-thread-description"
                    />
                </div>
                {mention && !noRepos && <AtRepositoryMenu slugs={mentionSlugs} publicSlugs={badgedSlugs} activeIndex={Math.min(activeIndex, Math.max(mentionSlugs.length - 1, 0))} onPick={pickMention} />}
                <DraftAttachments draft={draft} errors={errors} progress={form.processing && draft.items.length > 0 ? (form.progress?.percentage ?? 0) : null} />
                {broughtFiles.isLoading && <p role="status" className="m-0 px-4 pt-1 text-[12.5px] text-muted" data-testid="start-files-loading">Adding the files that the text names…</p>}
                {broughtFiles.left.length > 0 && <p role="alert" className="m-0 px-4 pt-1 text-[12.5px] text-fail [overflow-wrap:anywhere]" data-testid="start-files-left">These files cannot come along: {broughtFiles.left.join(', ')}. The build does not see them.</p>}
                <div className="flex flex-wrap items-center gap-2 px-3 pb-3 pt-2">
                    <div className="inline-flex gap-0.5 rounded-[10px] border border-hair bg-panel-2/60 p-0.5" role="group" aria-label="Mode">
                        {MODES.map(({ mode, label, icon: Icon }) => {
                            const isActive = form.data.mode === mode;

                            return (
                                <button
                                    key={mode}
                                    type="button"
                                    aria-pressed={isActive}
                                    onClick={() => {
                                        form.setData('mode', mode);
                                        setMention(null);
                                    }}
                                    className={cn(
                                        'inline-flex h-[30px] items-center gap-1.5 rounded-lg pl-[9px] pr-[11px] max-sm:px-1.5 text-[13px] font-medium transition-[color,background-color,transform] duration-150 active:scale-[0.97] motion-reduce:transition-none',
                                        isActive ? 'bg-panel text-body shadow-[0_1px_2px_rgba(0,0,0,0.1),0_0_0_1px_var(--border)]' : 'text-muted hover:text-body',
                                    )}
                                    data-testid={`start-mode-${mode}`}
                                >
                                    {/* On a phone the three words need the room, so that Start stays beside them. */}
                                    <Icon size={14} className={cn('max-sm:hidden', isActive && 'text-accent-text')} aria-hidden="true" />
                                    {label}
                                </button>
                            );
                        })}
                    </div>
                    {/* The sheet has Start at its bottom, so without its icons the switch fits beside the modes. */}
                    <VisibilitySwitch className={isSheet ? 'max-sm:[&>button]:px-[7px] max-sm:[&_svg]:hidden' : undefined} value={visibility} onChange={isIdea ? setIdeaVisibility : setPickedVisibility} isLocked={follows?.isPrivate === true || project !== null} lockedReason={project === null ? undefined : 'The whole team sees the threads of a project.'} />
                    <div className="ml-auto flex items-center gap-2">
                        <AttachButton draft={draft} disabled={form.processing} size={17} className="size-[34px] rounded-[9px] text-muted hover:text-body active:scale-[0.94]" />
                        {existingThread === null && !isSheet && (
                            <>
                                <PromptKeys />
                                <PromptButton onClick={submit} isBusy={isStarting} disabled={isStartDisabled} aria-label={isStarting ? 'Starting' : startLabel} aria-describedby={hasSeveralPublic ? 'public-repos-refusal' : undefined} data-testid="start-thread-submit">
                                    <span className="max-sm:hidden">{isStarting ? 'Starting...' : startLabel}</span>
                                    <span className="sm:hidden">{isStarting ? 'Starting' : isQueueing ? 'Queue' : 'Start'}</span>
                                </PromptButton>
                            </>
                        )}
                    </div>
                </div>
                <RunsOnStrip
                    picker={picker}
                    accountId={form.data.claude_account_id}
                    onAccountChange={(id) => form.setData('claude_account_id', id)}
                    model={effectiveModel}
                    onModelChange={(model) => form.setData('model', model)}
                    effort={effectiveEffort}
                    onEffortChange={(effort) => form.setData('effort', effort)}
                    disabled={noAccounts || form.processing}
                    accountsHelpUrl={`${docs.baseUrl.replace(/\/$/, '')}/claude-accounts/`}
                    defaultLabel={defaultAccount ? `${defaultAccount.name} (default)` : 'Default account'}
                    defaultAccount={defaultAccount}
                    note={
                        accountNote.kind === 'own-missing' ? (
                            <NoOwnAccountNote sharedName={accountNote.sharedName ?? ''} accountsUrl={claudeAccounts.url()} />
                        ) : accountNote.kind === 'repo-default-broken' ? (
                            <BrokenDefaultNote brokenName={accountNote.brokenName ?? ''} fallbackName={accountNote.fallbackName ?? ''} accountsUrl={claudeAccounts.url()} />
                        ) : undefined
                    }
                />
                {mismatches.map(({ account, repos: set }) => (
                    <AccountMismatchNote key={account.id} accountName={account.name} repos={set} disabled={form.processing} onUse={() => form.setData('claude_account_id', account.id === defaultAccount?.id ? '' : String(account.id))} />
                ))}
                {follows?.isPrivate !== true && <ProjectPick value={project} onChange={(next) => { setProject(next); form.clearErrors(); }} disabled={form.processing} />}
                {!noRepos && !isIdea && (
                    <div className="border-t border-hair px-3 py-2">
                        <RepositoryPicker
                            primary={form.data.repo}
                            extras={form.data.repositories}
                            available={repos.map((repo) => repo.slug)}
                            onBlockedChange={setIsBlocked}
                            docsUrl={docs.baseUrl}
                            onPrimaryChange={(slug) => form.setData((data) => onRepository(data, slug))}
                            isResearch={isResearch}
                            disabled={form.processing}
                            onChange={(next) => form.setData('repositories', next)}
                            publicSlugs={badgedSlugs}
                            mix={mix}
                            branchChip={form.data.repo !== '' && form.data.repo !== NO_REPOSITORY && (
                                <WorkPicker repo={form.data.repo} work={work} findingNumber={findingNumber} disabled={form.processing} onChange={pickWork} onLink={pickLink} />
                            )}
                        />
                    </div>
                )}
                {ticket !== null && <ComposerTicketEffect picked={ticket} repo={form.data.repo} takenBy={ticketAnswer?.data?.takenBy ?? null} />}
                {hasSeveralPublic && (
                    <p className="border-t border-hair bg-fail-soft px-3.5 py-2.5 text-[12.5px] leading-normal text-fail" id="public-repos-refusal" role="alert" data-testid="public-repos-refusal">
                        {ONE_THREAD_EACH}
                    </p>
                )}
                {!noRepos && mix.kind === 'mixed' && <PublicRepoStrip>The {mix.publicRepo} part runs in its own sub-thread with limited access. The rest of this thread works as usual.</PublicRepoStrip>}
                {isIdea && (
                    <p className="border-t border-hair px-3.5 py-2.5 text-[12.5px] leading-normal text-muted" data-testid="start-idea-note">
                        No repository needed. Yak draws first and asks later.
                    </p>
                )}
                {visibility === 'private' && !isIdea && (follows?.isPrivate === true || isPrivateForTicket) && (
                    <p className="border-t border-hair px-3.5 py-2.5 text-[12.5px] leading-normal text-muted" data-testid="start-private-note">
                        {follows?.isPrivate === true ? 'It follows a private thread, so it stays private. Share it whenever you want teammates to join.' : `${pickedTicket?.ticket.identifier} is from a private Linear team, so only you can see this thread. Pick Team to start it for everybody.`}
                    </p>
                )}
                {linkProblem !== null && work === null && !isIdea && <p className="border-t border-hair px-3.5 py-2.5 text-[12.5px] leading-normal text-muted" role="status" data-testid="work-link-problem">{linkProblem}</p>}
                {work !== null && existingThread === null && <p className="border-t border-hair px-3.5 py-2.5 text-[12.5px] leading-normal text-muted [overflow-wrap:anywhere]" data-testid="work-note">{workNote(work, isResearch)}</p>}
                {work !== null && existingThread !== null && (
                    <ExistingThreadPanel key={existingThread.id} work={work} thread={existingThread} text={form.data.description} hasFiles={draft.items.length > 0} onStartAnyway={() => setIsStartingAnyway(true)} onOpened={onStarted} />
                )}
                {isTooLong && <p id="start-too-long" role="alert" className="border-t border-hair bg-warn-soft px-3.5 py-2.5 text-[12.5px] leading-normal text-body" data-testid="start-too-long">The text has {characters.toLocaleString('en-US')} characters. A thread starts with at most {MAX_DESCRIPTION.toLocaleString('en-US')}. Shorten it to start.</p>}
                {error && <StartErrorBanner message={error} />}
            </div>

            {!noRepos && extras.length > 0 && (
                <p className="mt-3 flex flex-wrap justify-center gap-x-1.5 gap-y-0.5 px-3 text-center text-[12px] text-muted" data-testid="repo-note">
                    {!isResearch && expectedPullRequests > 0 && <span data-testid="expected-pr-count">{expectedPullRequests} {work?.pullRequest ? 'new ' : ''}pull {expectedPullRequests === 1 ? 'request' : 'requests'} expected.</span>}
                    {contextRepos.length > 0 && <span>Yak only reads {contextRepos.map((extra) => extra.repo).join(', ')}.</span>}
                    <a href={docs.baseUrl} target="_blank" rel="noreferrer" className="inline-flex items-center gap-0.5 underline underline-offset-2">
                        How multi-repo threads work <ArrowUpRight size={12} aria-hidden="true" />
                    </a>
                </p>
            )}
            {isSheet && existingThread === null && (
                <div className="sticky bottom-0 mt-auto bg-panel px-3 pt-3 pb-1">
                    <PromptButton isWide onClick={submit} isBusy={isStarting} disabled={isStartDisabled} aria-describedby={hasSeveralPublic ? 'public-repos-refusal' : undefined} data-testid="start-thread-submit">
                        {isStarting ? 'Starting...' : startLabel}
                    </PromptButton>
                </div>
            )}
        </div>
    );
}
