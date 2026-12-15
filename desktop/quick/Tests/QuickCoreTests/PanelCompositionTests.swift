import AppKit
import Testing

@testable import QuickCore

/// A text view whose input method takes the composition away when it is told to stop composing, as some do.
private final class DiscardingTextView: NSTextView {
    override func unmarkText() {
        let marked = markedRange()
        super.unmarkText()
        if marked.length > 0 { textStorage?.replaceCharacters(in: marked, with: "") }
    }
}

@MainActor
struct PanelCompositionTests {
    private func makeTextView(_ type: NSTextView.Type = NSTextView.self, text: String, caret: Int) -> (
        NSWindow, NSTextView
    ) {
        let window = NSWindow(
            contentRect: NSRect(x: 0, y: 0, width: 300, height: 100), styleMask: [.titled], backing: .buffered,
            defer: false)
        let textView = type.init(frame: window.contentLayoutRect)
        textView.allowsUndo = true
        window.contentView = textView
        textView.string = text
        textView.setSelectedRange(NSRange(location: caret, length: 0))
        textView.undoManager?.removeAllActions()
        textView.setMarkedText(
            "ef", selectedRange: NSRange(location: 2, length: 0),
            replacementRange: NSRange(location: NSNotFound, length: 0))
        return (window, textView)
    }

    @Test func withoutCompositionThereIsNothingToCommit() {
        let ui = PanelUIState()
        let (window, textView) = makeTextView(text: "one", caret: 3)
        textView.unmarkText()
        ui.textView = textView
        #expect(ui.commitComposition() == nil)
        _ = window
    }

    @Test func compositionThatStaysIsCommittedInPlace() {
        let ui = PanelUIState()
        let (window, textView) = makeTextView(text: "one two", caret: 3)
        ui.textView = textView
        #expect(ui.commitComposition() == "oneef two")
        #expect(!textView.hasMarkedText())
        #expect(textView.selectedRange() == NSRange(location: 5, length: 0))
        _ = window
    }

    @Test func compositionThatTheInputMethodTookIsPutBackWhereItWasAndUndoIsCleared() throws {
        let ui = PanelUIState()
        let (window, textView) = makeTextView(DiscardingTextView.self, text: "one two", caret: 3)
        ui.textView = textView
        #expect(ui.commitComposition() == "oneef two")
        #expect(textView.string == "oneef two")
        #expect(textView.selectedRange() == NSRange(location: 5, length: 0))
        let undoManager = try #require(textView.undoManager)
        // Nothing of the composition is left to undo, so undo cannot cut or double the text.
        undoManager.undo()
        #expect(textView.string == "oneef two")
        _ = window
    }
}
