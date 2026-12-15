import CoreGraphics

/// Where the hotkey window goes. Every function is pure: the window asks again at each opening.
public enum PanelPlacement {
    /// A display's whole frame and the part of it the menu bar and Dock leave free, both in screen coordinates.
    public struct Display: Equatable {
        public let frame: CGRect
        public let visibleFrame: CGRect

        public init(frame: CGRect, visibleFrame: CGRect) {
            self.frame = frame
            self.visibleFrame = visibleFrame
        }
    }

    /// The free part of the display that has the pointer; the first display when none has it.
    public static func visibleFrame(containing point: CGPoint, in displays: [Display]) -> CGRect? {
        (displays.first { $0.frame.contains(point) } ?? displays.first)?.visibleFrame
    }

    /// Centered, with the card's top edge a quarter of the free height below the top. `cardTopInset` is the margin
    /// above the card inside the window (room for its shadow). The window stays inside `visibleFrame`.
    public static func frame(size: CGSize, cardTopInset: CGFloat, in visibleFrame: CGRect) -> CGRect {
        let top = visibleFrame.maxY - visibleFrame.height * 0.25 + cardTopInset
        let origin = CGPoint(x: visibleFrame.midX - size.width / 2, y: top - size.height)
        return clamped(CGRect(origin: origin, size: size), in: visibleFrame)
    }

    /// A new height with the top edge where it was. The window moves up only as far as needed to stay on the display.
    public static func resized(_ frame: CGRect, toHeight height: CGFloat, in visibleFrame: CGRect) -> CGRect {
        var resized = CGRect(x: frame.minX, y: frame.maxY - height, width: frame.width, height: height)
        if resized.minY < visibleFrame.minY, resized.maxY <= visibleFrame.maxY {
            resized.origin.y = min(visibleFrame.minY, visibleFrame.maxY - height)
        }
        return resized
    }

    private static func clamped(_ frame: CGRect, in visibleFrame: CGRect) -> CGRect {
        var frame = frame
        frame.origin.x = max(visibleFrame.minX, min(frame.minX, visibleFrame.maxX - frame.width))
        frame.origin.y = max(visibleFrame.minY, min(frame.minY, visibleFrame.maxY - frame.height))
        // A window taller than the display keeps its top edge on it.
        if frame.height > visibleFrame.height { frame.origin.y = visibleFrame.maxY - frame.height }
        if frame.width > visibleFrame.width { frame.origin.x = visibleFrame.minX }
        return frame
    }
}
