import Foundation

/// Whether the hotkey window is open, fading out or closed. The panel is taken off the screen when a close starts, so
/// it gives up the keyboard at once; a fade is only a picture of it going away.
public struct PanelLifecycle: Equatable, Sendable {
    public enum Close: Equatable, Sendable {
        /// Already closed or closing.
        case none
        /// Off the screen, with no fade.
        case immediately
        /// Off the screen, with a fade that ends with `fadeFinished(_:)` for this generation.
        case fade(generation: Int)
    }

    private enum Phase: Equatable { case closed, open, fading }
    private var phase = Phase.closed
    private var generation = 0

    public init() {}

    public var isOpen: Bool { phase == .open }
    public var isFading: Bool { phase == .fading }

    /// Opens the panel. True when a fade was running: it must stop, and what it shows must go.
    public mutating func open() -> Bool {
        let wasFading = phase == .fading
        generation += 1
        phase = .open
        return wasFading
    }

    public mutating func close(reduceMotion: Bool) -> Close {
        guard phase == .open else { return .none }
        generation += 1
        if reduceMotion {
            phase = .closed
            return .immediately
        }
        phase = .fading
        return .fade(generation: generation)
    }

    /// True when this fade is the current one and its picture must go. A fade that was cancelled, or replaced by a
    /// later one, gets false.
    public mutating func fadeFinished(_ finished: Int) -> Bool {
        guard phase == .fading, finished == generation else { return false }
        phase = .closed
        return true
    }
}
