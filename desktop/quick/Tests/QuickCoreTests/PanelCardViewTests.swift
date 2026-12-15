import AppKit
import Testing

@testable import QuickCore

@MainActor
struct PanelCardViewTests {
    private func makeView() -> (NSWindow, PanelCardView) {
        _ = NSApplication.shared
        let size = PanelCardView.windowSize(cardHeight: 142)
        let view = PanelCardView(cardHeight: 142, fill: .white, ring: .gray, shadow: .black)
        view.frame = NSRect(origin: .zero, size: size)
        let window = NSWindow(contentRect: view.frame, styleMask: [.borderless], backing: .buffered, defer: false)
        window.contentView = view
        window.layoutIfNeeded()
        view.layoutSubtreeIfNeeded()
        // Core Animation only animates a layer that has been drawn once.
        window.display()
        CATransaction.flush()
        return (window, view)
    }

    @Test func theShadowLayerStaysVisibleAfterLayout() {
        let (window, view) = makeView()
        _ = window
        let layer = view.shadowLayer
        #expect(layer.opacity == 1)
        #expect(!layer.masksToBounds)
        #expect(layer.shadowOpacity == 1)
        #expect(layer.shadowRadius == 30)
        #expect(layer.shadowOffset == CGSize(width: 0, height: -24))
        #expect(layer.superlayer === view.layer)
        #expect(layer.frame == view.card.frame)
        #expect(layer.shadowPath != nil)
    }

    @Test func aNewHeightKeepsTheTopEdgeAndTheShadowFollows() {
        let (window, view) = makeView()
        _ = window
        view.setCardHeight(300)
        view.setFrameSize(PanelCardView.windowSize(cardHeight: 300))
        view.layoutSubtreeIfNeeded()
        #expect(view.card.frame.height == 300)
        #expect(view.card.frame.maxY == view.bounds.height - PanelCardView.margins.top)
        #expect(view.shadowLayer.frame == view.card.frame)
    }

    @Test func theCardIsCenteredWithRoomForTheShadow() {
        let (window, view) = makeView()
        _ = window
        #expect(view.card.frame.width == 750)
        #expect(view.card.frame.height == 142)
        let margins = PanelCardView.margins
        // Blur 60 points with a 24 point offset: sides and bottom need the blur, the top the blur less the offset.
        #expect(margins.left >= 60 && margins.right >= 60)
        #expect(margins.bottom >= 60 + 24)
        #expect(margins.top >= 60 - 24)
        #expect(view.card.frame.minX == margins.left)
        #expect(view.frame.height - view.card.frame.maxY == margins.top)
    }

    @Test func theShadowFollowsTheCardWithoutAnimation() {
        let (window, view) = makeView()
        _ = window
        view.shadowLayer.removeAllAnimations()
        view.setFrameSize(NSSize(width: view.frame.width, height: view.frame.height + 200))
        view.needsLayout = true
        view.layoutSubtreeIfNeeded()
        #expect(view.shadowLayer.animationKeys() == nil)
        #expect(view.shadowLayer.frame == view.card.frame)
    }
}
