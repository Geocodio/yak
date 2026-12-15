import AppKit
import Testing
import os

@testable import QuickCore

@MainActor
struct EscapeKeyTests {
    private func makeWindow() -> ConnectWindow {
        _ = NSApplication.shared
        return ConnectWindow(
            contentRect: NSRect(x: 0, y: 0, width: 200, height: 100), styleMask: [.titled], backing: .buffered,
            defer: true)
    }

    private func escape(
        in window: NSWindow, isARepeat: Bool = false, flags: NSEvent.ModifierFlags = [], keyCode: UInt16 = 53
    ) -> NSEvent {
        NSEvent.keyEvent(
            with: .keyDown, location: .zero, modifierFlags: flags, timestamp: 0, windowNumber: window.windowNumber,
            context: nil, characters: "\u{1b}", charactersIgnoringModifiers: "\u{1b}", isARepeat: isARepeat,
            keyCode: keyCode)!
    }

    private func presses(in window: ConnectWindow, _ event: NSEvent) -> Int {
        var count = 0
        window.onEscape = { count += 1 }
        window.sendEvent(event)
        return count
    }

    @Test func aPlainEscapeIsHandled() {
        let window = makeWindow()
        #expect(presses(in: window, escape(in: window)) == 1)
    }

    @Test func aRepeatedEscapeIsSwallowedWithoutAsking() {
        let window = makeWindow()
        #expect(presses(in: window, escape(in: window, isARepeat: true)) == 0)
    }

    @Test func capsLockIsNotAModifier() {
        let window = makeWindow()
        #expect(presses(in: window, escape(in: window, flags: [.capsLock])) == 1)
    }

    @Test(arguments: [NSEvent.ModifierFlags.command, .option, .control, .shift])
    func aModifierMakesItAnotherKey(flag: NSEvent.ModifierFlags) {
        let window = makeWindow()
        #expect(presses(in: window, escape(in: window, flags: [flag])) == 0)
    }

    @Test func anotherKeyIsNotEscape() {
        let window = makeWindow()
        #expect(presses(in: window, escape(in: window, keyCode: 36)) == 0)
    }

    @Test func theKeyGoesOnWhileATextViewHasMarkedText() {
        let window = makeWindow()
        let textView = NSTextView(frame: NSRect(x: 0, y: 0, width: 200, height: 100))
        window.contentView = textView
        #expect(window.makeFirstResponder(textView))
        textView.setMarkedText(
            "k", selectedRange: NSRange(location: 1, length: 0), replacementRange: NSRange(location: 0, length: 0))
        #expect(textView.hasMarkedText())
        #expect(presses(in: window, escape(in: window)) == 0)
        #expect(presses(in: window, escape(in: window, isARepeat: true)) == 0)
        textView.unmarkText()
        #expect(presses(in: window, escape(in: window)) == 1)
    }

    @Test(arguments: [("w", "w", UInt16(13)), ("w", ";", 13), ("ц", "ц", 13)])
    func commandWClosesTheConnectWindowByTheSameLetterRuleAsThePanel(
        typed: String, ignoringModifiers: String, keyCode: UInt16
    ) {
        let window = makeWindow()
        window.isReleasedWhenClosed = false
        let closed = OSAllocatedUnfairLock(initialState: 0)
        let observer = NotificationCenter.default.addObserver(
            forName: NSWindow.willCloseNotification, object: window, queue: nil
        ) { _ in closed.withLock { $0 += 1 } }
        defer { NotificationCenter.default.removeObserver(observer) }
        let event = NSEvent.keyEvent(
            with: .keyDown, location: .zero, modifierFlags: [.command], timestamp: 0,
            windowNumber: window.windowNumber, context: nil, characters: typed,
            charactersIgnoringModifiers: ignoringModifiers, isARepeat: false, keyCode: keyCode)!
        #expect(window.performKeyEquivalent(with: event))
        #expect(closed.withLock { $0 } == 1)
    }
}
