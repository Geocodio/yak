import AppKit
import OSLog
import QuickCore
import QuickLookUI
import SwiftUI
import YakKit

/// The hotkey window: created at start and kept. It opens at once with the text view ready. It closes by leaving the
/// screen at once, so the former app gets the keyboard back, while a picture of it fades for 120 ms (no picture with
/// Reduce Motion). It keeps no state of its own besides where it is; the task lives in the `PanelSource`.
@MainActor
final class TaskPanel: NSObject, NSWindowDelegate {
    static let cardHeight: CGFloat = 142
    static var size: CGSize { PanelCardView.windowSize(cardHeight: cardHeight) }
    static var cardTopInset: CGFloat { PanelCardView.margins.top }
    private static let fadeDuration: TimeInterval = 0.12

    /// Later windows that belong to the app (a menu, a file dialog, Quick Look) return true while they are open, so
    /// losing the key does not close the panel.
    var keepsOpenWhenResigned: () -> Bool = { false }

    private let panel: QuickPanel
    private let content: QuickPanelContent
    private let source: any PanelSource
    private let ui = PanelUIState()
    private let files: PanelFiles
    private let openConnect: (Instance) -> Void
    private let openSettings: () -> Void
    private var isTrackingMenu = false
    /// True from the moment the file dialog opens until it has ended, however it ended.
    private var isChoosingFiles = false
    private var preview: FilePreview?
    /// The app was made active for the file dialog, so it gives that back when the window closes.
    private var didActivateForDialog = false
    private var lifecycle = PanelLifecycle()
    private var ghost: NSPanel?
    private var visibleFrame: CGRect?
    private let signposter = OSSignposter(subsystem: Bundle.main.bundleIdentifier ?? "quick", category: "panel")
    private var openingInterval: OSSignpostIntervalState?

    init(
        source: any PanelSource, openConnect: @escaping (Instance) -> Void = { _ in },
        openSettings: @escaping () -> Void = {}
    ) {
        self.source = source
        self.openConnect = openConnect
        self.openSettings = openSettings
        panel = QuickPanel(size: Self.size)
        files = PanelFiles(sink: source)
        content = QuickPanelContent(source: source, ui: ui, files: files, cardHeight: Self.cardHeight)
        super.init()
        panel.contentView = content
        panel.delegate = self
        panel.onEscape = { [weak self] in self?.escape() }
        panel.onCloseShortcut = { [weak self] in self?.close() }
        panel.onSettingsShortcut = { [weak self] in
            self?.close()
            self?.openSettings()
        }
        panel.cardFrame = { [weak content] in content?.cardFrame ?? .zero }
        panel.onClickOutside = { [weak self] in self?.close() }
        ui.onFirstKey = { [weak self] in self?.endOpeningInterval() }
        ui.onStart = { [weak self] in self?.startPressed() }
        ui.onNoticeAction = { [weak self] in self?.perform($0) }
        ui.onAttach = { [weak self] in self?.chooseFiles() }
        ui.onAddFiles = { [weak self] in self?.files.add($0) }
        ui.onAddImage = { [weak self] in self?.files.add(image: $0) }
        ui.onAddPromises = { [weak self] in self?.files.add(receivers: $0) }
        ui.onOpenThread = { [weak self] in self?.openThread($0) }
        ui.onPreview = { [weak self] in self?.show(preview: $0) }
        panel.onPreviewEnded = { [weak self] in self?.previewEnded() }
        ui.onHeight = { [weak self] height in
            DispatchQueue.main.async { MainActor.assumeIsolated { self?.contentHeightChanged(height) } }
        }
        keepsOpenWhenResigned = { [weak self] in
            guard let self else { return false }
            return self.isTrackingMenu || self.isChoosingFiles || self.preview != nil
        }
        // The installation menu is a native menu: while it is open the panel is not the key window. Only a menu that a
        // click in the panel opened counts, not the one of the status item.
        let center = NotificationCenter.default
        // The panel lives as long as the app, so the observers are never removed.
        let observers = [
            center.addObserver(forName: NSMenu.didBeginTrackingNotification, object: nil, queue: .main) {
                [weak self] _ in
                MainActor.assumeIsolated {
                    guard let self else { return }
                    self.isTrackingMenu = self.panel.isKeyWindow && NSApp.currentEvent?.window === self.panel
                }
            },
            center.addObserver(forName: NSMenu.didEndTrackingNotification, object: nil, queue: .main) { [weak self] _ in
                MainActor.assumeIsolated { self?.menuEnded() }
            },
        ]
        _ = observers
        content.layoutSubtreeIfNeeded()
    }

    /// A menu of the panel closed. When the keyboard did not come back to the panel, the person went elsewhere.
    private func menuEnded() {
        guard isTrackingMenu else { return }
        isTrackingMenu = false
        DispatchQueue.main.async { [weak self] in
            MainActor.assumeIsolated {
                guard let self, self.isOpen, !self.panel.isKeyWindow else { return }
                self.close()
            }
        }
    }

    /// True from the moment the panel is shown until it starts to close.
    var isOpen: Bool { lifecycle.isOpen }

    /// Starts the interval of the measurement, once, when the press opens the panel.
    private func beginOpeningInterval() {
        if openingInterval == nil { openingInterval = signposter.beginInterval("open") }
    }

    func toggle() {
        if isOpen { close() } else { show() }
    }

    /// Shows the panel on the display with the pointer without making the app active. During a fade it comes back at
    /// once with full opacity.
    func show() {
        beginOpeningInterval()
        if lifecycle.open() { removeGhost() }
        let displays = NSScreen.screens.map { PanelPlacement.Display(frame: $0.frame, visibleFrame: $0.visibleFrame) }
        if let visible = PanelPlacement.visibleFrame(containing: NSEvent.mouseLocation, in: displays) {
            visibleFrame = visible
            let height = panel.frame.height
            panel.setFrame(
                PanelPlacement.frame(
                    size: CGSize(width: Self.size.width, height: height), cardTopInset: Self.cardTopInset, in: visible),
                display: false)
        }
        ui.reset()
        ui.isVisible = true
        panel.makeKeyAndOrderFront(nil)
        ui.focusText()
        Task { await source.opened() }
    }

    /// Escape closes an open list first, then the window.
    private func escape() {
        if !ui.escape() { close() }
    }

    /// Writes the content to disk before the app quits.
    func flush() async {
        commitComposition()
        // The text is on disk first. Files that are still being read get the time of a start, and the draft is written
        // again with them.
        await source.flush()
        if !(await files.waitUntilPrepared(timeout: .seconds(5))) { return }
        await source.flush()
    }

    /// Text that an input method is still composing is committed and given to the model, so closing the window or
    /// quitting does not lose it.
    private func commitComposition() {
        if let text = ui.commitComposition() { source.text = text }
    }

    private func startPressed() {
        // Return belongs to an input method that is composing, whether it came from the button or the key.
        guard !EscapeKey.isComposing(panel.firstResponder) else { return }
        guard source.canStart, !source.isLocked else { return }
        Task { @MainActor in
            // Files that are still being read are waited for, up to 5 seconds, and the window says which one is slow; a
            // file that cannot be sent stops the start.
            guard await files.checkBeforeStart(), source.canStart, !source.isLocked else { return }
            if case .started = await source.start() {
                files.reset()
                close()
            } else {
                files.startEnded()
            }
        }
    }

    private func perform(_ action: PanelAction) {
        switch action {
        case .pick: pickForNotice()
        case .signIn: openConnect(source.installation)
        case .tryAgain: Task { await source.retry() }
        case .checkAgain: Task { await source.checkAgain() }
        case .copyText:
            NSPasteboard.general.clearContents()
            NSPasteboard.general.setString(source.text, forType: .string)
        case .updateApp: NSWorkspace.shared.open(QuickLinks.downloadPage)
        }
    }

    // MARK: Files

    /// The dialog of the button. The window stays open while it is up, and the keyboard goes back to the text when it
    /// ends, whichever way it ended.
    private func chooseFiles() {
        guard !isChoosingFiles else { return }
        let dialog = NSOpenPanel()
        dialog.allowsMultipleSelection = true
        dialog.canChooseFiles = true
        dialog.canChooseDirectories = false
        dialog.level = .modalPanel
        isChoosingFiles = true
        activateForDialog()
        dialog.begin { [weak self] response in
            MainActor.assumeIsolated {
                guard let self else { return }
                self.isChoosingFiles = false
                if response == .OK { self.files.add(dialog.urls) }
                self.returnToText()
            }
        }
    }

    private func activateForDialog() {
        guard !NSApp.isActive else { return }
        didActivateForDialog = true
        NSApp.activate()
    }

    /// The window gets the keyboard back after a dialog or a preview, if it is still open.
    private func returnToText() {
        if isOpen {
            panel.makeKeyAndOrderFront(nil)
            ui.focusText()
        } else {
            giveBackActivation()
        }
    }

    private func giveBackActivation() {
        guard didActivateForDialog else { return }
        didActivateForDialog = false
        NSApp.deactivate()
    }

    private func openThread(_ id: String) {
        let url = source.installation.url.appending(path: "threads/\(id)")
        NSWorkspace.shared.open(url)
        close()
    }

    /// Shows a stored file in Quick Look. The window stays open until the preview is closed.
    private func show(preview file: PanelFile) {
        guard preview == nil, let attachment = file.attachment, let data = source.attachmentData(attachment),
            let shown = FilePreview(name: attachment.fileName, data: data)
        else { return }
        preview = shown
        panel.previewSource = shown
        activateForDialog()
        guard let quickLook = QLPreviewPanel.shared() else {
            previewEnded()
            return
        }
        quickLook.makeKeyAndOrderFront(nil)
    }

    private func previewEnded() {
        panel.previewSource = nil
        preview?.discard()
        preview = nil
        returnToText()
    }

    /// The list that fits what the notice says is wrong.
    private func pickForNotice() {
        switch source.notice {
        case .accountUnusable?, .accountGone?: ui.open(.accountAndModel)
        case .branchGone?:
            var form = source.form
            form.selectWork(nil)
            source.form = form
        default: ui.open(.repositories)
        }
    }

    private func contentHeightChanged(_ height: CGFloat) {
        guard height > 0 else { return }
        content.setCardHeight(height)
        let size = PanelCardView.windowSize(cardHeight: height)
        guard abs(panel.frame.height - size.height) > 0.5 else { return }
        setHeight(size.height)
    }

    func close() {
        let frame = panel.frame
        let outcome = lifecycle.close(reduceMotion: NSWorkspace.shared.accessibilityDisplayShouldReduceMotion)
        guard outcome != .none else { return }
        abandonOpeningInterval()
        // The dialog gives the activation back when it ends.
        if !isChoosingFiles { giveBackActivation() }
        commitComposition()
        ui.reset()
        ui.isVisible = false
        Task { await source.closed() }
        let picture = snapshot()
        panel.orderOut(nil)
        guard case .fade(let generation) = outcome, let picture else { return }
        showGhost(picture, frame: frame)
        NSAnimationContext.runAnimationGroup { context in
            context.duration = Self.fadeDuration
            ghost?.animator().alphaValue = 0
        } completionHandler: { [weak self] in
            MainActor.assumeIsolated {
                guard let self, self.lifecycle.fadeFinished(generation) else { return }
                self.removeGhost()
            }
        }
    }

    /// A new window height with the top edge where it was.
    func setHeight(_ height: CGFloat) {
        let visible = visibleFrame ?? NSScreen.main?.visibleFrame ?? panel.frame
        panel.setFrame(PanelPlacement.resized(panel.frame, toHeight: height, in: visible), display: true)
    }

    func windowDidResignKey(_ notification: Notification) {
        if isOpen, !keepsOpenWhenResigned() { close() }
    }

    // For the measurement.
    func send(_ event: NSEvent) { panel.sendEvent(event) }
    var windowNumber: Int { panel.windowNumber }
    var isKeyWindow: Bool { panel.isKeyWindow }
    /// The control that Tab last reached, and whether the keyboard is in the text, for the debug focus check.
    var focusSummary: String {
        panel.firstResponder === ui.textView
            ? "text-view(\(String(describing: ui.focus)))" : String(describing: ui.focus)
    }
    var isListOpen: Bool { ui.isListOpen }
    var filterText: String { ui.filter }
    var textViewForChecks: NSTextView? { ui.textView }
    var typedText: String { ui.textView?.string ?? "" }
    func clearText() {
        source.text = ""
        ui.textView?.string = ""
    }
    func drawNow() { panel.displayIfNeeded() }

    private func snapshot() -> NSImage? {
        guard let view = panel.contentView, let bitmap = view.bitmapImageRepForCachingDisplay(in: view.bounds)
        else { return nil }
        view.cacheDisplay(in: view.bounds, to: bitmap)
        let image = NSImage(size: view.bounds.size)
        image.addRepresentation(bitmap)
        return image
    }

    private func showGhost(_ picture: NSImage, frame: NSRect) {
        removeGhost()
        let ghost = NSPanel(
            contentRect: frame, styleMask: [.borderless, .nonactivatingPanel], backing: .buffered, defer: false)
        ghost.isFloatingPanel = true
        ghost.level = .floating
        ghost.collectionBehavior = panel.collectionBehavior
        ghost.isReleasedWhenClosed = false
        ghost.canHide = false
        ghost.isOpaque = false
        ghost.backgroundColor = .clear
        ghost.hasShadow = false
        ghost.ignoresMouseEvents = true
        ghost.animationBehavior = .none
        ghost.contentView = NSImageView(image: picture)
        ghost.orderFront(nil)
        self.ghost = ghost
    }

    private func removeGhost() {
        ghost?.orderOut(nil)
        ghost = nil
    }

    private func endOpeningInterval() {
        guard let openingInterval else { return }
        signposter.endInterval("open", openingInterval, "first key")
        self.openingInterval = nil
    }

    private func abandonOpeningInterval() {
        guard let openingInterval else { return }
        signposter.endInterval("open", openingInterval, "closed before a key")
        self.openingInterval = nil
    }
}

/// Where the app sends a person for things that are not in the window.
enum QuickLinks {
    /// The page that holds the latest build of the app.
    static let downloadPage = URL(string: "https://example.com/yak-quick/download")!
}

/// The card of boards W1 to W8 with the views of the window inside it.
final class QuickPanelContent: NSView {
    private let cardView: PanelCardView
    private let ui: PanelUIState

    init(source: any PanelSource, ui: PanelUIState, files: PanelFiles, cardHeight: CGFloat) {
        self.ui = ui
        cardView = PanelCardView(
            cardHeight: cardHeight, fill: Theme.quickCard, ring: Theme.quickRing, shadow: Theme.quickShadow)
        super.init(frame: cardView.frame)
        autoresizingMask = [.width, .height]
        cardView.frame = bounds
        addSubview(cardView)
        let hosting = NSHostingView(rootView: TaskPanelView(source: source, ui: ui, files: files))
        hosting.sizingOptions = []
        hosting.frame = cardView.card.bounds
        hosting.autoresizingMask = [.width, .height]
        cardView.card.addSubview(hosting)
        registerForDraggedTypes(
            [.fileURL, .png, .tiff]
                + NSFilePromiseReceiver.readableDraggedTypes.map { NSPasteboard.PasteboardType(rawValue: $0) })
    }

    // Files and images dropped anywhere on the window are added to the task; text drops are left to the text.
    override func draggingEntered(_ sender: any NSDraggingInfo) -> NSDragOperation { operation(for: sender) }
    override func draggingUpdated(_ sender: any NSDraggingInfo) -> NSDragOperation { operation(for: sender) }
    override func performDragOperation(_ sender: any NSDraggingInfo) -> Bool {
        ui.addContent(of: sender.draggingPasteboard)
    }

    private func operation(for sender: any NSDraggingInfo) -> NSDragOperation {
        PasteboardContent.holdsFilesOrImage(sender.draggingPasteboard) ? .copy : []
    }

    /// The card in window coordinates.
    var cardFrame: NSRect { cardView.card.frame }

    func setCardHeight(_ height: CGFloat) { cardView.setCardHeight(height) }

    @available(*, unavailable) required init?(coder: NSCoder) { fatalError() }
}

/// One file in Quick Look: a copy of its bytes in a folder of its own, removed when the preview ends.
final class FilePreview: NSObject, QLPreviewPanelDataSource, QLPreviewPanelDelegate {
    private let folder: URL
    let url: URL

    init?(name: String, data: Data) {
        folder = FileManager.default.temporaryDirectory.appending(path: "yak-quick-preview-\(UUID().uuidString)")
        url = folder.appending(path: name)
        super.init()
        do {
            try FileManager.default.createDirectory(at: folder, withIntermediateDirectories: true)
            try data.write(to: url)
        } catch {
            try? FileManager.default.removeItem(at: folder)
            return nil
        }
    }

    func discard() { try? FileManager.default.removeItem(at: folder) }

    func numberOfPreviewItems(in panel: QLPreviewPanel!) -> Int { 1 }
    func previewPanel(_ panel: QLPreviewPanel!, previewItemAt index: Int) -> (any QLPreviewItem)! { url as NSURL }
}
