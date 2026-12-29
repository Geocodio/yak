import { useEffect, useMemo, useRef, useState, type ReactNode } from 'react';
import { EverythingSoFar } from '@/components/ideas/screen/EverythingSoFar';
import { FirstPicture } from '@/components/ideas/screen/FirstPicture';
import { ReportSpot } from '@/threads/presence/ReportSpot';
import { useMultiplayer } from '@/threads/presence/threadPresence';
import { isAppNote, isSharedFileNote } from '@/types/thread-notes';
import { isOpenable, outputTargets, pickerTargets, targetFor } from '@/threads/output/outputTargets';
import { usePage } from '@inertiajs/react';
import { FileText } from 'lucide-react';
import { isWithoutRepository } from '@/threads/workspaceRepository';
import type { PanelProps } from '@/threads/panels';
import type { SharedProps } from '@/types/shared';
import { FollowChip } from './FollowChip';
import { AppSwitcher } from './AppSwitcher';
import { AppNotesUnavailable } from './AppNotesUnavailable';
import { AppPreviewView, type FramedPage } from './AppPreviewView';
import { PreviewFrame } from './PreviewFrame';
import { TextPageView } from './TextPageView';
import { TextViewSwitch } from './TextViewSwitch';
import { PreviewCard, PreviewStateCard } from './PreviewStateCard';
import { PreviewToolbar } from './PreviewToolbar';
import { SafariFallback } from './SafariFallback';
import { SharedFileView } from './SharedFileView';
import { VariantsView } from './VariantsView';
import { isOfferedDesign, showsVariantsFor, variantFiles } from '@/threads/decisions/decisionWords';
import { TargetSwitcher } from './TargetSwitcher';
import { addressFor, isDesktopSafari, previewViewFor, rememberedPreviewView, rememberPreviewView, textPageLanguage, type DeviceWidth, type PreviewView } from './previewState';
import { RequestsView } from './requests/RequestsView';
import { ViewSwitch } from './ViewSwitch';
import { PreviewTrouble } from './PreviewTrouble';
import { usePreviewTrouble } from './usePreviewTrouble';
import { usePreviewStatus } from './usePreviewStatus';
import type { ThreadPreviewApp, ThreadPreviewState } from '@/types/threads';

const LIVE_PILL_MILLISECONDS = 4_000;
const TARGET_KEY = 'yak.preview.target.';
const APP_KEY = 'yak.preview.app.';

/** What the person looked at last in this thread, for this browser tab only, so that a reload shows it again. */
function rememberedTarget(threadId: string): string | null {
    try {
        return window.sessionStorage.getItem(TARGET_KEY + threadId);
    } catch {
        return null;
    }
}

function rememberTarget(threadId: string, id: string | null): void {
    if (id === null) {
        return;
    }

    try {
        window.sessionStorage.setItem(TARGET_KEY + threadId, id);
    } catch {
        // Without storage the preview starts with its first choice again.
    }
}

/** The app that the person chose last in this sandbox, for this browser tab only. */
function rememberedApp(threadId: string): string | null {
    try {
        return window.sessionStorage.getItem(APP_KEY + threadId);
    } catch {
        return null;
    }
}

function rememberApp(threadId: string, name: string): void {
    try {
        window.sessionStorage.setItem(APP_KEY + threadId, name);
    } catch {
        // Without storage the preview starts with its default app again.
    }
}

/** The app to show: the remembered one, else the default, else the first; an app without an address is never chosen. */
function resolveApp(apps: ThreadPreviewApp[], remembered: string | null): ThreadPreviewApp | undefined {
    const reachable = apps.filter((candidate) => candidate.url !== null);

    return reachable.find((candidate) => candidate.name === remembered) ?? reachable.find((candidate) => candidate.isDefault) ?? reachable[0] ?? apps.find((candidate) => candidate.isDefault) ?? apps[0];
}

export function PreviewPanel({ decisions, composerState, thread, canDrive, onShowConversation, sharedFiles, notes, previewRequest, follow = null, onPersonNavigate, appNotes = null, apiRequestsVersion = 0, onAskYak, isIdea = false, onShownVariantsChange, onCompareVariants, comparedDecisionId = null }: PanelProps) {
    const preview = thread.preview;
    const hasRepository = !isWithoutRepository(thread);
    const docsUrl = usePage<SharedProps>().props.docs.baseUrl;
    const targets = useMemo(() => outputTargets(thread.id, preview.targets, sharedFiles ?? [], hasRepository, isIdea), [thread.id, preview.targets, sharedFiles, hasRepository, isIdea]);
    const [chosenId, setSelectedId] = useState<string | null>(() => previewRequest?.target ?? rememberedTarget(thread.id));
    // Two pages that wait for a pick come first, until the person looks at something else.
    const openChoice = decisions?.find((decision) => decision.kind === 'choice' && decision.state === 'variants');
    const choiceFile = openChoice === undefined ? null : variantFiles(openChoice, sharedFiles ?? []).a;
    const selectedId = chosenId ?? (choiceFile === null ? 'app' : `file:${choiceFile.id}`);
    useEffect(() => rememberTarget(thread.id, chosenId), [thread.id, chosenId]);
    const { isLayerOn } = useMultiplayer(thread);
    // On an idea, a pick in the row asks for the newest version, also of the page that shows an earlier one now.
    const [rowPicks, setRowPicks] = useState<{ count: number; leftRequestId: number | null }>({ count: 0, leftRequestId: null });
    const [view, setView] = useState<PreviewView>(() => previewViewFor(typeof window === 'undefined' ? '' : window.location.search, rememberedPreviewView(thread.id)));
    const chooseView = (next: PreviewView): void => {
        onPersonNavigate?.();
        setView(next);
        rememberPreviewView(thread.id, next);
    };
    const selected = targetFor(targets, selectedId);
    const target = preview.targets.find((candidate) => candidate.threadId === (selected.threadId ?? thread.id)) ?? preview.targets[0];
    const openNoteCounts = useMemo(() => {
        const counts: Record<string, number> = {};

        for (const note of notes?.notes ?? []) {
            if (isSharedFileNote(note) && ['ready', 'sent', 'outdated'].includes(note.state)) {
                counts[`file:${note.anchor.artifactId}`] = (counts[`file:${note.anchor.artifactId}`] ?? 0) + 1;
            } else if (isAppNote(note) && ['ready', 'sent', 'outdated'].includes(note.state)) {
                counts.app = (counts.app ?? 0) + 1;
            }
        }

        return counts;
    }, [notes?.notes]);

    useEffect(() => {
        if (previewRequest !== null && previewRequest !== undefined) {
            setSelectedId(previewRequest.target);
            if (previewRequest.target === 'app' || previewRequest.apiRequestId !== undefined) {
                const ownerId = previewRequest.target.startsWith('thread:') ? previewRequest.target.slice('thread:'.length) : thread.id;
                const own = preview.targets.find((candidate) => candidate.threadId === ownerId) ?? preview.targets[0];
                const requested = own.apps.find((candidate) => (previewRequest.app == null ? candidate.isDefault : candidate.name === previewRequest.app));

                // The API view needs no running app: the request's own app is selected even when it has no URL.
                if (requested !== undefined && (requested.url !== null || previewRequest.apiRequestId !== undefined)) {
                    rememberApp(own.threadId, requested.name);
                    setChosenApps((chosen) => ({ ...chosen, [own.threadId]: requested.name }));
                }
            }
            if (previewRequest.path !== undefined && previewRequest.path !== null) {
                setPath(previewRequest.path);
            }
            // A request opens the API view; a page of the app, such as the page of a note, opens the page.
            if (previewRequest.apiRequestId !== undefined) {
                setView('requests');
                rememberPreviewView(thread.id, 'requests');
            } else if (previewRequest.path !== undefined && previewRequest.path !== null) {
                setView('page');
                rememberPreviewView(thread.id, 'page');
            }
        }
    // oxlint-disable-next-line react-hooks/exhaustive-deps -- applies each preview request once, keyed on its id
    }, [previewRequest?.id]);

    const choiceFileIds = openChoice === undefined ? [] : Object.values(variantFiles(openChoice, sharedFiles ?? [])).flatMap((file) => (file === null ? [] : [file.id]));
    const listed = pickerTargets(targets, choiceFileIds);
    const choiceTarget = listed.find((entry) => entry.kind === 'choice');
    const isChoiceSelected = selected.file !== null && choiceFileIds.includes(selected.file.id);
    const selectTarget = (id: string): void => {
        onPersonNavigate?.(id);
        if (isIdea) {
            setRowPicks(({ count }) => ({ count: count + 1, leftRequestId: previewRequest?.id ?? null }));
        }
        pathsByApp.current[`${target.threadId}:${app?.name}`] = path;
        const next = preview.targets.find((candidate) => candidate.threadId === (targets.find((entry) => entry.id === id)?.threadId ?? thread.id));
        setPath(next === undefined ? '/' : pathOn(next));
        setSelectedId(id);
    };
    // The row under the picture of an idea lists the same things with their pictures.
    const picker = !isIdea && listed.length >= 2 ? <TargetSwitcher targets={listed} selectedId={isChoiceSelected && choiceTarget !== undefined ? choiceTarget.id : selected.id} onSelect={selectTarget} openNoteCounts={choiceTarget === undefined ? openNoteCounts : { ...openNoteCounts, [choiceTarget.id]: choiceFileIds.reduce((sum, id) => sum + (openNoteCounts[`file:${id}`] ?? 0), 0) }} /> : null;
    // While a decision waits for a pick, the file it is about shows both variants instead of itself.
    const selectedFile = selected.kind === 'file' ? selected.file : null;
    const variantsDecision = selectedFile === null ? undefined : decisions?.find((decision) => showsVariantsFor(decision, selectedFile));
    const waitingChoiceId = useRef<number | null>(null);
    // After the pick, wherever it was made, the picked page is the one to look at.
    useEffect(() => {
        if (variantsDecision !== undefined) {
            waitingChoiceId.current = variantsDecision.id;

            return;
        }

        const settled = decisions?.find((decision) => decision.id === waitingChoiceId.current);
        waitingChoiceId.current = null;

        if (settled !== undefined && (settled.pick === 'a' || settled.pick === 'b')) {
            const picked = variantFiles(settled, sharedFiles ?? [])[settled.pick];

            if (picked !== null) {
                setSelectedId(`file:${picked.id}`);
            }
        }
    // oxlint-disable-next-line react-hooks/exhaustive-deps -- acts when the waiting decision appears or settles, not on every new decisions list
    }, [variantsDecision]);
    const apps = target.apps;
    const [chosenApps, setChosenApps] = useState<Record<string, string | null>>({});
    const appOf = (candidate: typeof target) => resolveApp(candidate.apps, chosenApps[candidate.threadId] ?? rememberedApp(candidate.threadId));
    const app = appOf(target);
    const pathsByApp = useRef<Record<string, string>>({});
    /** The path to show on a sandbox: the one its app had last, else the app's own. */
    const pathOn = (candidate: typeof target): string => {
        const shown = appOf(candidate);

        return shown === undefined ? '/' : (pathsByApp.current[`${candidate.threadId}:${shown.name}`] ?? shown.path);
    };
    const chooseApp = (name: string): void => {
        const next = apps.find((candidate) => candidate.name === name);

        if (next === undefined || next.url === null || app === undefined || next.name === app.name) {
            return;
        }

        onPersonNavigate?.();
        pathsByApp.current[`${target.threadId}:${app.name}`] = path;
        rememberApp(target.threadId, name);
        setChosenApps((chosen) => ({ ...chosen, [target.threadId]: name }));
        setPath(pathsByApp.current[`${target.threadId}:${name}`] ?? next.path);
    };
    const initial = useMemo(() => ({ state: target.state as ThreadPreviewState, url: target.url }), [target.state, target.url]);
    // Without a repository there is no app to run: the panel is for the pages that Yak shares. An idea can have an app of its own.
    const isEmpty = selected.kind === 'app' && (isIdea ? !isOpenable(target.state) : !hasRepository);
    // The API view only reads: it never wakes the sandbox or keeps it awake. A send does that on the server.
    // An app without an API has no API view: the browser shows instead, and the choice returns with an app that has one.
    const isRequestsShown = view === 'requests' && app?.hasApi === true && (selected.kind === 'app' || selected.kind === 'thread') && !isEmpty;
    const { status, restoring, requestRestore, requestRetry } = usePreviewStatus(target.threadId, initial, selected.kind !== 'file' && !isEmpty && !isRequestsShown);
    const [path, setPath] = useState(app?.path ?? '/');
    const [device, setDevice] = useState<DeviceWidth>('desktop');
    const [reloadKey, setReloadKey] = useState(0);
    const [isTextRaw, setIsTextRaw] = useState(false);
    const [isLiveShown, setIsLiveShown] = useState(false);
    const [loadedFrame, setLoadedFrame] = useState<string | null>(null);

    useEffect(() => {
        if (reloadKey === 0) {
            return;
        }

        setIsLiveShown(true);
        const timer = setTimeout(() => setIsLiveShown(false), LIVE_PILL_MILLISECONDS);

        return () => clearTimeout(timer);
    }, [reloadKey]);

    const baseUrl = (apps.length >= 2 ? app?.url : null) ?? status.url ?? target.url;
    const host = baseUrl === null ? null : new URL(baseUrl).host;
    const isReady = status.state === 'ready' && status.url !== null;
    const useFallback = isReady && preview.safariFallback && isDesktopSafari(navigator.userAgent);
    const address = baseUrl === null ? null : addressFor(baseUrl, path);
    const textLanguage = textPageLanguage(path);
    // The frame is loading from a new address or reload until its load event fires for that same address and reload.
    // A change of the #fragment alone fires no load event, so the key leaves it out.
    const frameKey = `${address?.split('#')[0]}|${reloadKey}`;
    const isFrameLoading = isReady && address !== null && !useFallback && textLanguage === null && loadedFrame !== frameKey;
    const markFrameLoaded = () => setLoadedFrame(frameKey);
    const [framedPage, setFramedPage] = useState<FramedPage>({ isReady: false, startCount: 0, state: null, location: null });
    const isNotesOnApp = appNotes !== null && notes !== undefined && selected.kind === 'app' && textLanguage === null;
    const isFrameShown = isReady && address !== null && !useFallback && selected.kind !== 'file' && !isEmpty && !isRequestsShown;
    const { trouble, dismiss } = usePreviewTrouble({ isShown: isFrameShown, frameKey, isLoading: isFrameLoading, isPageReady: isNotesOnApp && framedPage.isReady, startCount: framedPage.startCount, page: isNotesOnApp ? framedPage.state : null });
    // On an idea, an own app that cannot open only stands in for the empty picture.
    const rowTargets = targets.filter((entry) => entry.kind !== 'app' || isOpenable(entry.state ?? ''));
    const toolbarFor = (switches: { noteToggle?: ReactNode; pointerToggle?: ReactNode }) => (
        <PreviewToolbar
            picker={picker}
            apps={apps.length >= 2 ? <AppSwitcher apps={apps} selectedName={app?.name ?? ''} onSelect={chooseApp} /> : null}
            following={follow === null ? null : <FollowChip person={follow.person} onStop={follow.onStop} />}
            viewSwitch={((selected.kind === 'app' && !isEmpty) || selected.kind === 'thread') && app?.hasApi === true ? <ViewSwitch view={view} onChange={chooseView} /> : null}
            isRequestsShown={isRequestsShown}
            host={host}
            path={path}
            onPathChange={setPath}
            onReload={() => setReloadKey((key) => key + 1)}
            device={device}
            onDeviceChange={setDevice}
            openUrl={isReady ? address : null}
            isEnabled={isReady}
            isLoading={isFrameLoading}
            docsUrl={docsUrl}
            textSwitch={isReady && textLanguage !== null ? <TextViewSwitch isRaw={isTextRaw} onChange={setIsTextRaw} /> : null}
            {...switches}
        />
    );
    const troubleCard = trouble === null || address === null ? null : <PreviewTrouble trouble={trouble} threadId={target.threadId} canDrive={canDrive} address={address} path={framedPage.location ?? path} onReload={() => setReloadKey((key) => key + 1)} onDismiss={dismiss} />;
    const livePill = isLiveShown && trouble === null ? (
        <span
            className="pointer-events-none absolute bottom-3 left-1/2 inline-flex -translate-x-1/2 items-center gap-1.5 rounded-pill border border-hair bg-panel px-3 py-1 text-[12px] text-body shadow-sm"
            role="status"
            data-testid="preview-live-pill"
        >
            <span className="size-1.5 rounded-pill bg-ok" aria-hidden="true" />
            Live, just reloaded
        </span>
    ) : null;

    return (
        <div className="flex min-h-0 flex-1 flex-col" data-testid="preview-panel" data-state={status.state}>
            {variantsDecision !== undefined && variantsDecision.id === comparedDecisionId ? null : selected.kind === 'file' && selected.file !== null && notes !== undefined && variantsDecision !== undefined ? (
                <VariantsView
                    key={variantsDecision.id}
                    thread={thread}
                    decision={variantsDecision}
                    openVariant={selectedFile !== null && variantFiles(variantsDecision, sharedFiles ?? []).b?.id === selectedFile.id ? 'b' : 'a'}
                    openToken={previewRequest?.id ?? 0}
                    onCompare={onCompareVariants === undefined ? undefined : () => onCompareVariants(variantsDecision)}
                    onShownChange={onShownVariantsChange}
                    files={variantFiles(variantsDecision, sharedFiles ?? [])}
                    notes={notes}
                    isLayerOn={isLayerOn}
                    isWorking={composerState === 'working'}
                    lead={picker}
                />
            ) : selected.kind === 'file' && selected.file !== null && notes !== undefined ? (
                <SharedFileView
                    key={selected.file.id}
                    file={selected.file}
                    isDesign={isOfferedDesign(decisions ?? [], selected.file.name)}
                    notes={notes}
                    isLayerOn={isLayerOn}
                    picker={picker}
                    thread={thread}
                    focusNoteNumber={previewRequest?.target === selected.id && previewRequest.id !== rowPicks.leftRequestId ? previewRequest.noteNumber : null}
                    focusToken={(previewRequest?.id ?? 0) + rowPicks.count}
                    follow={follow}
                    idea={isIdea ? { version: previewRequest?.target === selected.id && previewRequest.id !== rowPicks.leftRequestId ? (previewRequest.version ?? null) : null, onVersionPick: (isEarlier) => onPersonNavigate?.(selected.id, isEarlier), onAskYak } : null}
                />
            ) : isEmpty && isIdea ? (
                <FirstPicture />
            ) : isEmpty ? (
                <PreviewCard testId="preview-empty" icon={<FileText size={17} aria-hidden="true" />} title="No page yet" subtitle="Pages that Yak shares here open in this panel." />
            ) : isRequestsShown ? (
                <>
                    {toolbarFor({})}
                    <RequestsView
                        key={`${target.threadId}:${app?.name ?? 'default'}`}
                        thread={thread}
                        targetThreadId={target.threadId}
                        canDrive={canDrive}
                        notes={notes}
                        openRequestId={previewRequest?.target === selected.id ? (previewRequest.apiRequestId ?? null) : null}
                        openResponseId={previewRequest?.target === selected.id ? (previewRequest.apiResponseId ?? null) : null}
                        openCompareWithId={previewRequest?.target === selected.id ? (previewRequest.apiCompareWithId ?? null) : null}
                        openToken={previewRequest?.id ?? 0}
                        onAskYak={onAskYak}
                        follow={follow}
                        appName={app?.name ?? 'default'}
                        host={host}
                        version={apiRequestsVersion}
                    />
                </>
            ) : (
                <>
            <ReportSpot spot={isReady && address !== null && !useFallback ? { target: selected.id, path } : null} />
            {isReady && address !== null && !useFallback && isNotesOnApp ? (
                <AppPreviewView
                    thread={thread}
                    notes={notes}
                    isLayerOn={isLayerOn}
                    address={address}
                    path={path}
                    app={app === undefined || app.isDefault ? null : app.name}
                    device={device}
                    reloadKey={reloadKey}
                    title={`Preview of ${target.title}`}
                    appNotes={appNotes}
                    focusNoteNumber={previewRequest?.target === selected.id ? previewRequest.noteNumber : null}
                    focusToken={previewRequest?.id ?? 0}
                    renderToolbar={toolbarFor}
                    overlay={livePill}
                    trouble={troubleCard}
                    onPageChange={setFramedPage}
                    onFrameLoaded={markFrameLoaded}
                />
            ) : (
                <>
                    {toolbarFor({})}

                    {isReady && address !== null ? (
                        useFallback ? (
                            <SafariFallback url={address} host={host} notesLine={isNotesOnApp ? <AppNotesUnavailable reason="safari" appNotes={appNotes} variant="inline" /> : null} />
                        ) : (
                            <div className="relative flex min-h-0 flex-1 flex-col">
                                {textLanguage === null ? (
                                    <PreviewFrame src={address} device={device} reloadKey={reloadKey} title={`Preview of ${target.title}`} onLoad={markFrameLoaded} />
                                ) : (
                                    <TextPageView src={address} language={textLanguage} device={device} reloadKey={reloadKey} title={`Preview of ${target.title}`} isRaw={isTextRaw} />
                                )}
                                {troubleCard}
                                {livePill}
                            </div>
                        )
                    ) : (
                <PreviewStateCard
                    state={status.state}
                    threadId={target.threadId}
                    preview={preview}
                    canDrive={canDrive}
                    canRestore={target.canRestore}
                    log={status.log}
                    error={status.error}
                    isRestoring={restoring}
                    onRestore={requestRestore}
                    onRetry={requestRetry}
                    setup={target.threadId === thread.id ? preview.setup : null}
                    onShowConversation={onShowConversation}
                />
                    )}
                </>
            )}
                </>
            )}
            {isIdea && (sharedFiles ?? []).length + rowTargets.length > 0 && <EverythingSoFar files={sharedFiles ?? []} targets={rowTargets.map((entry) => (entry.id === selected.id && entry.state !== null ? { ...entry, state: status.state } : entry))} selectedId={isEmpty ? null : selected.id} onSelect={selectTarget} onAskYak={onAskYak} />}
        </div>
    );
}
