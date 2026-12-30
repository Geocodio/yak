import { Button, Dialog, Textarea, cn } from '@geocodio/console-ui';
import { usePage } from '@inertiajs/react';
import { Bookmark, BookmarkCheck } from 'lucide-react';
import { useState } from 'react';
import { decisionTextOf } from '@/components/projects/thread/decisionText';
import { useThreadProjectData } from '@/components/projects/thread/useThreadProject';
import { useEmbed } from '@/embed/useEmbed';
import { useRouterAction } from '@/lib/useRouterAction';
import { store } from '@/routes/projects/decisions';
import type { ProjectRef } from '@/types/projects';
import type { PageProps, SharedProps } from '@/types/shared';
import type { ThreadMessage } from '@/types/threads';

function KeepDialog({ project, threadId, source, initialText, onClose }: { project: ProjectRef; threadId: string; source: string; initialText: string; onClose: () => void }) {
    const [text, setText] = useState(initialText);
    const [error, setError] = useState<string | null>(null);
    const { run, isPending } = useRouterAction();
    const save = () => run('keep', 'post', store.url(project.id), { text: text.trim(), thread: threadId, source }, {
        preserveState: true,
        onSuccess: (page) => { if (!(page.props as unknown as PageProps).flash.error) { onClose(); } },
        onError: (errors) => setError(Object.values(errors)[0] ?? 'Could not keep the decision. Try again.'),
    });

    return (
        <Dialog open onOpenChange={onClose} title="Keep as a decision" description={`Every thread in ${project.name} follows it from its next message.`} width="w-[620px]" data-testid="keep-decision-dialog">
            <Textarea
                value={text}
                onChange={(event) => { setText(event.target.value); setError(null); }}
                onKeyDown={(event) => { if (event.key === 'Enter' && (event.metaKey || event.ctrlKey) && text.trim() !== '') { event.preventDefault(); save(); } }}
                autoFocus
                rows={3}
                maxLength={2000}
                aria-label="The decision"
                aria-invalid={error !== null}
                className="w-full text-[13.5px] max-sm:text-[16px]"
                data-testid="keep-decision-text"
            />
            {error !== null && <p role="alert" className="mt-1.5 mb-0 text-[12.5px] text-fail">{error}</p>}
            <Button variant="primary" onClick={save} pending={isPending('keep')} disabled={text.trim() === ''} className="mt-4 max-sm:h-11" data-testid="keep-decision-save">Keep it</Button>
        </Dialog>
    );
}

/** "Keep as a decision" under a message or an answer of the viewer. Under the newest one it always shows, under the others when the pointer or the focus is there. */
export function KeepAsDecision({ message, threadId, isNewest }: { message: ThreadMessage; threadId: string; isNewest: boolean }) {
    const data = useThreadProjectData();
    const { auth } = usePage<SharedProps>().props;
    const [isOpen, setIsOpen] = useState(false);
    // The phone's web view has no right to change a project.
    const isEmbed = useEmbed() !== null;
    const source = message.uuid ?? message.id;
    const text = decisionTextOf(message, auth.user?.id ?? null);

    if (data?.current == null || data.current.isClosed || isEmbed || text === null) {
        return null;
    }

    if (data.keptSources?.includes(source)) {
        return <p className="mt-1.5 mb-0 flex items-center gap-1.5 text-[12.5px] text-muted" data-testid="kept-decision"><BookmarkCheck size={13} aria-hidden />Kept as a decision</p>;
    }

    return (
        <>
            <button type="button" onClick={() => setIsOpen(true)} className={cn('mt-1.5 inline-flex h-6 cursor-pointer items-center gap-1.5 rounded-control text-[12.5px] text-muted hover:text-body max-sm:h-9', !isNewest && '-mb-7.5 opacity-0 group-hover/message:opacity-100 focus-visible:opacity-100 pointer-coarse:mb-0 pointer-coarse:opacity-100')} data-testid="keep-decision">
                <Bookmark size={13} aria-hidden />Keep as a decision
            </button>
            {isOpen && <KeepDialog project={data.current} threadId={threadId} source={source} initialText={text} onClose={() => setIsOpen(false)} />}
        </>
    );
}
