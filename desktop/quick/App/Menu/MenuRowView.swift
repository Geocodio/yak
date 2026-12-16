import AppKit
import QuartzCore
import QuickCore

/// One line of the menu with a marker, a title, a second line, and at the end a time, the letter of an installation or a
/// button. Drawn by hand so the text of a row can change while the menu is open without a new view. The look is the
/// boards A2 to A3b, in the system font.
@MainActor
final class MenuRowView: NSView {
    enum Leading: Equatable {
        case dot(Tone)
        case spinner
        case symbol(String, Tone)
        case letter(String)
    }

    enum Tone: Equatable { case accent, failure, info, warning, muted }

    struct Content: Equatable {
        var leading: Leading
        var title: String
        var subtitle: String
        var trailingText: String?
        var letter: String?
        var buttonTitle: String?
        /// "Ready to merge" rows: the age gives way to a Merge pill under the pointer.
        var mergeState: RowMergeState = .none
    }

    static let width: CGFloat = 400
    static let height: CGFloat = 44
    private static let inset: CGFloat = 8
    private static let padding: CGFloat = 10

    private(set) var content: Content
    /// Whether a click does anything; a row of a task that may have started already does not.
    var isActionable: Bool
    var onClick: (() -> Void)?
    var onHover: ((Bool) -> Void)?
    var onMerge: (() -> Void)?
    private var isHovered = false
    private let spinner = CAShapeLayer()
    private let spinnerTrack = CAShapeLayer()

    init(content: Content, isActionable: Bool = true) {
        self.content = content
        self.isActionable = isActionable
        super.init(frame: NSRect(x: 0, y: 0, width: Self.width, height: Self.height))
        autoresizingMask = [.width]
        wantsLayer = true
        setAccessibilityElement(true)
        setAccessibilityRole(.button)
        configureSpinner()
        refreshAccessibility()
    }

    @available(*, unavailable)
    required init?(coder: NSCoder) { fatalError("init(coder:) is not used") }

    func update(_ content: Content, isActionable: Bool) {
        self.isActionable = isActionable
        guard content != self.content else { return }
        self.content = content
        spinner.isHidden = content.leading != .spinner
        spinnerTrack.isHidden = spinner.isHidden
        refreshAccessibility()
        needsDisplay = true
    }

    private func refreshAccessibility() {
        setAccessibilityLabel(
            [content.title, content.subtitle, content.trailingText].compactMap { $0 }.joined(separator: ", "))
    }

    /// The row shown as pointed at, for the debug renderer.
    func showHighlighted() {
        isHovered = true
        needsDisplay = true
    }

    // MARK: Pointer

    override func updateTrackingAreas() {
        super.updateTrackingAreas()
        for area in trackingAreas { removeTrackingArea(area) }
        addTrackingArea(
            NSTrackingArea(rect: .zero, options: [.mouseEnteredAndExited, .activeAlways, .inVisibleRect], owner: self))
    }

    override func mouseEntered(with event: NSEvent) { setHovered(true) }
    override func mouseExited(with event: NSEvent) { setHovered(false) }

    private func setHovered(_ hovered: Bool) {
        guard isHovered != hovered else { return }
        isHovered = hovered
        needsDisplay = true
        onHover?(hovered)
    }

    private static let mergeFont = NSFont.systemFont(ofSize: 11.5, weight: .semibold)

    /// The Merge pill at the end of the row, after the installation letter.
    private var mergePillRect: NSRect {
        var right = bounds.maxX - Self.inset - Self.padding
        if content.letter != nil { right -= 18 + 6 }
        let width =
            ceil((String(localized: "Merge") as NSString).size(withAttributes: [.font: Self.mergeFont]).width) + 18
        return NSRect(x: right - width, y: bounds.midY - 11, width: width, height: 22)
    }

    private var showsMergePill: Bool { content.mergeState == .available && isHovered }

    override func mouseUp(with event: NSEvent) {
        let point = convert(event.locationInWindow, from: nil)
        guard isActionable, bounds.contains(point) else { return }
        // The menu stays open so the row can show its spinner while the merge runs.
        if showsMergePill, mergePillRect.contains(point) {
            onMerge?()
            return
        }
        // The menu closes first, so what the click opens is not behind the closing menu.
        enclosingMenuItem?.menu?.cancelTracking()
        let action = onClick
        DispatchQueue.main.async { action?() }
    }

    override func viewDidMoveToWindow() {
        super.viewDidMoveToWindow()
        guard window != nil, content.leading == .spinner,
            !NSWorkspace.shared.accessibilityDisplayShouldReduceMotion,
            spinner.animation(forKey: "spin") == nil
        else { return }
        let rotation = CABasicAnimation(keyPath: "transform.rotation.z")
        rotation.fromValue = 0
        rotation.toValue = -2 * Double.pi
        rotation.duration = 1
        rotation.repeatCount = .infinity
        spinner.add(rotation, forKey: "spin")
    }

    // MARK: Drawing

    private func configureSpinner() {
        for layer in [spinnerTrack, spinner] {
            layer.fillColor = nil
            layer.lineWidth = 2
            layer.lineCap = .round
            self.layer?.addSublayer(layer)
        }
        let center = CGPoint(x: Self.inset + Self.padding + 8, y: Self.height / 2)
        let frame = CGRect(x: center.x - 7, y: center.y - 7, width: 14, height: 14)
        for layer in [spinnerTrack, spinner] {
            layer.bounds = CGRect(origin: .zero, size: frame.size)
            layer.position = center
        }
        let box = CGRect(x: 1, y: 1, width: 12, height: 12)
        spinnerTrack.path = CGPath(ellipseIn: box, transform: nil)
        let arc = CGMutablePath()
        arc.addArc(
            center: CGPoint(x: 7, y: 7), radius: 6, startAngle: .pi / 2, endAngle: .pi / 2 - 1.6 * .pi / 1,
            clockwise: true)
        spinner.path = arc
        spinner.isHidden = content.leading != .spinner
        spinnerTrack.isHidden = spinner.isHidden
    }

    override func viewDidChangeEffectiveAppearance() {
        super.viewDidChangeEffectiveAppearance()
        effectiveAppearance.performAsCurrentDrawingAppearance {
            spinner.strokeColor = Theme.quickCaret.cgColor
            spinnerTrack.strokeColor = Theme.quickCaret.withAlphaComponent(0.2).cgColor
        }
    }

    override func layout() {
        super.layout()
        viewDidChangeEffectiveAppearance()
    }

    private func color(_ tone: Tone) -> NSColor {
        switch tone {
        case .accent: Theme.quickCaret
        case .failure: Theme.quickDotFailure
        case .info: Theme.quickDotInfo
        case .warning: NSColor(Theme.warning)
        case .muted: Theme.quickMuted
        }
    }

    override func draw(_ dirtyRect: NSRect) {
        let isHighlighted = isActionable && (isHovered || enclosingMenuItem?.isHighlighted == true)
        let box = bounds.insetBy(dx: Self.inset, dy: 0)
        if isHighlighted {
            Theme.quickRowActive.setFill()
            NSBezierPath(roundedRect: box, xRadius: 9, yRadius: 9).fill()
        }
        let left = box.minX + Self.padding
        var right = box.maxX - Self.padding
        let midY = bounds.midY

        // The end of the row, from the right.
        if let letter = content.letter {
            let badge = NSRect(x: right - 18, y: midY - 9, width: 18, height: 18)
            Theme.quickAvatar.setFill()
            NSBezierPath(roundedRect: badge, xRadius: 5, yRadius: 5).fill()
            drawCentered(
                letter, in: badge, font: .systemFont(ofSize: 10.5, weight: .semibold), color: .white)
            right = badge.minX - 6
        }
        if let title = content.buttonTitle {
            let font = NSFont.systemFont(ofSize: 12.5, weight: .medium)
            let size = (title as NSString).size(withAttributes: [.font: font])
            let button = NSRect(x: right - size.width - 24, y: midY - 14, width: size.width + 24, height: 28)
            Theme.quickChipFill.setFill()
            let path = NSBezierPath(roundedRect: button.insetBy(dx: 0.5, dy: 0.5), xRadius: 8, yRadius: 8)
            path.fill()
            Theme.quickChipBorder.setStroke()
            path.lineWidth = 1
            path.stroke()
            drawCentered(title, in: button, font: font, color: Theme.quickText)
            right = button.minX - 8
        } else if showsMergePill {
            let pill = mergePillRect
            NSColor(Theme.ok).setFill()
            NSBezierPath(roundedRect: pill, xRadius: 11, yRadius: 11).fill()
            drawCentered(
                String(localized: "Merge"), in: pill, font: Self.mergeFont, color: NSColor(Theme.accentInk))
            right = pill.minX - 8
        } else if let text = content.trailingText {
            let font = NSFont.systemFont(ofSize: 12)
            let width = ceil((text as NSString).size(withAttributes: [.font: font]).width)
            draw(
                text, in: NSRect(x: right - width, y: midY - 8, width: width, height: 16), font: font,
                color: Theme.quickMuted)
            right -= width + 8
        }

        // The marker at the start.
        let marker = NSRect(x: left, y: midY - 8, width: 16, height: 16)
        switch content.leading {
        case .dot(let tone):
            color(tone).setFill()
            NSBezierPath(ovalIn: NSRect(x: marker.midX - 4.5, y: midY - 4.5, width: 9, height: 9)).fill()
        case .spinner: break
        case .symbol(let name, let tone):
            if let image = NSImage(systemSymbolName: name, accessibilityDescription: nil)?
                .withSymbolConfiguration(.init(pointSize: 13, weight: .regular))
            {
                let tinted = image.tinted(color(tone))
                let size = tinted.size
                tinted.draw(
                    in: NSRect(
                        x: marker.midX - size.width / 2, y: midY - size.height / 2, width: size.width,
                        height: size.height))
            }
        case .letter(let letter):
            let badge = NSRect(x: marker.minX - 1, y: midY - 9, width: 18, height: 18)
            Theme.quickAvatar.setFill()
            NSBezierPath(roundedRect: badge, xRadius: 5, yRadius: 5).fill()
            drawCentered(letter, in: badge, font: .systemFont(ofSize: 10.5, weight: .semibold), color: .white)
        }

        let textLeft = left + 16 + 10
        let textWidth = max(right - textLeft - 8, 0)
        draw(
            content.title, in: NSRect(x: textLeft, y: midY + 1, width: textWidth, height: 17),
            font: .systemFont(ofSize: 13.5, weight: .medium), color: Theme.quickText)
        draw(
            content.subtitle, in: NSRect(x: textLeft, y: midY - 17, width: textWidth, height: 16),
            font: .systemFont(ofSize: 12), color: Theme.quickMuted)
    }

    private func draw(_ text: String, in rect: NSRect, font: NSFont, color: NSColor) {
        let style = NSMutableParagraphStyle()
        style.lineBreakMode = .byTruncatingTail
        (text as NSString).draw(
            with: rect, options: [.usesLineFragmentOrigin, .truncatesLastVisibleLine],
            attributes: [.font: font, .foregroundColor: color, .paragraphStyle: style])
    }

    private func drawCentered(_ text: String, in rect: NSRect, font: NSFont, color: NSColor) {
        let size = (text as NSString).size(withAttributes: [.font: font])
        (text as NSString).draw(
            at: NSPoint(x: rect.midX - size.width / 2, y: rect.midY - size.height / 2),
            withAttributes: [.font: font, .foregroundColor: color])
    }
}

extension NSImage {
    /// A symbol in one color, resolved for the appearance that draws it.
    fileprivate func tinted(_ color: NSColor) -> NSImage {
        let image = copy() as! NSImage
        image.lockFocus()
        color.set()
        NSRect(origin: .zero, size: image.size).fill(using: .sourceAtop)
        image.unlockFocus()
        image.isTemplate = false
        return image
    }
}

/// The heading of a section: its name and, at the end, the number of tasks.
@MainActor
final class MenuHeaderView: NSView {
    static let height: CGFloat = 28
    private var title: String
    private var count: Int

    init(title: String, count: Int) {
        self.title = title
        self.count = count
        super.init(frame: NSRect(x: 0, y: 0, width: MenuRowView.width, height: Self.height))
        autoresizingMask = [.width]
        setAccessibilityElement(true)
        setAccessibilityRole(.staticText)
        setAccessibilityLabel("\(title), \(count)")
    }

    @available(*, unavailable)
    required init?(coder: NSCoder) { fatalError("init(coder:) is not used") }

    func update(title: String, count: Int) {
        guard title != self.title || count != self.count else { return }
        self.title = title
        self.count = count
        setAccessibilityLabel("\(title), \(count)")
        needsDisplay = true
    }

    override func draw(_ dirtyRect: NSRect) {
        let font = NSFont.systemFont(ofSize: 12, weight: .semibold)
        let attributes: [NSAttributedString.Key: Any] = [.font: font, .foregroundColor: Theme.quickMuted]
        let y = bounds.minY + 5
        (title as NSString).draw(at: NSPoint(x: 18, y: y), withAttributes: attributes)
        let number = String(count) as NSString
        let width = number.size(withAttributes: attributes).width
        number.draw(at: NSPoint(x: bounds.maxX - 18 - width, y: y), withAttributes: attributes)
    }
}

/// The top of a menu with nothing in it: the yak and a line about the hotkey (board A3c).
@MainActor
final class MenuQuietView: NSView {
    static let height: CGFloat = 74
    /// The hotkey that is registered; nil when none is, and the line then points to the menu.
    private let hotkey: String?

    private var hint: String {
        hotkey.map { String(localized: "Start a task with \($0) from any app.") }
            ?? String(localized: "Start a task from this menu.")
    }

    init(hotkey: String?) {
        self.hotkey = hotkey
        super.init(frame: NSRect(x: 0, y: 0, width: MenuRowView.width, height: Self.height))
        autoresizingMask = [.width]
        setAccessibilityElement(true)
        setAccessibilityRole(.staticText)
        setAccessibilityLabel("\(String(localized: "Nothing is running")), \(hint)")
    }

    @available(*, unavailable)
    required init?(coder: NSCoder) { fatalError("init(coder:) is not used") }

    override func draw(_ dirtyRect: NSRect) {
        NSImage(named: "mascot")?.draw(in: NSRect(x: 16, y: 12, width: 52, height: 52))
        let title = String(localized: "Nothing is running") as NSString
        title.draw(
            at: NSPoint(x: 82, y: bounds.midY + 1),
            withAttributes: [
                .font: NSFont.systemFont(ofSize: 14, weight: .semibold), .foregroundColor: Theme.quickText,
            ])
        (hint as NSString).draw(
            at: NSPoint(x: 82, y: bounds.midY - 19),
            withAttributes: [.font: NSFont.systemFont(ofSize: 12.5), .foregroundColor: Theme.quickMuted])
    }
}

extension MenuRowView.Content {
    init(row: ActiveTaskRow, merging: Set<String> = []) {
        let mergeState = row.mergeState(merging: merging)
        let leading: MenuRowView.Leading =
            switch row.marker {
            case .needsYou: .dot(.accent)
            case .failed: .dot(.failure)
            case .unseen: mergeState == .merging ? .spinner : .dot(.info)
            case .working: .spinner
            case .waitingOffline: .symbol("wifi.slash", .warning)
            case .refused: .symbol("exclamationmark.triangle", .failure)
            case .lastSeen: .symbol("clock", .muted)
            }
        self.init(
            leading: leading, title: row.title, subtitle: row.subtitle,
            trailingText: row.actionTitle == nil && mergeState != .merging ? row.age : nil,
            letter: row.actionTitle == nil ? row.installationLetter : nil,
            buttonTitle: row.actionTitle, mergeState: mergeState)
    }

    init(problem: InstallationProblem) {
        let leading: MenuRowView.Leading =
            switch problem.kind {
            case .signedOut, .appTooOld, .serverTooOld: .letter(problem.letter)
            case .offline: .symbol("wifi.slash", .muted)
            case .notAnswering: .symbol("exclamationmark.triangle", .warning)
            }
        self.init(
            leading: leading, title: problem.title, subtitle: problem.detail, trailingText: nil, letter: nil,
            buttonTitle: problem.actionTitle)
    }
}
