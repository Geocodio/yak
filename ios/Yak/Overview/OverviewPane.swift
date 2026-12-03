import SwiftUI
import YakKit

extension PaneDescriptor {
    static let overview = PaneDescriptor(
        id: .overview, name: "pane.overview", symbol: "list.bullet.rectangle",
        content: { thread in AnyView(OverviewPane(thread: thread)) },
        barRow: { _ in AnyView(EmptyView()) })
}

/// The Overview pane: the groups of one thread, in the order the contract names them.
struct OverviewPane: View {
    let thread: ThreadModel
    /// Set when the Overview is the side panel beside the conversation: the header and its close button show, and
    /// the panel is visible for as long as it exists.
    var onClosePanel: (() -> Void)?

    @State private var model: OverviewModel?
    @Environment(\.isPaneShown) private var isPaneShown
    @Environment(\.scenePhase) private var scenePhase
    @Environment(SceneModel.self) private var scene
    @Environment(\.horizontalSizeClass) private var horizontalSizeClass

    private var isVisible: Bool { (onClosePanel != nil || isPaneShown) && scenePhase == .active }

    var body: some View {
        Group {
            if let model, thread.snapshot?.show != nil {
                VStack(spacing: 0) {
                    if let onClosePanel, let content = model.content {
                        OverviewPanelHeader(content: content, close: onClosePanel)
                    }
                    OverviewScroll(model: model, thread: thread).id(thread.threadID)
                }
            } else {
                ThreadLoadView(
                    presentation: thread.loadPresentation, retry: { Task { await thread.retry() } },
                    openThreads: {
                        // A wide window already lists the threads, so the open thread is left to show the list's choice.
                        if horizontalSizeClass != .compact { scene.closeThread() }
                        scene.setDrawerOpen(true)
                    })
            }
        }
        .frame(maxWidth: .infinity, maxHeight: .infinity)
        .background(.yakPage)
        .accessibilityElement(children: .contain)
        .accessibilityIdentifier(onClosePanel == nil ? "overview" : "overview.panel")
        .task(id: thread.threadID) { await run() }
        .onChange(of: isVisible) { Task { await model?.setVisible(isVisible) } }
    }

    /// One model per thread while the pane exists; it stops when the thread changes or the pane goes.
    private func run() async {
        let next = OverviewModel(
            threadID: thread.threadID, session: thread.session, thread: thread, clock: SystemClock())
        model = next
        await next.setVisible(isVisible)
        await next.start()
        // Waits until the task is cancelled, which is how the pane leaves or changes thread.
        while !Task.isCancelled { try? await Task.sleep(for: .seconds(3600)) }
        await Task { await next.stop() }.value
    }
}

private struct OverviewScroll: View {
    let model: OverviewModel
    let thread: ThreadModel

    @Environment(SceneModel.self) private var scene
    @Environment(\.webConversation) private var web
    @Environment(\.previewDefaults) private var previewDefaults
    @Environment(\.inputBlocked) private var inputBlocked
    @Environment(\.scenePhase) private var scenePhase
    @Environment(SystemFeatures.self) private var system
    @State private var browserTarget: BrowserTarget?
    @State private var fileViewer: OverviewFileViewerItem?
    @State private var errorLog: RunDetailsPresentation.ErrorLog?
    @State private var outputRow: RepositoryRow?
    @State private var isAddOpen = false
    @State private var isShareOpen = false
    @Environment(\.horizontalSizeClass) private var horizontalSizeClass
    @Environment(\.accessibilityReduceMotion) private var reduceMotion

    var body: some View {
        let content = model.content
        let fileRows = self.fileRows
        let isCompact = horizontalSizeClass == .compact
        ScrollViewReader { proxy in
            ScrollView {
                VStack(alignment: .leading, spacing: 20) {
                    topLines
                    if let brief {
                        BriefGroupView(brief: brief).id(OverviewGroupKind.brief)
                    } else if let request = thread.snapshot?.show?.request {
                        RequestGroupView(request: request, open: { browserTarget = BrowserTarget(url: $0) })
                    }
                    if let progress = thread.snapshot?.show?.progress { ProgressGroupView(progress: progress) }
                    if !fileRows.isEmpty {
                        FilesGroupView(
                            rows: fileRows, isOffline: model.isOffline, open: openFile,
                            copy: { if let url = $0.url { UIPasteboard.general.string = url.absoluteString } }
                        )
                        .id(OverviewGroupKind.files)
                    }
                    if let content {
                        if content.subThreads != nil || shouldShowSubThreadsPlaceholder {
                            SubThreadsGroupView(
                                group: content.subThreads, load: stackLoad, model: model, retry: retry,
                                openThreads: openThreads,
                                onAdd: thread.snapshot?.show?.canDrive == true ? { isAddOpen = true } : nil
                            )
                            .id(OverviewGroupKind.subThreads)
                        }
                        StatusGroupView(status: content.status)
                        LinksGroupView(
                            links: content.links, load: environmentLoad, model: model,
                            openURL: { browserTarget = BrowserTarget(url: $0) }, showOutput: { outputRow = $0 },
                            retry: retry,
                            openThreads: openThreads)
                        if let runDetails = runDetails(content) {
                            RunDetailsGroupView(details: runDetails, model: model) { errorLog = $0 }
                                .id(OverviewGroupKind.runDetails)
                        }
                        AccessGroupView(access: content.access, model: model)
                        PeopleGroupView(people: content.people, now: Date()) { isShareOpen = true }
                    }
                }
                .padding(.horizontal, Design.Space.groupInset).padding(.top, Design.Space.medium)
                .padding(.bottom, Design.Space.large)
                .frame(maxWidth: 640).frame(maxWidth: .infinity)
            }
            .task(id: thread.overviewSectionRequest) { await takeSectionRequest(proxy) }
        }
        .scrollEdgeEffectHidden(true, for: .top)
        // An opaque strip under the status bar and the navigation bar keeps scrolled text from showing through them.
        .safeAreaInset(edge: .top, spacing: 0) {
            Color.clear.frame(height: 0).background(.yakPage, ignoresSafeAreaEdges: .top)
        }
        .paneBarRow(key: isOwner) {
            if isOwner {
                Button {
                    isShareOpen = true
                } label: {
                    Label("thread.menu.share", systemImage: "person.2").font(.yak(.body, .medium))
                        .frame(minHeight: 44).padding(.horizontal, 16)
                }
                .buttonStyle(.plain).foregroundStyle(.primary)
                .background(Color.yakCard, in: .capsule)
                .accessibilityIdentifier("overview.shareButton")
            }
        }
        .onAppear { model.onOpenThread = { scene.open(thread: $0, isCompactWidth: isCompact) } }
        .sheet(item: $browserTarget) { BrowserSheet(url: $0.url).ignoresSafeArea() }
        .sheet(isPresented: $isAddOpen) {
            AddSubThreadSheet(session: thread.session, parentID: thread.threadID) {
                scene.open(thread: $0, isCompactWidth: isCompact)
            }
        }
        .sheet(isPresented: $isShareOpen) {
            ShareSheet(session: thread.session, threadID: thread.threadID) { await thread.engine?.refreshShow() }
        }
        .sheet(item: $errorLog) { ErrorLogSheet(log: $0, isCovered: isCovered).presentationDetents([.large]) }
        .sheet(item: $fileViewer) { item in
            FileViewerSheet(
                model: item.model,
                dataStore: PreviewWebData.store(
                    for: thread.session.instance.id, purpose: .embed, defaults: previewDefaults),
                version: thread.session.appVersion, isOffline: thread.isOffline, isCovered: isCovered,
                openThread: { scene.open(thread: $0, isCompactWidth: isCompact) })
        }
        .sheet(item: $outputRow) { SetupOutputSheet(row: $0).presentationDetents([.large]) }
    }

    private var brief: BriefPresentation? {
        BriefPresentation.make(
            thread.snapshot?.show?.brief, parent: thread.snapshot?.show?.stackParent,
            modelLabels: thread.snapshot?.show?.modelLabels)
    }

    private var fileRows: [SharedFileRow] {
        SharedFileRows.make(
            thread.snapshot?.show?.sharedFiles ?? [], now: Date(),
            navigation: web.map {
                EmbedNavigationPolicy(instanceURL: $0.instanceURL, allowsLoopbackHTTP: $0.allowsLoopbackHTTP)
            })
    }

    /// Nil from a server that does not send run details.
    private func runDetails(_ content: OverviewContent) -> RunDetailsPresentation? {
        thread.snapshot?.show?.runDetails.map {
            RunDetailsPresentation.make($0, isRunning: content.activity == .working)
        }
    }

    private var isCovered: Bool {
        inputBlocked || system.appLock.coversContent(sceneIsActive: scenePhase == .active)
    }

    /// A shared file's page opens in the viewer, which is signed in through the conversation's own session.
    private func openFile(_ row: SharedFileRow) {
        guard let web, let url = row.url,
            let policy = FileViewerPolicy(
                fileURL: url, instanceURL: web.instanceURL, allowsLoopbackHTTP: web.allowsLoopbackHTTP)
        else { return }
        fileViewer = OverviewFileViewerItem(
            model: FileViewerModel(
                url: url, policy: policy, isOnline: !thread.isOffline, renewSession: { await web.renewSession() }))
    }

    /// The conversation asked for a group. The pane waits until that group is on screen with its final content (a
    /// stack still loading counts as not yet), gives layout one turn, scrolls to it and only then forgets the request.
    /// A group that never comes (nothing shared, an older server) drops the request after a while.
    private func takeSectionRequest(_ proxy: ScrollViewProxy) async {
        guard let section = thread.overviewSectionRequest else { return }
        let deadline = ContinuousClock.now + .seconds(30)
        while !isSettled(section.group), ContinuousClock.now < deadline {
            do { try await Task.sleep(for: .milliseconds(50)) } catch { return }
        }
        guard isSettled(section.group), isShown(section.group) else {
            if !Task.isCancelled { thread.overviewSectionRequest = nil }
            return
        }
        do { try await Task.sleep(for: .milliseconds(100)) } catch { return }
        withAnimation(Motion.resolve(Motion.content, reduceMotion: reduceMotion)) {
            proxy.scrollTo(section.group, anchor: .top)
        }
        thread.overviewSectionRequest = nil
    }

    /// Whether the pane has its final layout: the stack and the environment have answered or failed, so no group above
    /// the target grows after the scroll.
    private func isSettled(_ group: OverviewGroupKind) -> Bool {
        guard model.content != nil else { return false }
        for load in [stackLoad, environmentLoad] {
            switch load {
            case .loading, .slow: return false
            default: break
            }
        }
        return true
    }

    private func isShown(_ group: OverviewGroupKind) -> Bool {
        guard let content = model.content else { return false }
        switch group {
        case .files: return !fileRows.isEmpty
        case .runDetails: return runDetails(content) != nil
        case .subThreads: return content.subThreads != nil || shouldShowSubThreadsPlaceholder
        default: return false
        }
    }

    private var isOwner: Bool { thread.snapshot?.show?.thread.isOwner == true }

    private var stackLoad: GroupLoad { .of(model.state?.stack, couldNotOpen: model.couldNotOpen) }
    private var environmentLoad: GroupLoad { .of(model.state?.environment, couldNotOpen: model.couldNotOpen) }

    /// Before the stack arrives the thread may or may not have sub-threads, so the group shows its waiting state
    /// (after 300 ms) or the problem, and goes away if the stack turns out empty.
    private var shouldShowSubThreadsPlaceholder: Bool {
        switch stackLoad {
        case .ready: false
        case .loading: model.showsSkeleton
        case .slow, .failed: true
        }
    }

    /// The offline line, the "could not refresh" line and the last action's sentence, above the groups.
    @ViewBuilder private var topLines: some View {
        if model.isOffline {
            line(Text("overview.offline.top"), identifier: "overview.offline", retry: false)
        } else if model.hasStaleValues {
            line(Text("overview.stale"), identifier: "overview.stale", retry: true)
        }
        if let text = model.actionLine {
            line(Text(text), identifier: "overview.actionLine", retry: false)
        }
    }

    private func line(_ text: Text, identifier: String, retry showsRetry: Bool) -> some View {
        HStack(spacing: 12) {
            text.font(.yak(.subheadline, .medium)).foregroundStyle(Color.yakWarning)
                .fixedSize(horizontal: false, vertical: true)
            Spacer(minLength: 0)
            if showsRetry {
                Button(action: retry) { Text("common.retry") }
                    .buttonStyle(.bordered).tint(.primary).accessibilityIdentifier("overview.retry")
            }
        }
        .padding(12).frame(maxWidth: .infinity, alignment: .leading)
        .background(Color.yakCard, in: .rect(cornerRadius: 12))
        .accessibilityElement(children: showsRetry ? .contain : .combine).accessibilityIdentifier(identifier)
    }

    private func retry() { Task { await model.retry() } }

    private func openThreads() {
        // A wide window already lists the threads, so the open thread is left to show the list's choice.
        if horizontalSizeClass != .compact { scene.closeThread() }
        scene.setDrawerOpen(true)
    }
}

private struct OverviewFileViewerItem: Identifiable {
    let model: FileViewerModel
    var id: String { model.url.absoluteString }
}

private struct BrowserTarget: Identifiable {
    let url: URL
    var id: String { url.absoluteString }
}
