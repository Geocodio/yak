import AppKit
import OSLog
import QuickCore

/// The hotkey window: created at start and kept. It opens at once with the text view ready. It closes by leaving the
/// screen at once, so the former app gets the keyboard back, while a picture of it fades for 120 ms (no picture with
/// Reduce Motion). It keeps no state of its own besides where it is.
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
    private let textView: QuickTextView
    private var lifecycle = PanelLifecycle()
    private var ghost: NSPanel?
    private var isHoldingKey = false
    private var visibleFrame: CGRect?
    private let signposter = OSSignposter(subsystem: Bundle.main.bundleIdentifier ?? "quick", category: "panel")
    private var openingInterval: OSSignpostIntervalState?

    override init() {
        panel = QuickPanel(size: Self.size)
        let content = QuickPanelContent(cardHeight: Self.cardHeight)
        textView = content.textView
        super.init()
        panel.contentView = content
        panel.delegate = self
        panel.onEscape = { [weak self] in self?.close() }
        panel.onCloseShortcut = { [weak self] in self?.close(keepingKeyUntilReleased: true) }
        panel.onCloseShortcutReleased = { [weak self] in self?.finishHeldClose() }
        panel.cardFrame = { [weak content] in content?.cardFrame ?? .zero }
        panel.onClickOutside = { [weak self] in self?.close() }
        textView.onFirstKey = { [weak self] in self?.endOpeningInterval() }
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
        finishHeldClose()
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
        panel.makeKeyAndOrderFront(nil)
        panel.makeFirstResponder(textView)
    }

    /// Closes the panel. With `keepingKeyUntilReleased` (a held Command-W or Command-Q) the panel stays invisible and
    /// keeps the keyboard until the key is released, so key repeats do not reach the app that comes to the front.
    func close(keepingKeyUntilReleased: Bool = false) {
        let frame = panel.frame
        let outcome = lifecycle.close(reduceMotion: NSWorkspace.shared.accessibilityDisplayShouldReduceMotion)
        guard outcome != .none else { return }
        abandonOpeningInterval()
        let picture = snapshot()
        if keepingKeyUntilReleased {
            panel.alphaValue = 0
            panel.ignoresMouseEvents = true
            isHoldingKey = true
        } else {
            panel.orderOut(nil)
        }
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

    /// The held key was released, or the panel lost the keyboard: the invisible panel leaves the screen.
    private func finishHeldClose() {
        guard isHoldingKey else { return }
        isHoldingKey = false
        panel.orderOut(nil)
        panel.alphaValue = 1
        panel.ignoresMouseEvents = false
    }

    func windowDidResignKey(_ notification: Notification) {
        finishHeldClose()
        if isOpen, !keepsOpenWhenResigned() { close() }
    }

    // For the measurement.
    func send(_ event: NSEvent) { panel.sendEvent(event) }
    var windowNumber: Int { panel.windowNumber }
    var isKeyWindow: Bool { panel.isKeyWindow }
    var typedText: String { textView.string }
    func clearText() { textView.string = "" }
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

/// The text view of the panel. It tells when it took its first key after the panel opened.
final class QuickTextView: NSTextView {
    var onFirstKey: (() -> Void)?

    override func insertText(_ insertString: Any, replacementRange: NSRange) {
        super.insertText(insertString, replacementRange: replacementRange)
        onFirstKey?()
    }
}

/// The card of boards W1 and W2 with a real text view where the board has its first line.
final class QuickPanelContent: NSView {
    let textView = QuickTextView()
    private let cardView: PanelCardView

    init(cardHeight: CGFloat) {
        cardView = PanelCardView(
            cardHeight: cardHeight, fill: Theme.quickCard, ring: Theme.quickRing, shadow: Theme.quickShadow)
        super.init(frame: cardView.frame)
        autoresizingMask = [.width, .height]
        cardView.frame = bounds
        addSubview(cardView)

        let scroll = NSScrollView()
        scroll.drawsBackground = false
        scroll.hasVerticalScroller = false
        scroll.translatesAutoresizingMaskIntoConstraints = false
        textView.drawsBackground = false
        textView.isRichText = false
        textView.allowsUndo = true
        textView.font = .systemFont(ofSize: 20)
        textView.textColor = Theme.quickText
        textView.insertionPointColor = Theme.quickCaret
        textView.textContainerInset = .zero
        textView.textContainer?.lineFragmentPadding = 0
        textView.isAutomaticQuoteSubstitutionEnabled = false
        textView.isAutomaticDashSubstitutionEnabled = false
        textView.isAutomaticTextReplacementEnabled = false
        textView.isAutomaticSpellingCorrectionEnabled = false
        textView.isVerticallyResizable = true
        textView.isHorizontallyResizable = false
        textView.autoresizingMask = [.width]
        textView.textContainer?.widthTracksTextView = true
        scroll.documentView = textView
        cardView.card.addSubview(scroll)
        let card = cardView.card
        NSLayoutConstraint.activate([
            scroll.leadingAnchor.constraint(equalTo: card.leadingAnchor, constant: 62),
            scroll.trailingAnchor.constraint(equalTo: card.trailingAnchor, constant: -130),
            scroll.topAnchor.constraint(equalTo: card.topAnchor, constant: 20),
            scroll.heightAnchor.constraint(equalToConstant: 56),
        ])
    }

    /// The card in window coordinates.
    var cardFrame: NSRect { cardView.card.frame }

    @available(*, unavailable) required init?(coder: NSCoder) { fatalError() }
}
