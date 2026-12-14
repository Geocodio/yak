import AppKit
import OSLog
import QuickCore

/// The hotkey window: created at start and kept. It opens at once with the text view ready, closes with a 120 ms fade
/// (none with Reduce Motion) and keeps no state of its own besides where it is.
@MainActor
final class TaskPanel: NSObject, NSWindowDelegate {
    static let size = CGSize(width: 810, height: 216)
    static let cardTopInset: CGFloat = 28
    private static let fadeDuration: TimeInterval = 0.12

    /// Later windows that belong to the app (a menu, a file dialog, Quick Look) return true while they are open, so
    /// losing the key does not close the panel.
    var keepsOpenWhenResigned: () -> Bool = { false }

    private let panel: QuickPanel
    private let textView: QuickTextView
    private var visibleFrame: CGRect?
    private var closeGeneration = 0
    private var isFading = false
    private let signposter = OSSignposter(subsystem: Bundle.main.bundleIdentifier ?? "quick", category: "panel")
    private var openingInterval: OSSignpostIntervalState?

    override init() {
        panel = QuickPanel(size: Self.size)
        let content = QuickPanelContent(frame: NSRect(origin: .zero, size: Self.size))
        textView = content.textView
        super.init()
        panel.contentView = content
        panel.delegate = self
        panel.onEscape = { [weak self] in self?.close() }
        textView.onFirstKey = { [weak self] in self?.endOpeningInterval() }
    }

    /// True from the moment the panel is shown until it starts to close.
    var isOpen: Bool { panel.isVisible && !isFading }

    func toggle() {
        if isOpen { close() } else { show() }
    }

    /// Shows the panel on the display with the pointer without making the app active. During a fade it comes back at
    /// once with full opacity.
    func show() {
        openingInterval = signposter.beginInterval("open")
        cancelFade()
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

    func close() {
        guard isOpen else { return }
        closeGeneration += 1
        let generation = closeGeneration
        if NSWorkspace.shared.accessibilityDisplayShouldReduceMotion {
            panel.orderOut(nil)
            return
        }
        isFading = true
        NSAnimationContext.runAnimationGroup { context in
            context.duration = Self.fadeDuration
            panel.animator().alphaValue = 0
        } completionHandler: { [weak self] in
            MainActor.assumeIsolated {
                guard let self, self.closeGeneration == generation, self.isFading else { return }
                self.isFading = false
                self.panel.orderOut(nil)
                self.panel.alphaValue = 1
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

    /// Sends a key to the panel the way the keyboard does. For the measurement.
    func send(_ event: NSEvent) { panel.sendEvent(event) }

    var windowNumber: Int { panel.windowNumber }
    var typedText: String { textView.string }
    func clearText() { textView.string = "" }

    private func cancelFade() {
        closeGeneration += 1
        guard isFading else { return }
        isFading = false
        NSAnimationContext.runAnimationGroup { context in
            context.duration = 0
            panel.animator().alphaValue = 1
        }
        panel.alphaValue = 1
    }

    private func endOpeningInterval() {
        guard let openingInterval else { return }
        signposter.endInterval("open", openingInterval)
        self.openingInterval = nil
    }

    /// A picture of the window content, for the debug renderer.
    var content: NSView { panel.contentView! }
}

/// The text view of the panel. It tells when it took its first key after the panel opened.
final class QuickTextView: NSTextView {
    var onFirstKey: (() -> Void)?

    override func insertText(_ insertString: Any, replacementRange: NSRange) {
        super.insertText(insertString, replacementRange: replacementRange)
        onFirstKey?()
    }
}

/// The card of boards W1 and W2 with its margin for the shadow: 750 points wide, 30 points from the sides and 28 from
/// the top. The text view sits where the board has its first line.
final class QuickPanelContent: NSView {
    let textView = QuickTextView()
    private let card = NSView()

    override init(frame: NSRect) {
        super.init(frame: frame)
        autoresizingMask = [.width, .height]
        card.wantsLayer = true
        card.layer?.cornerRadius = 20
        card.layer?.shadowRadius = 30
        card.layer?.shadowOffset = CGSize(width: 0, height: -24)
        card.layer?.shadowOpacity = 1
        card.translatesAutoresizingMaskIntoConstraints = false
        addSubview(card)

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
        card.addSubview(scroll)

        NSLayoutConstraint.activate([
            card.leadingAnchor.constraint(equalTo: leadingAnchor, constant: 30),
            card.trailingAnchor.constraint(equalTo: trailingAnchor, constant: -30),
            card.topAnchor.constraint(equalTo: topAnchor, constant: TaskPanel.cardTopInset),
            card.heightAnchor.constraint(equalToConstant: 142),
            scroll.leadingAnchor.constraint(equalTo: card.leadingAnchor, constant: 62),
            scroll.trailingAnchor.constraint(equalTo: card.trailingAnchor, constant: -130),
            scroll.topAnchor.constraint(equalTo: card.topAnchor, constant: 20),
            scroll.heightAnchor.constraint(equalToConstant: 56),
        ])
    }

    @available(*, unavailable) required init?(coder: NSCoder) { fatalError() }

    override func viewDidChangeEffectiveAppearance() {
        super.viewDidChangeEffectiveAppearance()
        effectiveAppearance.performAsCurrentDrawingAppearance {
            card.layer?.backgroundColor = Theme.quickCard.cgColor
            card.layer?.borderColor = Theme.quickRing.cgColor
            card.layer?.borderWidth = 1
            card.layer?.shadowColor = Theme.quickShadow.cgColor
        }
    }

    override func viewDidMoveToWindow() {
        super.viewDidMoveToWindow()
        viewDidChangeEffectiveAppearance()
    }
}
