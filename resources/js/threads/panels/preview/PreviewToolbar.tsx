import { Tooltip, cn } from '@geocodio/console-ui';
import { CircleHelp, ExternalLink, Lock, Monitor, RefreshCw, Smartphone, Tablet } from 'lucide-react';
import { useEffect, useState, type ComponentType, type ReactNode } from 'react';
import { CopyButton } from '@/components/threads/environment/LinkActions';
import type { DeviceWidth } from './previewState';

const DEVICES: {
    id: DeviceWidth;
    label: string;
    icon: ComponentType<{ size?: number }>;
}[] = [
    { id: 'phone', label: 'Phone width, 390 px', icon: Smartphone },
    { id: 'tablet', label: 'Tablet width, 768 px', icon: Tablet },
    { id: 'desktop', label: 'Full width', icon: Monitor },
];

type Props = {
    host: string | null;
    path: string;
    onPathChange: (path: string) => void;
    onReload: () => void;
    device: DeviceWidth;
    onDeviceChange: (device: DeviceWidth) => void;
    openUrl: string | null;
    isEnabled: boolean;
    /** The frame has not fired its load event yet: a thin bar runs along the address field. */
    isLoading?: boolean;
    /** The Preview docs, behind the question mark at the end of the bar. */
    docsUrl: string;
    /** The Highlighted and Raw switch of a text page; null for a page of the app. */
    textSwitch?: ReactNode;
    /** The target picker, first in the bar. */
    picker?: ReactNode;
    /** The app switcher of the chosen sandbox; null with one app. */
    apps?: ReactNode;
    /** The chip that says a teammate is followed; null when nobody is. */
    following?: ReactNode;
    /** The Add note switch of the running app; placed after the address field. */
    noteToggle?: ReactNode;
    /** The pointer switch; null while nobody else is on the app. */
    pointerToggle?: ReactNode;
    /** The Browser and API switch; null for a shared file and while no page is shared. */
    viewSwitch?: ReactNode;
    /** The API view is shown: the bar keeps the pickers and the switch, and drops the address and the page widths. */
    isRequestsShown?: boolean;
};

export function PreviewToolbar({ host, path, onPathChange, onReload, device, onDeviceChange, openUrl, isEnabled, isLoading = false, docsUrl, textSwitch = null, picker, apps = null, following = null, noteToggle = null, pointerToggle = null, viewSwitch = null, isRequestsShown = false }: Props) {
    const [draft, setDraft] = useState(path);

    useEffect(() => setDraft(path), [path]);

    if (isRequestsShown) {
        return (
            <div className="@container flex shrink-0 items-center gap-2 border-b border-hair px-3 py-2" data-testid="preview-toolbar" data-follow-bar>
                {picker}
                {apps}
                {following}
                {viewSwitch}
                <span className="flex-1" />
                <DocsLink url={docsUrl} />
            </div>
        );
    }

    return (
        <div className="@container flex shrink-0 items-center gap-2 border-b border-hair px-3 py-2" data-testid="preview-toolbar" data-follow-bar>
            {picker}
            {apps}
            {following}
            {viewSwitch}
            <button
                type="button"
                onClick={onReload}
                disabled={!isEnabled}
                aria-label="Reload the preview"
                data-testid="preview-reload"
                className="cursor-pointer text-muted hover:text-body disabled:cursor-default disabled:opacity-40"
            >
                <RefreshCw size={14} />
            </button>

            <form
                className="relative flex min-w-0 flex-1 items-center gap-2 overflow-hidden rounded-chip border border-hair bg-app px-2.5 py-1"
                onSubmit={(event) => {
                    event.preventDefault();
                    onPathChange(draft);
                }}
            >
                <Tooltip label="Only people signed in to Yak can open this address.">
                    <span className="inline-flex shrink-0 text-muted @max-[36rem]:hidden" aria-label="Private address" role="img">
                        <Lock size={12} />
                    </span>
                </Tooltip>
                {openUrl !== null ? (
                    <a href={openUrl} target="_blank" rel="noopener noreferrer" className="min-w-0 max-w-[45%] shrink truncate font-mono text-[12px] text-accent-text hover:underline" data-testid="preview-host">
                        {host ?? 'preview'}
                    </a>
                ) : (
                    <span className="min-w-0 max-w-[45%] shrink truncate font-mono text-[12px] text-muted" data-testid="preview-host">
                        {host ?? 'preview'}
                    </span>
                )}
                <input
                    value={draft}
                    onChange={(event) => setDraft(event.target.value)}
                    disabled={!isEnabled}
                    aria-label="Path"
                    spellCheck={false}
                    className="min-w-8 flex-1 bg-transparent font-mono text-[12px] text-body outline-none"
                    data-testid="preview-path"
                />
                {isLoading && (
                    <span className="pointer-events-none absolute inset-x-0 bottom-0 h-0.5 overflow-hidden" role="progressbar" aria-label="Loading the preview" data-testid="preview-loading">
                        <span className="block h-full w-2/5 animate-[preview-loading_1.2s_ease-in-out_infinite] bg-accent motion-reduce:w-full motion-reduce:animate-none motion-reduce:opacity-60" />
                    </span>
                )}
                {openUrl !== null && <CopyButton text={openUrl} label="preview URL" className="size-6 @max-[36rem]:hidden" testId="preview-copy" />}
            </form>

            {pointerToggle}
            {noteToggle}
            {textSwitch}

            <div role="radiogroup" aria-label="Preview width" className="flex shrink-0 gap-px rounded-chip border border-hair bg-hair @max-[36rem]:hidden">
                {DEVICES.map(({ id, label, icon: Icon }) => (
                    <Tooltip key={id} label={label}>
                        <button
                            type="button"
                            role="radio"
                            aria-checked={device === id}
                            aria-label={label}
                            onClick={() => onDeviceChange(id)}
                            data-testid={`preview-width-${id}`}
                            className={cn('cursor-pointer bg-app px-2 py-1', device === id ? 'text-body' : 'text-muted hover:text-body')}
                        >
                            <Icon size={14} />
                        </button>
                    </Tooltip>
                ))}
            </div>

            {openUrl !== null ? (
                <a href={openUrl} target="_blank" rel="noreferrer" aria-label="Open in a new tab" data-testid="preview-open" className="shrink-0 text-muted hover:text-body">
                    <ExternalLink size={14} />
                </a>
            ) : (
                <span className="shrink-0 text-faint" aria-hidden="true">
                    <ExternalLink size={14} />
                </span>
            )}
            <DocsLink url={docsUrl} />
        </div>
    );
}

function DocsLink({ url }: { url: string }) {
    return (
        <Tooltip label="Preview docs">
            <a href={url} target="_blank" rel="noreferrer" aria-label="Preview docs" data-testid="preview-docs" className="shrink-0 text-muted hover:text-body">
                <CircleHelp size={14} />
            </a>
        </Tooltip>
    );
}
