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

    @Test func itNeverHidesWithTheApp() {
        #expect(!makePanel().canHide)
    }

    private func shortcut(_ character: String, in panel: NSWindow) -> NSEvent {
        NSEvent.keyEvent(
            with: .keyDown, location: .zero, modifierFlags: [.command], timestamp: 0,
            windowNumber: panel.windowNumber, context: nil, characters: character,
            charactersIgnoringModifiers: character, isARepeat: false, keyCode: 0)!
    }

    @Test(arguments: ["q", "w"])
    func commandQAndCommandWCloseThePanelOnly(character: String) {
        let panel = makePanel()
        var closed = 0
        panel.onCloseShortcut = { closed += 1 }
        #expect(panel.performKeyEquivalent(with: shortcut(character, in: panel)))
        #expect(closed == 1)
    }

    @Test func otherShortcutsAreNotTaken() {
        let panel = makePanel()
        panel.onCloseShortcut = {}
        #expect(!panel.performKeyEquivalent(with: shortcut("k", in: panel)))
    }

    @Test func cancelOperationWhileComposingDoesNotAsk() {
        let panel = makePanel()
        let textView = NSTextView(frame: NSRect(x: 0, y: 0, width: 300, height: 100))
        panel.contentView = textView
        #expect(panel.makeFirstResponder(textView))
        var count = 0
        panel.onEscape = { count += 1 }
        textView.setMarkedText(
            "k", selectedRange: NSRange(location: 1, length: 0), replacementRange: NSRange(location: 0, length: 0))
        panel.cancelOperation(nil)
        #expect(count == 0)
        textView.unmarkText()
        panel.cancelOperation(nil)
        #expect(count == 1)
    }

    private func shortcut(_ character: String, keyCode: UInt16, in panel: NSWindow, isARepeat: Bool = false)
        -> NSEvent
    {
        NSEvent.keyEvent(
            with: .keyDown, location: .zero, modifierFlags: [.command], timestamp: 0,
            windowNumber: panel.windowNumber, context: nil, characters: character,
            charactersIgnoringModifiers: character, isARepeat: isARepeat, keyCode: keyCode)!
    }

    @Test(arguments: [("й", UInt16(12)), ("ц", UInt16(13)), ("ό", UInt16(12)), ("ς", UInt16(13))])
    func theShortcutsWorkOnLayoutsWithoutLatinLetters(character: String, keyCode: UInt16) {
        let panel = makePanel()
        var closed = 0
        panel.onCloseShortcut = { closed += 1 }
        #expect(panel.performKeyEquivalent(with: shortcut(character, keyCode: keyCode, in: panel)))
        #expect(closed == 1)
    }

    @Test func aLatinLetterOnAnotherKeyCodeIsJudgedByTheLetter() {
        let panel = makePanel()
        var closed = 0
        panel.onCloseShortcut = { closed += 1 }
        #expect(!panel.performKeyEquivalent(with: shortcut("x", keyCode: 12, in: panel)))
        #expect(panel.performKeyEquivalent(with: shortcut("q", keyCode: 7, in: panel)))
        #expect(closed == 1)
    }

    @Test func aHeldShortcutClosesOnceAndItsRepeatsAndTheReleaseAreHeldBack() {
        let panel = makePanel()
        var closed = 0
        var released = 0
        panel.onCloseShortcut = { closed += 1 }
        panel.onCloseShortcutReleased = { released += 1 }
        #expect(panel.performKeyEquivalent(with: shortcut("w", keyCode: 13, in: panel)))
        #expect(panel.performKeyEquivalent(with: shortcut("w", keyCode: 13, in: panel, isARepeat: true)))
        #expect(panel.performKeyEquivalent(with: shortcut("w", keyCode: 13, in: panel, isARepeat: true)))
        #expect(closed == 1)
        #expect(released == 0)
        let keyUp = NSEvent.keyEvent(
            with: .keyUp, location: .zero, modifierFlags: [], timestamp: 0, windowNumber: panel.windowNumber,
            context: nil, characters: "w", charactersIgnoringModifiers: "w", isARepeat: false, keyCode: 13)!
        panel.sendEvent(keyUp)
        #expect(released == 1)
        #expect(panel.performKeyEquivalent(with: shortcut("w", keyCode: 13, in: panel)))
        #expect(closed == 2)
    }

    private func click(at point: CGPoint, in panel: NSWindow) -> NSEvent {
        NSEvent.mouseEvent(
            with: .leftMouseDown, location: point, modifierFlags: [], timestamp: 0,
            windowNumber: panel.windowNumber, context: nil, eventNumber: 1, clickCount: 1, pressure: 1)!
    }

    @Test func aClickOutsideTheCardCountsAsOutside() {
        let panel = makePanel()
        var outside = 0
        panel.cardFrame = { NSRect(x: 60, y: 84, width: 750, height: 142) }
        panel.onClickOutside = { outside += 1 }
        panel.sendEvent(click(at: CGPoint(x: 10, y: 10), in: panel))
        panel.sendEvent(click(at: CGPoint(x: 400, y: 60), in: panel))
        #expect(outside == 2)
        panel.sendEvent(click(at: CGPoint(x: 400, y: 150), in: panel))
        #expect(outside == 2)
    }
}
