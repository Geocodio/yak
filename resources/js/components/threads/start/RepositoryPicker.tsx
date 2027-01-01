import { Popover } from '@base-ui/react/popover';
import { Menu, cn } from '@geocodio/console-ui';
import { Check, ChevronDown, Loader2, Plus, Search, TriangleAlert, X } from 'lucide-react';
import { useEffect, useId, useRef, useState, type KeyboardEvent, type ReactNode } from 'react';
import { PublicRepoBadge } from '@/components/repositories/PublicRepoBadge';
import { RepositoryAvatar } from '@/components/threads/RepositoryAvatar';
import { readRemote } from '@/lib/readRemote';
import { repositoryAccess } from '@/routes/threads';
import type { StartRepository, StartRepositoryRole } from '@/types/threads';
import { CHIP_TAG, CHIP_TAG_ACCENT, CHIP_TRIGGER } from './chipStyles';
import { rankRepositories } from './rankRepositories';
import type { RepositoryMix } from './repositoryMix';

export const MAX_REPOSITORIES = 6;

/** The `repo` value that starts a thread without a repository. */
export const NO_REPOSITORY = 'workspace';

/** An extra repository on the start form; `blocked` holds the reason Yak cannot reach it and is never sent. */
export type PickerRepository = StartRepository & { blocked?: string };

/** Asks the server whether Yak can use the repository, and returns it as an extra that makes changes. */
export async function checkRepositoryAccess(repo: string): Promise<PickerRepository> {
    // A job asks GitHub; the answer is `loading` until it is back.
    const result = await readRemote<{ allowed: boolean; reason: string | null; state: 'loading' | 'ready' | 'refreshing' | 'unreachable' }>(repositoryAccess.url({ query: { repo } }));

    return result.allowed ? { repo, role: 'changes' } : { repo, role: 'changes', blocked: result.reason ?? 'Yak has no access to this repository.' };
}

const CHIP = 'inline-flex h-7 min-w-0 max-w-full items-center gap-1.5 rounded-lg border border-hair bg-panel pl-1 pr-1.5 text-[12.5px] font-medium text-body';
/** The slug as owner and name, the owner muted and the name in medium weight. */
function RepositoryName({ slug }: { slug: string }) {
    const separator = slug.lastIndexOf('/');

    return separator === -1 ? (
        <span className="min-w-0 truncate" title={slug} data-testid="repo-chip-name">{slug}</span>
    ) : (
        <span className="min-w-0 truncate" title={slug} data-testid="repo-chip-name">
            <span className="font-normal text-muted">{slug.slice(0, separator + 1)}</span>
            {slug.slice(separator + 1)}
        </span>
    );
}

/** The mark in front of a menu row, so that names line up with and without the globe. */
function rowMark(isPublic: boolean) {
    return <span className="inline-flex size-5 shrink-0 items-center justify-center">{isPublic ? <PublicRepoBadge iconOnly /> : null}</span>;
}

/**
 * A trigger that opens a searchable list of repositories. Typing filters and ranks the list (see `rankRepositories`),
 * so "geocodio" puts geocodio/geocodio first; the arrow keys move through it and Enter picks. Focus stays in the search
 * field, which points at the highlighted row with `aria-activedescendant`.
 */
export function RepositorySearchMenu({ label, trigger, triggerClassName, disabled, slugs, publicSlugs = [], value, none, onPick }: {
    /** The accessible name of the trigger, e.g. "Primary repository". */
    label: string;
    trigger: ReactNode;
    triggerClassName: string;
    disabled: boolean;
    slugs: string[];
    /** The repositories that get the Public repo badge. */
    publicSlugs?: string[];
    /** The picked value, which gets a check mark. */
    value?: string;
    /** A first row that picks no repository; it is listed while the search is empty. */
    none?: { value: string; label: string };
    onPick: (value: string) => void;
}) {
    const [isOpen, setIsOpen] = useState(false);
    const [query, setQuery] = useState('');
    const [activeIndex, setActiveIndex] = useState(0);
    const inputRef = useRef<HTMLInputElement>(null);
    const listRef = useRef<HTMLDivElement>(null);
    const listId = useId();

    const rowsFor = (search: string) => [
        ...(none !== undefined && search.trim() === '' ? [{ value: none.value, label: none.label, isNone: true }] : []),
        ...rankRepositories(slugs, search).map((slug) => ({ value: slug, label: slug, isNone: false })),
    ];
    const rows = rowsFor(query);
    const active = Math.min(activeIndex, Math.max(rows.length - 1, 0));

    useEffect(() => {
        if (isOpen) {
            listRef.current?.querySelector(`[data-index="${active}"]`)?.scrollIntoView({ block: 'nearest' });
        }
    }, [isOpen, active]);

    const changeOpen = (next: boolean) => {
        setIsOpen(next);
        setQuery('');
        setActiveIndex(next ? Math.max(rowsFor('').findIndex((row) => row.value === value), 0) : 0);
    };

    const pick = (picked: string) => {
        changeOpen(false);
        onPick(picked);
    };

    const onKeyDown = (event: KeyboardEvent<HTMLInputElement>) => {
        if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
            event.preventDefault();
            setActiveIndex(rows.length === 0 ? 0 : (active + (event.key === 'ArrowDown' ? 1 : -1) + rows.length) % rows.length);
        } else if (event.key === 'Enter') {
            event.preventDefault();
            if (rows[active] !== undefined) {
                pick(rows[active].value);
            }
        }
    };

    return (
        <Popover.Root open={isOpen} onOpenChange={changeOpen}>
            <Popover.Trigger aria-label={label} disabled={disabled} className={triggerClassName}>
                {trigger}
            </Popover.Trigger>
            <Popover.Portal>
                <Popover.Positioner align="start" sideOffset={4} collisionPadding={12} className="z-50 outline-none">
                    <Popover.Popup
                        initialFocus={inputRef}
                        aria-label={label}
                        className="ui-floating flex max-h-[min(380px,var(--available-height))] w-[min(360px,calc(100vw-24px))] flex-col overflow-hidden rounded-card border border-hair bg-panel shadow-overlay outline-none"
                        data-testid="repo-search-menu"
                    >
                        <label className="flex shrink-0 items-center gap-2 border-b border-hair px-3 py-2.5 text-muted">
                            <Search size={14} className="shrink-0" aria-hidden="true" />
                            <input
                                ref={inputRef}
                                role="combobox"
                                aria-expanded="true"
                                aria-controls={listId}
                                aria-autocomplete="list"
                                aria-activedescendant={rows.length > 0 ? `${listId}-${active}` : undefined}
                                aria-label="Find a repo"
                                value={query}
                                onChange={(event) => {
                                    setQuery(event.target.value);
                                    setActiveIndex(0);
                                }}
                                onKeyDown={onKeyDown}
                                placeholder="Find a repo"
                                autoComplete="off"
                                spellCheck={false}
                                className="min-w-0 flex-1 border-0 bg-transparent text-[13.5px] text-body outline-none placeholder:text-muted max-sm:text-[16px]"
                                data-testid="repo-search"
                            />
                        </label>
                        <div ref={listRef} id={listId} role="listbox" aria-label={label} className="min-h-0 overflow-y-auto overscroll-contain p-1">
                            {rows.length === 0 ? (
                                <p className="px-2.5 py-2 text-[12.5px] text-muted" role="status">No matching repo</p>
                            ) : (
                                rows.map((row, index) => (
                                    <div
                                        key={row.value}
                                        id={`${listId}-${index}`}
                                        role="option"
                                        aria-selected={index === active}
                                        data-index={index}
                                        onMouseDown={(event) => event.preventDefault()}
                                        onMouseMove={() => index !== active && setActiveIndex(index)}
                                        onClick={() => pick(row.value)}
                                        className={cn('flex h-8 cursor-pointer select-none items-center gap-2 rounded-control px-2.5 text-[12.5px] text-body', index === active && 'bg-panel-2', row.isNone && none !== undefined && rows.length > 1 && 'mb-1')}
                                        data-testid="repo-option"
                                    >
                                        {row.isNone ? <span className="size-5 shrink-0" aria-hidden="true" /> : rowMark(publicSlugs.includes(row.value))}
                                        <span className="min-w-0 flex-1 truncate">{row.label}</span>
                                        {row.value === value && <Check size={13} className="shrink-0 text-accent-text" aria-label="Picked" />}
                                    </div>
                                ))
                            )}
                        </div>
                    </Popover.Popup>
                </Popover.Positioner>
            </Popover.Portal>
        </Popover.Root>
    );
}

/** The chip that picks one repository. Its first choice is to pick none, which `noneTag` explains. */
export function RepositoryMenu({ value, none, noneTag, noneLabel, tag, available, publicSlugs = [], disabled, label, onChange }: {
    value: string;
    /** The value that stands for no repository. */
    none: string;
    noneTag: string;
    noneLabel: string;
    /** A tag next to the picked repository, e.g. "Primary". */
    tag?: string;
    available: string[];
    /** The repositories that get the Public repo badge. */
    publicSlugs?: string[];
    disabled: boolean;
    label: string;
    onChange: (slug: string) => void;
}) {
    return (
        <RepositorySearchMenu
            label={label}
            disabled={disabled}
            triggerClassName={CHIP_TRIGGER}
            slugs={available}
            publicSlugs={publicSlugs}
            value={value}
            none={{ value: none, label: `${noneLabel}, ${noneTag.toLowerCase()}` }}
            onPick={onChange}
            trigger={
                <span className="flex min-w-0 items-center gap-1.5" data-testid="start-thread-repo">
                    {value === none ? (
                        <>
                            <span className="pl-1.5">{noneLabel}</span>
                            <span className={CHIP_TAG}>{noneTag}</span>
                        </>
                    ) : value === '' ? (
                        <span className="pl-1.5">Pick a repo</span>
                    ) : (
                        <>
                            <RepositoryAvatar repo={value} variant="owner" />
                            <RepositoryName slug={value} />
                            {publicSlugs.includes(value) && <PublicRepoBadge />}
                            {tag !== undefined && <span className={CHIP_TAG_ACCENT}>{tag}</span>}
                        </>
                    )}
                    <ChevronDown size={13} className="shrink-0 text-faint" aria-hidden="true" />
                </span>
            }
        />
    );
}

const ROLE_LABELS: Record<StartRepositoryRole, string> = { changes: 'Changes', context: 'Context' };
const ROLE_CHOICES: Record<StartRepositoryRole, string> = { changes: 'Changes, with a pull request', context: 'Context, Yak only reads it' };

/**
 * The repositories of a new thread: the primary chip (no role menu), one chip
 * per extra repository with a Changes or Context menu and a remove button, and "Add repo", which
 * checks that Yak can reach the repository before the chip appears.
 */
export function RepositoryPicker({
    primary,
    extras,
    available,
    isResearch,
    disabled,
    onChange,
    onPrimaryChange,
    onBlockedChange,
    docsUrl,
    branchChip,
    publicSlugs,
    mix,
}: {
    onBlockedChange: (blocked: boolean) => void;
    docsUrl: string;
    /** The chip after the primary repository that says which branch the thread works on. */
    branchChip?: ReactNode;
    primary: string;
    onPrimaryChange: (slug: string) => void;
    extras: PickerRepository[];
    available: string[];
    isResearch: boolean;
    disabled: boolean;
    onChange: (extras: PickerRepository[]) => void;
    /** The repositories that get the Public repo badge. */
    publicSlugs: string[];
    /** What the chosen repositories add up to; a public repo in a mix only joins as context. */
    mix: RepositoryMix;
}) {
    const [checking, setChecking] = useState<string | null>(null);
    const [error, setError] = useState<string | null>(null);
    const candidates = available.filter((slug) => slug !== primary && !extras.some((extra) => extra.repo === slug));
    const isWithoutRepository = primary === NO_REPOSITORY;

    const blockedRepo = extras.find((extra) => extra.blocked !== undefined);
    const isAtLimit = extras.length + 1 >= MAX_REPOSITORIES;

    useEffect(() => {
        onBlockedChange(blockedRepo !== undefined);
    }, [blockedRepo, onBlockedChange]);

    const add = async (repo: string) => {
        setError(null);
        setChecking(repo);
        try {
            onChange([...extras, await checkRepositoryAccess(repo)]);
        } catch {
            setError(`Could not check access to ${repo}. Try again.`);
        } finally {
            setChecking(null);
        }
    };

    const remove = (repo: string) => onChange(extras.filter((extra) => extra.repo !== repo));
    const setRole = (repo: string, role: StartRepositoryRole) => onChange(extras.map((extra) => (extra.repo === repo ? { ...extra, role } : extra)));

    return (
        <div data-testid="repo-picker" className="flex flex-col gap-2">
            <div className="flex flex-wrap items-center gap-x-2 gap-y-1.5">
                <span className="mr-0.5 text-[12.5px] text-muted max-sm:sr-only">Repositories</span>
                <span className="inline-flex min-w-0 max-w-full" data-testid="repo-chip">
                    <RepositoryMenu
                        label="Primary repository"
                        value={primary}
                        none={NO_REPOSITORY}
                        noneLabel="None"
                        noneTag="Added when needed"
                        tag={mix.kind === 'mixed' && mix.publicRepo === primary ? 'Context' : 'Primary'}
                        available={available}
                        publicSlugs={publicSlugs}
                        disabled={disabled}
                        onChange={onPrimaryChange}
                    />
                </span>
                {branchChip}
                {extras.map((extra) => {
                    const isPublicInMix = mix.kind === 'mixed' && mix.publicRepo === extra.repo;
                    const role = isResearch || isPublicInMix ? 'context' : extra.role;
                    return (
                        <span
                            key={extra.repo}
                            className={cn(CHIP, role === 'context' && 'border-dashed', extra.blocked !== undefined && 'border-fail')}
                            data-testid="repo-chip"
                            data-unreachable={extra.blocked !== undefined ? 'true' : undefined}
                        >
                            {extra.blocked !== undefined && <TriangleAlert size={12} className="text-fail" aria-hidden="true" />}
                            <RepositoryAvatar repo={extra.repo} variant="owner" />
                            <RepositoryName slug={extra.repo} />
                            {publicSlugs.includes(extra.repo) && <PublicRepoBadge />}
                            {isResearch || isPublicInMix ? (
                                <span className={CHIP_TAG}>Context</span>
                            ) : (
                                <Menu
                                    aria-label={`Role of ${extra.repo}`}
                                    disabled={disabled}
                                    trigger={
                                        <span className={cn(CHIP_TAG, 'inline-flex items-center gap-0.5')} data-testid="repo-role">
                                            {ROLE_LABELS[role]} <ChevronDown size={11} aria-hidden="true" />
                                        </span>
                                    }
                                    items={(Object.keys(ROLE_LABELS) as StartRepositoryRole[]).map((value) => ({
                                        key: value,
                                        label: ROLE_CHOICES[value],
                                        checked: role === value,
                                        onSelect: () => setRole(extra.repo, value),
                                    }))}
                                />
                            )}
                            <button
                                type="button"
                                aria-label={`Remove ${extra.repo}`}
                                disabled={disabled || checking !== null}
                                onClick={() => remove(extra.repo)}
                                className="-ml-[3px] flex shrink-0 rounded-[5px] p-[3px] text-muted hover:bg-panel-2 hover:text-body disabled:cursor-not-allowed disabled:opacity-60"
                                data-testid="repo-remove"
                            >
                                <X size={12} aria-hidden="true" />
                            </button>
                        </span>
                    );
                })}
                <RepositorySearchMenu
                    label="Add repo"
                    triggerClassName="inline-flex items-center rounded-lg disabled:cursor-not-allowed disabled:opacity-60"
                    disabled={disabled || primary === '' || checking !== null || candidates.length === 0 || isAtLimit}
                    slugs={candidates}
                    publicSlugs={publicSlugs}
                    onPick={(slug) => (isWithoutRepository ? onPrimaryChange(slug) : void add(slug))}
                    trigger={
                        <span
                            className="inline-flex h-7 items-center gap-1.5 rounded-lg border border-dashed border-hair-strong pl-2 pr-2.5 text-[12.5px] font-medium text-muted transition-[color,border-color,background-color,transform] duration-150 hover:border-[var(--accent-edge)] hover:bg-[var(--accent-tint)] hover:text-accent-text active:scale-[0.97] motion-reduce:transition-none"
                            data-testid="add-repo"
                        >
                            {checking ? <Loader2 size={13} className="animate-spin" aria-hidden="true" /> : <Plus size={13} aria-hidden="true" />}
                            {checking ? `Checking access to ${checking}` : 'Add repo'}
                        </span>
                    }
                />
                {isAtLimit && (
                    <span className="text-[12px] text-muted" data-testid="repo-limit">
                        {MAX_REPOSITORIES} of {MAX_REPOSITORIES} repos. A thread can use up to {MAX_REPOSITORIES} repos.
                    </span>
                )}
            </div>
            {blockedRepo && (
                <div className="flex items-start gap-2 rounded-control bg-fail-soft px-3 py-2 text-[12.5px] text-body" role="alert" data-testid="repo-error">
                    <TriangleAlert size={14} className="mt-[2.5px] shrink-0 text-fail" aria-hidden="true" />
                    <span className="min-w-0">
                        <strong className="font-semibold">Yak cannot reach {blockedRepo.repo}.</strong> {blockedRepo.blocked}{' '}
                        <span data-testid="start-thread-blocked">Remove {blockedRepo.repo} or fix its access to start.</span>
                        <span className="mt-0.5 flex gap-3">
                            <button type="button" className="font-medium underline underline-offset-2" onClick={() => remove(blockedRepo.repo)} data-testid="repo-remove-blocked">
                                Remove it
                            </button>
                            <a href={docsUrl} target="_blank" rel="noreferrer" className="underline underline-offset-2">
                                How Yak gets access
                            </a>
                        </span>
                    </span>
                </div>
            )}
            {error && (
                <p className="text-[12.5px] text-fail" role="alert" data-testid="repo-error">
                    {error}
                </p>
            )}
        </div>
    );
}
