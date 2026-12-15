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

    private func commandKey(
        _ typed: String, ignoringModifiers: String? = nil, keyCode: UInt16, in panel: NSWindow,
        isARepeat: Bool = false
    ) -> NSEvent {
        NSEvent.keyEvent(
            with: .keyDown, location: .zero, modifierFlags: [.command], timestamp: 0,
            windowNumber: panel.windowNumber, context: nil, characters: typed,
            charactersIgnoringModifiers: ignoringModifiers ?? typed, isARepeat: isARepeat, keyCode: keyCode)!
    }

    @Test func commandWClosesOnTheFirstPressAndSwallowsRepeats() {
        let panel = makePanel()
        var closed = 0
        panel.onCloseShortcut = { closed += 1 }
        #expect(panel.performKeyEquivalent(with: commandKey("w", keyCode: 13, in: panel)))
        #expect(panel.performKeyEquivalent(with: commandKey("w", keyCode: 13, in: panel, isARepeat: true)))
        #expect(panel.performKeyEquivalent(with: commandKey("w", keyCode: 13, in: panel, isARepeat: true)))
        #expect(closed == 1)
    }

    @Test func commandQDoesNothingAndItsRepeatsNeitherButTheyAreTaken() {
        let panel = makePanel()
        var closed = 0
        panel.onCloseShortcut = { closed += 1 }
        panel.onEscape = { closed += 1 }
        #expect(panel.performKeyEquivalent(with: commandKey("q", keyCode: 12, in: panel)))
        #expect(panel.performKeyEquivalent(with: commandKey("q", keyCode: 12, in: panel, isARepeat: true)))
        #expect(closed == 0)
    }

    @Test func commandCommaOpensSettingsOnceAndIsNotRepeated() {
        let panel = makePanel()
        var opened = 0
        panel.onSettingsShortcut = { opened += 1 }
        #expect(panel.performKeyEquivalent(with: commandKey(",", keyCode: 43, in: panel)))
        #expect(panel.performKeyEquivalent(with: commandKey(",", keyCode: 43, in: panel, isARepeat: true)))
        #expect(opened == 1)
    }

    @Test func otherShortcutsAreNotTaken() {
        let panel = makePanel()
        panel.onCloseShortcut = {}
        #expect(!panel.performKeyEquivalent(with: commandKey("k", keyCode: 40, in: panel)))
    }

    /// What the key types with Command and without it, as the layouts give it.
    private let layoutSamples: [(typed: String, ignoringModifiers: String, keyCode: UInt16, isQ: Bool)] = [
        ("q", ";", 12, true),  // Greek Q types a semicolon
        ("q", "/", 12, true),  // Hebrew
        ("q", ",", 12, true),  // Bulgarian
        ("w", "'", 13, false),
        ("q", "'", 39, true),  // Dvorak - QWERTY Command: the key at Dvorak's apostrophe types q with Command
        ("й", "й", 12, true),  // Russian
        ("ц", "ц", 13, false),
    ]

    @Test func theShortcutsFollowWhatTheKeyTypesWithCommand() {
        for sample in layoutSamples {
            let panel = makePanel()
            var closed = 0
            panel.onCloseShortcut = { closed += 1 }
            let handled = panel.performKeyEquivalent(
                with: commandKey(
                    sample.typed, ignoringModifiers: sample.ignoringModifiers, keyCode: sample.keyCode, in: panel))
            #expect(handled)
            #expect(closed == (sample.isQ ? 0 : 1), "\(sample.typed) on \(sample.keyCode)")
        }
    }

    @Test func aLatinLetterOnTheKeyCodeOfQIsJudgedByTheLetter() {
        let panel = makePanel()
        var closed = 0
        panel.onCloseShortcut = { closed += 1 }
        #expect(!panel.performKeyEquivalent(with: commandKey("x", keyCode: 12, in: panel)))
        #expect(closed == 0)
    }

    @Test func afterACommandWWithoutAKeyUpThePanelWorksAgain() {
        let panel = makePanel()
        let textView = NSTextView(frame: NSRect(x: 0, y: 0, width: 300, height: 100))
        panel.contentView = textView
        #expect(panel.makeFirstResponder(textView))
        var closed = 0
        var escapes = 0
        panel.onCloseShortcut = { closed += 1 }
        panel.onEscape = { escapes += 1 }
        #expect(panel.performKeyEquivalent(with: commandKey("w", keyCode: 13, in: panel)))
        panel.sendEvent(key(0, in: panel))
        #expect(textView.string == "a")
        panel.sendEvent(key(53, in: panel))
        #expect(escapes == 1)
        #expect(panel.performKeyEquivalent(with: commandKey("w", keyCode: 13, in: panel)))
        #expect(closed == 2)
    }

    @Test func optionCommandQIsSwallowedLikeCommandQ() {
        let panel = makePanel()
        var closed = 0
        panel.onCloseShortcut = { closed += 1 }
        let event = NSEvent.keyEvent(
            with: .keyDown, location: .zero, modifierFlags: [.command, .option], timestamp: 0,
            windowNumber: panel.windowNumber, context: nil, characters: "q", charactersIgnoringModifiers: "q",
            isARepeat: false, keyCode: 12)!
        #expect(panel.performKeyEquivalent(with: event))
        #expect(closed == 0)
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

    private func click(at point: CGPoint, in panel: NSWindow) -> NSEvent {
        NSEvent.mouseEvent(
            with: .leftMouseDown, location: point, modifierFlags: [], timestamp: 0,
            windowNumber: panel.windowNumber, context: nil, eventNumber: 1, clickCount: 1, pressure: 1)!
    }

    @Test func aClickOutsideTheCardCountsAsOutsideAndTheCardEdgesAreInside() {
        let panel = makePanel()
        var outside = 0
        let card = NSRect(x: 60, y: 84, width: 750, height: 142)
        panel.cardFrame = { card }
        panel.onClickOutside = { outside += 1 }
        panel.sendEvent(click(at: CGPoint(x: 10, y: 10), in: panel))
        panel.sendEvent(click(at: CGPoint(x: 400, y: 60), in: panel))
        #expect(outside == 2)
        panel.sendEvent(click(at: CGPoint(x: 400, y: 150), in: panel))
        panel.sendEvent(click(at: CGPoint(x: 400, y: card.maxY), in: panel))
        panel.sendEvent(click(at: CGPoint(x: card.minX, y: 150), in: panel))
        #expect(outside == 2)
    }
}
