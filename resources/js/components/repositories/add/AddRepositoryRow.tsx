import { Checkbox, Combobox, Field, Select, TextInput, Textarea, Toggle, cn } from '@geocodio/console-ui';
import { ChevronDown, Loader2, Lock, X } from 'lucide-react';
import { PublicRepoBadge } from '@/components/repositories/PublicRepoBadge';
import { formatAgo } from '@/lib/format';
import type { AddableRepository, RepositoryOptions, SentryProjectOption } from '@/types/repositories';
import { Fold } from '@/components/Fold';

/** What the person has chosen for one selected repository. */
export type RowChoice = {
    review: boolean;
    name: string;
    description: string;
    defaultBranch: string;
    /** Empty while the detection of the CI system is still running; the server detects it then. */
    ciSystem: string;
    isDetectingCi: boolean;
    sentryProjects: string[];
    isExpanded: boolean;
};

export const ROW_GRID = 'grid grid-cols-[28px_minmax(0,1fr)_32px] items-center gap-x-3 sm:grid-cols-[28px_minmax(0,1fr)_72px_92px_78px_32px]';

type Props = {
    repository: AddableRepository;
    choice: RowChoice | undefined;
    errors: string[];
    options: RepositoryOptions;
    sentryProjects: SentryProjectOption[];
    guessedSentryProject: string | null;
    /** Linking a Sentry project reaches past this one repository, so only a Yak admin does it. */
    canLinkSentry: boolean;
    now: number;
    onToggle: () => void;
    onChange: (patch: Partial<RowChoice>) => void;
};

export function AddRepositoryRow({ repository, choice, errors, options, sentryProjects, guessedSentryProject, canLinkSentry, now, onToggle, onChange }: Props) {
    const isSelected = choice !== undefined;
    const isOpen = isSelected && (choice.isExpanded || errors.length > 0);
    const ciLabel = options.ciSystems.find((ci) => ci.value === choice?.ciSystem)?.label ?? 'None';
    const labelFor = (value: string) => sentryProjects.find((project) => project.value === value)?.label ?? value;

    return (
        <li className={isSelected ? 'bg-accent-soft/40' : ''} data-testid={`add-row-${repository.fullName}`}>
            <div className={`${ROW_GRID} px-4 py-2.5`}>
                <Checkbox label={`Select ${repository.fullName}`} hideLabel checked={isSelected} onCheckedChange={onToggle} />
                <div className="min-w-0">
                    <div className="flex min-w-0 flex-wrap items-center gap-x-2 gap-y-0.5">
                        <span className="text-[13px] font-medium wrap-anywhere"><span className="font-normal text-muted">{repository.fullName.split('/')[0]}/</span><wbr />{repository.name}</span>
                        {repository.private ? <Lock size={12} className="shrink-0 text-faint" aria-label="Private" /> : <PublicRepoBadge />}
                        {repository.archived && <span className="shrink-0 rounded-pill border border-hair px-1.5 text-[11px] text-muted">Archived</span>}
                        {repository.language && <span className="shrink-0 text-[11px] text-muted">{repository.language}</span>}
                        {isSelected && choice.sentryProjects.length > 0 && (
                            <span className="shrink-0 rounded-pill bg-panel-2 px-2 text-[11px] text-muted" data-testid="sentry-guess">
                                Sentry: {labelFor(choice.sentryProjects[0] ?? guessedSentryProject ?? '')}
                            </span>
                        )}
                    </div>
                    {repository.description && <p className="truncate text-[12px] text-muted">{repository.description}</p>}
                </div>
                <span className="hidden text-[12px] text-muted sm:block">{repository.pushedAt ? formatAgo(repository.pushedAt, now) : 'never'}</span>
                <span className="hidden text-[12px] text-muted sm:block">
                    {isSelected && (choice.isDetectingCi ? <span className="inline-flex items-center gap-1"><Loader2 size={11} className="animate-spin" aria-hidden /> Detecting…</span> : ciLabel)}
                </span>
                <span className="hidden sm:block">{isSelected && <Toggle label={`Review PRs on ${repository.name}`} checked={choice.review} onCheckedChange={(review) => onChange({ review })} />}</span>
                {isSelected ? (
                    <button type="button" aria-label={isOpen ? `Hide details of ${repository.name}` : `Show details of ${repository.name}`} aria-expanded={isOpen} onClick={() => onChange({ isExpanded: !choice.isExpanded })} className="flex size-7 items-center justify-center rounded text-muted hover:bg-panel-2" data-testid={`expand-${repository.fullName}`}>
                        <ChevronDown size={14} className={cn('transition-[rotate] duration-150 motion-reduce:transition-none', isOpen && 'rotate-180')} aria-hidden />
                    </button>
                ) : (
                    <span />
                )}
            </div>

            {isSelected && errors.length > 0 && (
                <ul className="mx-4 mb-2 rounded-lg bg-fail/10 px-3 py-2 text-[12px] text-fail" role="alert" data-testid={`row-errors-${repository.fullName}`}>
                    {errors.map((message) => (
                        <li key={message}>{message}</li>
                    ))}
                </ul>
            )}

            <Fold isOpen={isOpen}>
                {isOpen && (
                    <div className="mx-4 mb-3 grid grid-cols-1 gap-4 rounded-card border border-hair bg-panel p-4 sm:grid-cols-2" data-testid={`details-${repository.fullName}`}>
                        <Field label="Review pull requests" className="sm:hidden">
                            <Toggle label={`Review PRs on ${repository.name}`} checked={choice.review} onCheckedChange={(review) => onChange({ review })} />
                        </Field>
                        <Field label="Display name">
                            <TextInput value={choice.name} onChange={(event) => onChange({ name: event.target.value })} />
                        </Field>
                        <Field label="Default branch">
                            <TextInput className="font-mono text-[12px]" value={choice.defaultBranch} onChange={(event) => onChange({ defaultBranch: event.target.value })} />
                        </Field>
                        <Field className="sm:col-span-2" label="Description">
                            <Textarea rows={2} value={choice.description} onChange={(event) => onChange({ description: event.target.value })} />
                        </Field>
                        <Field label="CI system">
                            <Select options={options.ciSystems} value={choice.ciSystem || 'none'} onChange={(value) => onChange({ ciSystem: value ?? 'none', isDetectingCi: false })} />
                        </Field>
                        {canLinkSentry && (
                            <Field label="Sentry projects">
                                <div className="flex flex-col gap-2">
                                    {choice.sentryProjects.length > 0 && (
                                        <ul className="flex flex-wrap gap-1.5">
                                            {choice.sentryProjects.map((project) => (
                                                <li key={project} className="inline-flex items-center gap-1.5 rounded-full border border-hair px-2.5 py-1 text-[12px]">
                                                    {labelFor(project)}
                                                    <button type="button" aria-label={`Remove ${labelFor(project)}`} onClick={() => onChange({ sentryProjects: choice.sentryProjects.filter((item) => item !== project) })} className="text-muted hover:text-ink">
                                                        <X size={12} aria-hidden />
                                                    </button>
                                                </li>
                                            ))}
                                        </ul>
                                    )}
                                    <Combobox
                                        aria-label={`Add a Sentry project to ${repository.name}`}
                                        placeholder="Add a Sentry project…"
                                        value={null}
                                        options={sentryProjects
                                            .filter((project) => !choice.sentryProjects.includes(project.value))
                                            .map((project) => ({ value: project.value, label: project.label, ...(project.linkedTo !== null ? { description: `in ${project.linkedTo}`, disabled: true } : {}) }))}
                                        onChange={(value) => value !== null && onChange({ sentryProjects: [...choice.sentryProjects, value] })}
                                    />
                                </div>
                            </Field>
                        )}
                    </div>
                )}
            </Fold>
        </li>
    );
}
