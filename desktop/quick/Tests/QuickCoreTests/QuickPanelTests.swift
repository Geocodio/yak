import AppKit
import Testing

@testable import QuickCore

@MainActor
struct QuickPanelTests {
    private func makePanel() -> QuickPanel {
        _ = NSApplication.shared
        return QuickPanel(size: CGSize(width: 810, height: 216))
    }

    private func key(_ code: UInt16, in panel: NSWindow, isARepeat: Bool = false) -> NSEvent {
        NSEvent.keyEvent(
            with: .keyDown, location: .zero, modifierFlags: [], timestamp: 0, windowNumber: panel.windowNumber,
            context: nil, characters: code == 53 ? "\u{1b}" : "a",
            charactersIgnoringModifiers: code == 53 ? "\u{1b}" : "a",
            isARepeat: isARepeat, keyCode: code)!
    }

    @Test func itTakesTypingWithoutMakingTheAppActive() {
        let panel = makePanel()
        #expect(panel.styleMask.contains(.nonactivatingPanel))
        #expect(panel.canBecomeKey)
        #expect(!panel.canBecomeMain)
        #expect(!panel.hidesOnDeactivate)
    }

    @Test func itFloatsOverFullScreenAppsOnEverySpace() {
        let panel = makePanel()
        #expect(panel.level == .floating)
        #expect(panel.collectionBehavior.contains(.canJoinAllSpaces))
        #expect(panel.collectionBehavior.contains(.fullScreenAuxiliary))
        #expect(!panel.isOpaque)
    }

    @Test func escapeAsksOnceAndIgnoresARepeat() {
        let panel = makePanel()
        var count = 0
        panel.onEscape = { count += 1 }
        panel.sendEvent(key(53, in: panel))
        panel.sendEvent(key(53, in: panel, isARepeat: true))
        panel.sendEvent(key(53, in: panel, isARepeat: true))
        #expect(count == 1)
    }

    @Test func aKeyReachesTheTextView() {
        let panel = makePanel()
        let textView = NSTextView(frame: NSRect(x: 0, y: 0, width: 300, height: 100))
        panel.contentView = textView
        #expect(panel.makeFirstResponder(textView))
        panel.sendEvent(key(0, in: panel))
        #expect(textView.string == "a")
    }
}
