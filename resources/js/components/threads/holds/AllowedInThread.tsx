import { cn, Sheet, Spinner, toast, type MenuItemSpec } from '@geocodio/console-ui';
import { router, usePage } from '@inertiajs/react';
import { KeyRound, ShieldCheck, X } from 'lucide-react';
import { useRef, useState } from 'react';
import ThreadAllowanceController from '@/actions/App/Http/Controllers/Threads/ThreadAllowanceController';
import ThreadSecretController from '@/actions/App/Http/Controllers/Threads/ThreadSecretController';
import { csrfToken } from '@/lib/csrfToken';
import type { StepHold, ThreadAllowance } from '@/types/threads';
import type { SharedSecret } from '@/types/threadSecrets';
import { Timestamp } from '../conversation/Timestamp';
import { PersonAvatar } from '../environment/PersonAvatar';
import { EASE_OUT_QUART, isMotionReduced } from './HeldStepCard';
import { scopeLabel } from './holdReply';

const TITLE = 'Allowed in this thread';

type AllowedProps = { thread: { id: string }; allowances?: ThreadAllowance[]; holds?: StepHold[]; secrets?: SharedSecret[] };

/** The allowances of the page's thread; the list shows once the thread has held a step, so an empty one reads None. */
export function useAllowedInThread(): { threadId: string; allowances: ThreadAllowance[]; secrets: SharedSecret[]; isShown: boolean } {
    const { thread, allowances = [], holds = [], secrets = [] } = usePage<AllowedProps & Record<string, unknown>>().props;

    return { threadId: thread.id, allowances, secrets, isShown: allowances.length > 0 || holds.length > 0 || secrets.length > 0 };
}

/** The header menu's way to the list, with how many statements count now. */
export function allowedMenuItem(count: number, onSelect: () => void): MenuItemSpec {
    return {
        key: 'allowed',
        // Menu types labels as strings but renders whatever it is given.
        label: (
            <span className="flex min-w-0 items-center gap-3">
                <span className="min-w-0 flex-1 truncate">{TITLE}</span>
                {count > 0 && <span className="text-[12px] text-muted tabular-nums" data-testid="thread-menu-allowed-count">{count}</span>}
            </span>
        ) as unknown as string,
        icon: <ShieldCheck size={14} />,
        onSelect,
        testId: 'thread-menu-allowed',
    };
}

/** Folds a row to nothing while it fades; Reduce Motion drops it at once. */
async function collapse(node: HTMLElement | null): Promise<void> {
    if (node === null || isMotionReduced()) {
        return;
    }

    node.style.overflow = 'hidden';
    await node.animate([{ height: `${node.offsetHeight}px`, opacity: 1 }, { height: '0px', opacity: 0, paddingTop: '0px', paddingBottom: '0px' }], { duration: 180, easing: EASE_OUT_QUART }).finished;
}

async function deleteAllowance(threadId: string, allowanceId: string): Promise<'removed' | 'forbidden' | 'failed'> {
    try {
        const response = await fetch(ThreadAllowanceController.destroy.url({ thread: threadId, allowance: allowanceId }), {
            method: 'DELETE',
            credentials: 'same-origin',
            headers: { Accept: 'application/json', 'X-XSRF-TOKEN': csrfToken() },
        });

        return response.ok ? 'removed' : response.status === 403 ? 'forbidden' : 'failed';
    } catch {
        return 'failed';
    }
}

function AllowanceRow({ allowance, threadId, isLarge, onRemoved }: { allowance: ThreadAllowance; threadId: string; isLarge: boolean; onRemoved: (id: string) => void }) {
    const [isPending, setIsPending] = useState(false);
    const row = useRef<HTMLLIElement>(null);
    const label = scopeLabel(allowance.scope);

    const remove = async () => {
        setIsPending(true);
        const result = await deleteAllowance(threadId, allowance.id);

        if (result === 'removed') {
            await collapse(row.current);
            onRemoved(allowance.id);

            return;
        }

        setIsPending(false);

        if (result === 'forbidden') {
            router.reload({ only: ['allowances'] });
        } else {
            toast.error("Couldn't remove");
        }
    };

    return (
        <li ref={row} className="flex items-center gap-2 py-1.5" data-testid="allowance">
            <div className="min-w-0 flex-1">
                <q className="block text-[13px] leading-[18px] text-body [quotes:none] wrap-anywhere" data-testid="allowance-scope">
                    {label}
                </q>
                <span className="mt-0.5 flex items-center gap-1.5 text-[12px] text-muted">
                    {allowance.by !== null && <PersonAvatar name={allowance.by.name} avatarUrl={allowance.by.avatarUrl} size={16} colour={allowance.by.colour} initials={allowance.by.initials} />}
                    <span className="min-w-0 truncate">
                        {allowance.by?.firstName}
                        {allowance.by !== null && allowance.at !== null && ' · '}
                        {allowance.at !== null && <Timestamp at={allowance.at} />}
                    </span>
                </span>
            </div>
            {allowance.canRemove && (
                <button
                    type="button"
                    onClick={remove}
                    disabled={isPending}
                    aria-busy={isPending || undefined}
                    aria-label={`Remove: ${label}`}
                    className={cn('inline-flex shrink-0 cursor-pointer items-center justify-center rounded-[6px] text-muted transition-colors duration-(--duration-quick) hover:bg-panel-2 hover:text-body disabled:cursor-default disabled:hover:bg-transparent motion-reduce:transition-none', isLarge ? 'size-11' : 'size-[26px]')}
                    data-testid="allowance-remove"
                >
                    {isPending ? <Spinner size="sm" /> : <X size={14} aria-hidden />}
                </button>
            )}
        </li>
    );
}

/** A key the thread has. Removing it takes it out of the next command; what Claude saw stays seen. */
function SecretRow({ secret, threadId, isLarge }: { secret: SharedSecret; threadId: string; isLarge: boolean }) {
    const [isPending, setIsPending] = useState(false);
    const remove = () => router.delete(ThreadSecretController.destroy.url({ thread: threadId, secret: secret.id }), {
        preserveScroll: true,
        preserveState: true,
        onStart: () => setIsPending(true),
        onFinish: () => setIsPending(false),
        onSuccess: () => toast.success(secret.isHidden ? `Removed: ${secret.label}` : `Removed: ${secret.label}. Claude may have seen the key, so replace it if you are not sure.`),
        onError: () => toast.error("Couldn't remove"),
    });

    return (
        <li className="flex items-center gap-2 py-1.5" data-testid="shared-secret">
            <KeyRound size={14} className="shrink-0 self-start mt-0.5 text-muted" aria-hidden />
            <div className="min-w-0 flex-1">
                <span className="block text-[13px] leading-[18px] text-body wrap-anywhere">{secret.label}</span>
                <span className="mt-0.5 block text-[12px] text-muted wrap-anywhere">
                    {secret.isHidden ? `Only to ${secret.hosts.join(', ')}` : 'Claude can see it'}
                    {secret.isHidden && secret.isForPersonOnly && `, for messages of ${secret.personName ?? 'one person'}`}
                    {' · '}
                    {secret.personName !== null && `${secret.personName}, `}
                    <Timestamp at={secret.at} />
                </span>
            </div>
            {secret.canRemove && (
                <button
                    type="button"
                    onClick={remove}
                    disabled={isPending}
                    aria-busy={isPending || undefined}
                    aria-label={`Remove the key: ${secret.label}`}
                    className={cn('inline-flex shrink-0 cursor-pointer items-center justify-center rounded-[6px] text-muted transition-colors duration-(--duration-quick) hover:bg-panel-2 hover:text-body disabled:cursor-default disabled:hover:bg-transparent motion-reduce:transition-none', isLarge ? 'size-11' : 'size-[26px]')}
                    data-testid="shared-secret-remove"
                >
                    {isPending ? <Spinner size="sm" /> : <X size={14} aria-hidden />}
                </button>
            )}
        </li>
    );
}

/**
 * The keys the thread has, and the statements that count now, each with who allowed it and when. A person who may answer held steps takes one back,
 * which sends `You may no longer …` as their message; the row folds away and both counts drop.
 */
function AllowedList({ isLarge = false, headingId }: { isLarge?: boolean; headingId?: string }) {
    const { threadId, allowances, secrets } = useAllowedInThread();
    const [removed, setRemoved] = useState<string[]>([]);
    const [announcement, setAnnouncement] = useState('');
    const shown = allowances.filter((allowance) => !removed.includes(allowance.id));

    const onRemoved = (id: string) => {
        const allowance = allowances.find((candidate) => candidate.id === id);
        setRemoved((ids) => [...ids, id]);
        setAnnouncement(allowance === undefined ? '' : `Removed: ${scopeLabel(allowance.scope)}`);
        router.reload({ only: ['allowances', 'messages'] });
    };

    return (
        <>
            <h3 id={headingId} tabIndex={-1} className="mt-0 mb-2 flex min-h-5 items-center gap-1.5 text-[13px] font-semibold text-body outline-none">
                <ShieldCheck size={14} className="shrink-0 text-muted" aria-hidden />
                {TITLE}
                {shown.length + secrets.length > 0 && (
                    <span className="font-medium text-muted tabular-nums" data-testid="allowed-count">
                        {shown.length + secrets.length}
                    </span>
                )}
            </h3>
            {shown.length + secrets.length > 0 ? (
                <ul className="m-0 flex list-none flex-col p-0">
                    {secrets.map((secret) => (
                        <SecretRow key={`secret-${secret.id}`} secret={secret} threadId={threadId} isLarge={isLarge} />
                    ))}
                    {shown.map((allowance) => (
                        <AllowanceRow key={allowance.id} allowance={allowance} threadId={threadId} isLarge={isLarge} onRemoved={onRemoved} />
                    ))}
                </ul>
            ) : (
                <span className="row-enter block text-[13px] text-muted" data-testid="allowed-none">
                    None
                </span>
            )}
            <p role="status" className="sr-only">
                {announcement}
            </p>
        </>
    );
}

export const ALLOWED_GROUP_ID = 'overview-allowed';

/** The Overview rail's group of allowed statements. */
export function AllowedGroup() {
    const { isShown } = useAllowedInThread();

    return isShown ? (
        <section className="border-b border-hair px-4 py-3.5 last:border-b-0" data-testid="overview-allowed">
            <AllowedList headingId={ALLOWED_GROUP_ID} />
        </section>
    ) : null;
}

/** The same list on a phone, as a sheet from the header menu. */
export function AllowedSheet({ open, onOpenChange }: { open: boolean; onOpenChange: (open: boolean) => void }) {
    return (
        <Sheet open={open} onOpenChange={onOpenChange} side="bottom" title={TITLE} hideTitle data-testid="allowed-sheet">
            <div className="pb-2">
                <AllowedList isLarge />
            </div>
        </Sheet>
    );
}
