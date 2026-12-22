import type { RequestPayload } from '@inertiajs/core';
import { Badge, Button, Toggle } from '@geocodio/console-ui';
import { Link, usePage } from '@inertiajs/react';
import { Check, CheckCircle2, ChevronRight, Loader2, Lock, MinusCircle, TriangleAlert, Users, X } from 'lucide-react';
import { useState, type ReactNode } from 'react';
import { JobFailure } from '@/components/async/JobFailure';
import { YakMarkFace } from '@/components/brand/YakMark';
import { ConnectionUses } from '@/components/connections/ConnectionUses';
import { Disclosure } from '@/components/Disclosure';
import { Segmented } from '@/components/connections/Segmented';
import { formatAgo } from '@/lib/format';
import { toolWords } from '@/lib/toolWords';
import { useRouterAction } from '@/lib/useRouterAction';
import { check, signOut, update } from '@/routes/connections';
import { linear } from '@/routes/settings';
import type { ConnectionPerson, ConnectionRow } from '@/types/connections';
import type { PageProps } from '@/types/shared';

const RELOAD = ['connections', 'people', 'flash'];

function initialsOf(name: string): string {
    return name.replace(/[^\p{L}\p{N} ]/gu, '').trim().slice(0, 2) || '?';
}

/** "You and Priya Shah": the viewer comes first. */
function namesOf(ids: number[], people: ConnectionPerson[], viewerId: number | undefined): string {
    const others = people.filter((person) => ids.includes(person.id) && person.id !== viewerId).map((person) => person.name);
    const names = viewerId !== undefined && ids.includes(viewerId) ? ['You', ...others] : others;

    if (names.length === 0) {
        return 'Nobody yet';
    }

    const shown = names.length <= 3 ? names : [...names.slice(0, 2), `${names.length - 2} more`];

    return shown.length === 1 ? shown[0] : `${shown.slice(0, -1).join(', ')} and ${shown[shown.length - 1]}`;
}

function Setting({ title, description, children }: { title: string; description: ReactNode; children?: ReactNode }) {
    return (
        <div className="flex flex-wrap items-center justify-between gap-x-5 gap-y-2 border-t border-hair py-3">
            <div className="min-w-[14rem] flex-1">
                <div className="font-medium">{title}</div>
                <p className="text-[12.5px] leading-normal text-muted">{description}</p>
            </div>
            {Boolean(children) && <div className="flex flex-wrap items-center gap-2 sm:justify-end">{children}</div>}
        </div>
    );
}

function StatusCell({ connection, isChecking, onSignIn }: { connection: ConnectionRow; isChecking: boolean; onSignIn: () => void }) {
    if (isChecking) {
        return <span className="inline-flex items-center gap-1.5 rounded-pill bg-panel-2 px-2 py-0.5 text-[12px] text-muted" data-testid={`connection-checking-${connection.slug}`}><Loader2 className="size-3 animate-spin motion-reduce:animate-none" aria-hidden />Checking…</span>;
    }

    if (connection.status === 'off') {
        return <span className="inline-flex items-center gap-1.5 text-[12.5px] text-muted"><MinusCircle className="size-3.5" aria-hidden />Off</span>;
    }

    if (connection.status === 'needs_sign_in') {
        return connection.canSignIn
            ? <Button variant="secondary" onClick={onSignIn} aria-label={`Sign in to ${connection.name}`} data-testid={`connection-sign-in-${connection.slug}`}>Sign in</Button>
            : <span className="text-[12.5px] text-muted">Not signed in</span>;
    }

    if (connection.status === 'broken') {
        return <span className="inline-flex items-center gap-1.5 text-[12.5px] text-warn"><TriangleAlert className="size-3.5" aria-hidden />Needs attention</span>;
    }

    return <span className="inline-flex items-center gap-1.5 whitespace-nowrap text-[12.5px]"><CheckCircle2 className="size-3.5 text-ok" aria-hidden />{connection.kind !== 'linear' && connection.accountMode === 'personal' && connection.auth !== 'none' ? 'You are signed in' : 'Works'}</span>;
}

const SUMMARY_BUTTON = "min-w-0 flex-1 cursor-pointer rounded-control text-left outline-offset-4 after:absolute after:inset-0 after:content-['']";
const ROW = 'relative flex items-center gap-3 px-4 py-3 transition-colors duration-150 hover:bg-panel-2/55 motion-reduce:transition-none';
const STATUS = 'relative z-10 flex shrink-0 justify-end md:w-40 md:justify-start';
const COLLAPSE = 'grid transition-[grid-template-rows] duration-200 motion-reduce:transition-none';

/** One connection: a summary line that opens into its settings. Admins change settings in place; everyone else sees them and signs in for themselves. */
export function ConnectionItem({ connection: saved, people, isOpen, onToggle, onEdit, onRemove, onChoosePeople, onSignIn }: { connection: ConnectionRow; people: ConnectionPerson[]; isOpen: boolean; onToggle: () => void; onEdit: () => void; onRemove: () => void; onChoosePeople: () => void; onSignIn: () => void }) {
    const action = useRouterAction();
    // What was just changed shows at once; the answer of the server takes over, also when it refuses.
    const [changed, setChanged] = useState<Partial<ConnectionRow>>({});
    const connection = { ...saved, ...changed };
    const viewerId = usePage<PageProps>().props.auth.user?.id;
    const checkRun = usePage<PageProps>().props.userActionRuns?.[`connection.check:${connection.id}`];
    const isChecking = checkRun?.status === 'pending';
    const hasFailedCheck = checkRun?.status === 'failed';
    const retryCheck = () => action.run('check', 'post', check.url(connection.id), {}, { only: RELOAD });
    const [token, setToken] = useState('');
    const isAdmin = connection.canManage;
    const isLinear = connection.kind === 'linear';
    // Yak adds the telemetry row itself, so it has no address to edit and stays in the list.
    const isBuiltInTelemetry = connection.kind === 'telemetry';
    const isPersonalToken = connection.auth === 'token' && connection.accountMode === 'personal';
    const hasWriteTools = connection.tools.some((tool) => !tool.isReadOnly);
    const areAllAllowed = connection.tools.length > 0 && connection.tools.every((tool) => tool.isAllowed);
    const save = (key: string, data: RequestPayload, shown: Partial<ConnectionRow> = {}, onSuccess?: () => void) => {
        setChanged(shown);
        action.run(key, 'patch', update.url(connection.id), data, { only: RELOAD, preserveState: true, onSuccess, onFinish: () => setChanged({}) });
    };
    const allow = (tools: ConnectionRow['tools']) => save('tools', { allowed_tools: tools.filter((tool) => tool.isAllowed).map((tool) => tool.name) }, { tools });
    const bodyId = `connection-body-${connection.slug}`;
    const toggleTool = (name: string) => allow(connection.tools.map((tool) => (tool.name === name ? { ...tool, isAllowed: !tool.isAllowed } : tool)));

    return (
        <li className="border-t border-hair first:border-t-0" data-testid={`connection-${connection.slug}`}>
            <div className={ROW}>
                <span className="grid size-8 shrink-0 place-items-center rounded-control bg-panel-2 text-[11px] font-semibold text-muted" aria-hidden>{initialsOf(connection.name)}</span>
                <button type="button" aria-expanded={isOpen} aria-controls={bodyId} onClick={onToggle} className={SUMMARY_BUTTON} data-testid={`connection-toggle-${connection.slug}`}>
                    <span className="flex min-w-0 items-center gap-2">
                        <span className="truncate text-[13.5px] font-medium">{connection.name}</span>
                        {connection.isSensitive && <Badge tone="neutral"><span className="inline-flex items-center gap-1"><Lock className="size-3" aria-hidden />Sensitive</span></Badge>}
                    </span>
                    <span className="block text-[12.5px] text-muted max-sm:line-clamp-2 sm:truncate">{connection.description ?? connection.url ?? ' '}</span>
                </button>
                <span className="hidden w-44 shrink-0 text-[12.5px] leading-snug text-muted md:block">
                    {connection.access === 'everyone' ? 'Everyone' : 'Chosen people'}
                    <span className="block text-faint">{isLinear || connection.accountMode === 'shared' ? 'One shared account' : connection.auth === 'none' ? 'No sign-in' : 'Each person signs in'}</span>
                </span>
                <span className={STATUS}><StatusCell connection={connection} isChecking={isChecking} onSignIn={onSignIn} /></span>
                <ChevronRight className={`size-4 shrink-0 text-faint transition-transform duration-150 motion-reduce:transition-none ${isOpen ? 'rotate-90' : ''}`} aria-hidden />
            </div>
            <div className={`${COLLAPSE} ${isOpen ? 'grid-rows-[1fr]' : 'grid-rows-[0fr]'}`}>
                <div id={bodyId} className="min-h-0 overflow-hidden" inert={!isOpen}>
                    <div className="px-4 pb-4 text-[13.5px] sm:pl-[60px]">
                        {hasFailedCheck && <div className="my-3"><JobFailure title={`${connection.name} did not answer`} message={checkRun?.message ?? null} onRetry={isAdmin ? retryCheck : undefined} /></div>}
                        {!hasFailedCheck && connection.lastError !== null && connection.status !== 'works' && (
                            <div role="status" className="my-3 flex items-start gap-2 rounded-control bg-warn-soft px-3 py-2 text-[12.5px] leading-normal">
                                <TriangleAlert className="mt-0.5 size-3.5 shrink-0 text-warn" aria-hidden />
                                <span className="min-w-0 break-words">{connection.lastError}</span>
                            </div>
                        )}
                        <Setting title="Who may use it" description={connection.access === 'everyone' ? 'All people in Yak, and all automations.' : `${namesOf(connection.personIds, people, viewerId)}. Others do not see it.`}>
                            {isAdmin && (
                                <>
                                    <Segmented label="Who may use it" value={connection.access} disabled={action.busy} options={[{ value: 'everyone', label: 'Everyone' }, { value: 'chosen', label: 'Chosen people' }]} onChange={(access) => save('access', { access }, { access }, access === 'chosen' && connection.personIds.length === 0 ? onChoosePeople : undefined)} />
                                    {connection.access === 'chosen' && <Button variant="secondary" icon={<Users size={13} />} onClick={onChoosePeople} aria-label={`Choose who may use ${connection.name}`}>{connection.personIds.length === 1 ? '1 person' : `${connection.personIds.length} people`}</Button>}
                                </>
                            )}
                        </Setting>
                        {connection.auth !== 'none' && (
                            <Setting title="Whose account" description={isLinear ? 'One account for the whole workspace. Change it in the Linear settings.' : connection.accountMode === 'shared' ? 'Yak uses one account for everybody.' : isAdmin ? 'Yak sees only what that person can see.' : 'Each person signs in. Yak sees only what that person can see.'}>
                                {isLinear ? (
                                    <Link href={linear.url()} className="text-[12.5px] text-accent-text underline-offset-2 hover:underline">Linear settings</Link>
                                ) : isAdmin && (
                                    <Segmented label="Whose account" value={connection.accountMode} disabled={action.busy} options={[{ value: 'shared', label: 'One shared account' }, { value: 'personal', label: 'Each person signs in' }]} onChange={(accountMode) => save('account', { account_mode: accountMode }, { accountMode })} />
                                )}
                            </Setting>
                        )}
                        <Setting title="Sensitive data" description={connection.isSensitive ? 'A thread that uses it becomes private, and Yak logs every query.' : 'Threads stay as they are.'}>
                            {isAdmin ? <Toggle label={`${connection.name} holds sensitive data`} checked={connection.isSensitive} disabled={action.busy} onCheckedChange={(isSensitive) => save('sensitive', { is_sensitive: isSensitive }, { isSensitive })} /> : <span className="text-[12.5px] text-muted">{connection.isSensitive ? 'On' : 'Off'}</span>}
                        </Setting>
                        {!isLinear && (
                            <Setting title="What it may do" description={connection.tools.length === 0 ? 'Yak lists the tools after the first check.' : hasWriteTools ? 'A tool that changes data is off until you turn it on.' : 'All of it only reads.'}>
                                {connection.tools.length > 0 && (
                                    <ul className="flex flex-wrap justify-end gap-1.5" aria-label={`Tools of ${connection.name}`}>
                                        {connection.tools.map((tool) => (
                                            <li key={tool.name} className="max-w-full">
                                                {isAdmin ? (
                                                    <button type="button" aria-pressed={tool.isAllowed} disabled={action.busy} title={tool.description} onClick={() => toggleTool(tool.name)} className={`inline-flex max-w-full cursor-pointer items-center gap-1.5 rounded-full border px-2.5 py-1 text-[12.5px] transition-colors duration-150 motion-reduce:transition-none disabled:opacity-60 ${tool.isAllowed ? 'border-transparent bg-panel-2 text-body' : 'border-hair-strong text-muted hover:text-body'}`}>
                                                        {tool.isAllowed ? <Check className="size-3.5 shrink-0 text-ok" aria-hidden /> : <X className="size-3.5 shrink-0" aria-hidden />}
                                                        <span className="truncate">{toolWords(tool.name)}</span>
                                                        {!tool.isReadOnly && <span className="shrink-0 text-faint">changes data</span>}
                                                    </button>
                                                ) : (
                                                    <span title={tool.description} className={`inline-flex max-w-full items-center gap-1.5 rounded-full px-2.5 py-1 text-[12.5px] ${tool.isAllowed ? 'bg-panel-2' : 'text-muted'}`}>
                                                        {tool.isAllowed ? <Check className="size-3.5 shrink-0 text-ok" aria-hidden /> : <X className="size-3.5 shrink-0" aria-hidden />}
                                                        <span className="sr-only">{tool.isAllowed ? 'Allowed: ' : 'Not allowed: '}</span>
                                                        <span className="truncate">{toolWords(tool.name)}</span>
                                                    </span>
                                                )}
                                            </li>
                                        ))}
                                    </ul>
                                )}
                                {isAdmin && (hasWriteTools || !areAllAllowed) && connection.tools.length > 1 && (
                                    <Button variant="secondary" disabled={action.busy} onClick={() => allow(connection.tools.map((tool) => ({ ...tool, isAllowed: !areAllAllowed || tool.isReadOnly })))}>{areAllAllowed ? 'Only tools that read' : 'All tools'}</Button>
                                )}
                            </Setting>
                        )}
                        {isPersonalToken && (
                            <Setting title="Your token" description={connection.isSignedIn ? 'Yak has your token. Paste a new one to replace it.' : 'Paste your own access token. Yak keeps it and never shows it again.'}>
                                <form className="flex items-center gap-2" onSubmit={(event) => { event.preventDefault(); if (token !== '') { save('token', { token }, {}, () => setToken('')); } }}>
                                    <input type="password" autoComplete="off" aria-label={`Your token for ${connection.name}`} value={token} onChange={(event) => setToken(event.target.value)} className="h-8 w-44 rounded-control border border-hair-strong bg-app px-2.5 font-mono text-[12.5px]" />
                                    <Button variant="secondary" type="submit" pending={action.isPending('token')} pendingLabel="Saving…" disabled={token === ''}>Save</Button>
                                </form>
                            </Setting>
                        )}
                        <div className="flex flex-wrap items-center gap-2 border-t border-hair pt-3">
                            {isAdmin && !isLinear && <Button variant="secondary" pending={action.isPending('check') || isChecking} pendingLabel="Checking…" disabled={action.busy} onClick={retryCheck}>Check connection</Button>}
                            {isAdmin && !isLinear && !isBuiltInTelemetry && <Button variant="secondary" onClick={onEdit}>Edit</Button>}
                            {isAdmin && <Button variant="secondary" disabled={action.busy} onClick={() => save('active', { is_active: !connection.isActive })}>{connection.isActive ? 'Turn off' : 'Turn on'}</Button>}
                            {connection.canSignOut && connection.auth === 'oauth' && <Button variant="secondary" pending={action.isPending('sign-out')} pendingLabel="Signing out…" disabled={action.busy} onClick={() => action.run('sign-out', 'delete', signOut.url(connection.id), {}, { only: RELOAD })}>Sign out</Button>}
                            {isAdmin && !isLinear && !isBuiltInTelemetry && <Button variant="tertiary" className="text-fail" onClick={onRemove}>Remove</Button>}
                            {connection.toolsCheckedAt !== null && !isLinear && <span className="text-[12px] text-faint sm:ml-auto">Checked {formatAgo(connection.toolsCheckedAt)}</span>}
                        </div>
                        {(isAdmin || connection.accountMode === 'personal') && !isLinear && (
                            <Disclosure label="Last uses" className="mt-3">
                                <div className="mt-1"><ConnectionUses uses={connection.uses} connectionName={connection.name} /></div>
                            </Disclosure>
                        )}
                    </div>
                </div>
            </div>
        </li>
    );
}

/** The built-in row for Yak's own lookup tools. It has no settings. */
export function YakConnectionItem({ isOpen, onToggle }: { isOpen: boolean; onToggle: () => void }) {
    return (
        <li className="border-t border-hair first:border-t-0" data-testid="connection-yak">
            <div className={ROW}>
                <span className="grid size-8 shrink-0 place-items-center rounded-control bg-accent-soft" aria-hidden><YakMarkFace className="size-[22px]" /></span>
                <button type="button" aria-expanded={isOpen} aria-controls="connection-body-yak" onClick={onToggle} className={SUMMARY_BUTTON}>
                    <span className="block truncate text-[13.5px] font-medium">Yak</span>
                    <span className="block text-[12.5px] text-muted max-sm:line-clamp-2 sm:truncate">Find and read other threads, and see why one is stuck</span>
                </button>
                <span className="hidden w-44 shrink-0 text-[12.5px] leading-snug text-muted md:block">Everyone<span className="block text-faint">Only threads you can open</span></span>
                <span className={STATUS}><Badge tone="neutral">Built in</Badge></span>
                <ChevronRight className={`size-4 shrink-0 text-faint transition-transform duration-150 motion-reduce:transition-none ${isOpen ? 'rotate-90' : ''}`} aria-hidden />
            </div>
            <div className={`${COLLAPSE} ${isOpen ? 'grid-rows-[1fr]' : 'grid-rows-[0fr]'}`}>
                <div id="connection-body-yak" className="min-h-0 overflow-hidden" inert={!isOpen}>
                    <p className="px-4 pb-4 text-[13px] leading-relaxed text-muted sm:pl-[60px]">Look up other threads: their messages, state, pull requests and errors. It only reads, and only threads the person who asked can open.</p>
                </div>
            </div>
        </li>
    );
}
