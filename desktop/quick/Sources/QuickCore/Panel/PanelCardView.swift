import AppKit

/// The content of the hotkey window: a card with a hairline ring and a soft shadow, inside a transparent margin that is
/// large enough for the shadow (blur 60 points, offset 24 points down). The shadow is a layer of its own below the
/// card, because AppKit owns opacity, clipping and shadow of a view's own layer and resets them at layout.
public final class PanelCardView: NSView {
    public static let cardWidth: CGFloat = 750
    public static let cornerRadius: CGFloat = 20
    public static let margins = NSEdgeInsets(top: 36, left: 60, bottom: 84, right: 60)

    /// Subviews of the card go here.
    public let card = NSView()
    public let shadowLayer = CALayer()
    public private(set) var cardHeight: CGFloat
    private let ring: NSColor
    private let fill: NSColor
    private let shadowColor: NSColor

    public static func windowSize(cardHeight: CGFloat) -> CGSize {
        CGSize(
            width: cardWidth + margins.left + margins.right,
            height: cardHeight + margins.top + margins.bottom)
    }

    public init(cardHeight: CGFloat, fill: NSColor, ring: NSColor, shadow: NSColor) {
        self.cardHeight = cardHeight
        self.fill = fill
        self.ring = ring
        self.shadowColor = shadow
        super.init(frame: NSRect(origin: .zero, size: Self.windowSize(cardHeight: cardHeight)))
        wantsLayer = true
        autoresizingMask = [.width, .height]
        shadowLayer.cornerRadius = Self.cornerRadius
        shadowLayer.shadowRadius = 30
        shadowLayer.shadowOffset = CGSize(width: 0, height: -24)
        shadowLayer.shadowOpacity = 1
        layer?.addSublayer(shadowLayer)
        card.wantsLayer = true
        card.layer?.cornerRadius = Self.cornerRadius
        card.layer?.borderWidth = 1
        addSubview(card)
        applyColors()
    }

    @available(*, unavailable) required init?(coder: NSCoder) { fatalError() }

    /// A new card height. The top edge of the card stays; the owner resizes the window to `windowSize`.
    public func setCardHeight(_ height: CGFloat) {
        guard height != cardHeight else { return }
        cardHeight = height
        needsLayout = true
    }

    override public func layout() {
        super.layout()
        // The card keeps its size and its distance from the top, the window grows or shrinks below it.
        // The shadow layer is not a view's own layer, so Core Animation would animate it behind the card.
        CATransaction.begin()
        CATransaction.setDisableActions(true)
        defer { CATransaction.commit() }
        card.frame = NSRect(
            x: Self.margins.left, y: bounds.height - Self.margins.top - cardHeight, width: Self.cardWidth,
            height: cardHeight)
        shadowLayer.frame = card.frame
        shadowLayer.shadowPath = CGPath(
            roundedRect: shadowLayer.bounds, cornerWidth: Self.cornerRadius, cornerHeight: Self.cornerRadius,
            transform: nil)
    }

    override public func viewDidChangeEffectiveAppearance() {
        super.viewDidChangeEffectiveAppearance()
        applyColors()
    }

    override public func viewDidMoveToWindow() {
        super.viewDidMoveToWindow()
        applyColors()
    }

    private func applyColors() {
        effectiveAppearance.performAsCurrentDrawingAppearance {
            shadowLayer.backgroundColor = fill.cgColor
            shadowLayer.shadowColor = shadowColor.cgColor
            card.layer?.backgroundColor = fill.cgColor
            card.layer?.borderColor = ring.cgColor
        }
    }
}
