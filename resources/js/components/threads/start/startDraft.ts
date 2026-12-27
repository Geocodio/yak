import type { StartRepository, StartRepositoryRole } from '@/types/threads';

/** What the thread is for. An idea runs without a repository; the repositories picked for another mode stay in the draft. */
export type StartMode = 'fix' | 'research' | 'idea';

const storageKey = 'yak.newThreadDraft';
/** Where earlier versions kept only the prompt; read once so an open draft survives the update. */
const legacyPromptKey = 'yak.newThreadPrompt';

/**
 * Everything typed or picked in the start form, kept in this browser so a closed dialog, tab or window, or a move
 * between the dialog and the start page, does not lose it. A field left at its default is stored as null, so a later
 * change of the default (another default repository, account or model) still reaches the form.
 */
export type StartDraft = {
    description: string;
    repo: string | null;
    mode: StartMode | null;
    repositories: StartRepository[];
    claudeAccountId: string | null;
    model: string | null;
    effort: string | null;
    /** The last picks the form started from, so newer ones (a thread started on another device) replace these picks. */
    basedOn: string | null;
};

export const EMPTY_DRAFT: StartDraft = { description: '', repo: null, mode: null, repositories: [], claudeAccountId: null, model: null, effort: null, basedOn: null };

const text = (value: unknown): string | null => (typeof value === 'string' && value !== '' ? value : null);
const isRole = (value: unknown): value is StartRepositoryRole => value === 'changes' || value === 'context';

/** Reads the stored draft; anything that is not a draft of this shape counts as no draft. */
export function parseStartDraft(raw: string | null, legacyPrompt: string | null = null): StartDraft {
    let stored: Record<string, unknown> = {};
    try {
        const parsed: unknown = raw === null ? null : JSON.parse(raw);
        if (parsed !== null && typeof parsed === 'object' && !Array.isArray(parsed)) {
            stored = parsed as Record<string, unknown>;
        }
    } catch {
        // A broken draft is no draft.
    }
    const repositories = Array.isArray(stored.repositories)
        ? stored.repositories.flatMap((extra: unknown) => {
              const candidate = extra as Record<string, unknown> | null;
              return candidate !== null && typeof candidate === 'object' && text(candidate.repo) !== null && isRole(candidate.role) ? [{ repo: candidate.repo as string, role: candidate.role }] : [];
          })
        : [];

    return {
        description: typeof stored.description === 'string' ? stored.description : (legacyPrompt ?? ''),
        repo: text(stored.repo),
        mode: stored.mode === 'fix' || stored.mode === 'research' || stored.mode === 'idea' ? stored.mode : null,
        repositories,
        claudeAccountId: text(stored.claudeAccountId),
        model: text(stored.model),
        effort: text(stored.effort),
        basedOn: text(stored.basedOn),
    };
}

export function isEmptyDraft(draft: StartDraft): boolean {
    return draft.description.trim() === '' && draft.repo === null && draft.mode === null && draft.repositories.length === 0 && draft.claudeAccountId === null && draft.model === null && draft.effort === null;
}

/**
 * The form starts from what the person picked when they last started a thread, so several threads in a row need no
 * setting up again. A draft already started from these same picks keeps its own, including a field put back on the
 * default; newer picks replace the repositories and account but keep the description.
 */
export function withLastPicks(draft: StartDraft, lastPicks: { repo: string; repositories: StartRepository[]; claudeAccountId: string | null } | null): StartDraft {
    const basedOn = lastPicks === null ? null : JSON.stringify(lastPicks);

    return lastPicks === null || draft.basedOn === basedOn
        ? draft
        : { ...draft, repo: lastPicks.repo, repositories: lastPicks.repositories, claudeAccountId: lastPicks.claudeAccountId, model: null, effort: null, basedOn };
}

/**
 * The form fields a stored draft gives, checked against what this form offers now: a repository or account that is
 * gone falls back to the default, and an explicit repository (a dialog opened for one) wins over the stored one.
 */
export function restoreStartDraft(
    draft: StartDraft,
    { repos, accountIds, defaultRepo, initialRepository, initialMode, noRepository }: { repos: string[]; accountIds: string[]; defaultRepo: string | null; initialRepository?: string | null; initialMode?: StartMode; noRepository: string },
): { repo: string; mode: StartMode; repositories: StartRepository[]; claude_account_id: string; model: string | null; effort: string | null } {
    const isKnown = (slug: string | null): slug is string => slug !== null && repos.includes(slug);
    const storedRepo = isKnown(draft.repo) || draft.repo === noRepository ? draft.repo : null;
    const repo = initialRepository || storedRepo || defaultRepo || '';
    const isAccountKnown = draft.claudeAccountId !== null && accountIds.includes(draft.claudeAccountId);
    // Extras only make sense next to the primary repository they were picked with.
    const repositories = repo === storedRepo || (draft.repo === null && repo === defaultRepo) ? draft.repositories.filter((extra) => isKnown(extra.repo) && extra.repo !== repo) : [];

    return {
        repo,
        // A form opened for a repository or a pull request is about a change, whatever an earlier draft was for.
        mode: initialMode ?? (initialRepository && initialRepository !== noRepository && draft.mode === 'idea' ? 'fix' : draft.mode) ?? 'fix',
        repositories,
        claude_account_id: isAccountKnown ? (draft.claudeAccountId as string) : '',
        // A model and effort belong to the account they were picked for.
        model: draft.claudeAccountId === null || isAccountKnown ? draft.model : null,
        effort: draft.claudeAccountId === null || isAccountKnown ? draft.effort : null,
    };
}

/** The repositories, account and model of a form as one text, to tell whether the person changed any since it started. */
export function startPicks({ repo, repositories, claude_account_id, model, effort }: { repo: string; repositories: StartRepository[]; claude_account_id: string; model: string | null; effort: string | null }): string {
    return JSON.stringify([repo, repositories.map((extra) => [extra.repo, extra.role]), claude_account_id, model, effort]);
}

/**
 * The draft to store for what the form holds now. An extra repository Yak cannot reach is left out, so a reload never
 * brings it back without its block. While the form shows the repository it was opened for (a dialog opened from a
 * pull request), the repositories picked earlier stay stored, so closing that dialog does not lose them.
 */
export function draftOfForm(
    form: { description: string; repo: string; mode: StartMode; repositories: (StartRepository & { blocked?: string })[]; claude_account_id: string; model: string | null; effort: string | null },
    { defaultRepo, initialRepository, saved }: { defaultRepo: string | null; initialRepository?: string | null; saved: StartDraft },
): StartDraft {
    const isOnInitialRepository = initialRepository !== undefined && initialRepository !== null && initialRepository !== '' && form.repo === initialRepository;

    return {
        description: form.description,
        repo: isOnInitialRepository ? saved.repo : form.repo === '' || form.repo === defaultRepo ? null : form.repo,
        mode: form.mode === 'fix' ? null : form.mode,
        repositories: isOnInitialRepository ? saved.repositories : form.repositories.filter((extra) => extra.blocked === undefined).map((extra) => ({ repo: extra.repo, role: extra.role })),
        claudeAccountId: form.claude_account_id === '' ? null : form.claude_account_id,
        model: form.model,
        effort: form.effort,
        basedOn: saved.basedOn,
    };
}

/** Storage can be missing or full (private windows); the form then works as before, without a saved draft. */
export function readStartDraft(): StartDraft {
    try {
        return parseStartDraft(window.localStorage.getItem(storageKey), window.localStorage.getItem(legacyPromptKey));
    } catch {
        return EMPTY_DRAFT;
    }
}

export function saveStartDraft(draft: StartDraft): void {
    try {
        window.localStorage.removeItem(legacyPromptKey);
        if (isEmptyDraft(draft)) {
            window.localStorage.removeItem(storageKey);
        } else {
            window.localStorage.setItem(storageKey, JSON.stringify(draft));
        }
    } catch {
        // Without storage there is no draft to keep.
    }
}
