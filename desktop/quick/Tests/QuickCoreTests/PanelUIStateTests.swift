import AppKit
import Testing

@testable import QuickCore

@MainActor
struct PanelUIStateTests {
    private func mention(_ text: String) -> RepositoryMention.Mention {
        RepositoryMention.find(in: text, caret: text.endIndex)!
    }

    @Test func movingWrapsAroundInBothDirections() {
        let ui = PanelUIState()
        ui.rowIDs = ["a", "b", "c"]
        ui.move(by: 1)
        ui.move(by: 1)
        #expect(ui.activeIndex == 2)
        ui.move(by: 1)
        #expect(ui.activeIndex == 0)
        ui.move(by: -1)
        #expect(ui.activeIndex == 2)
    }

    @Test func movingWithoutRowsDoesNothingAndSaysSo() {
        let ui = PanelUIState()
        ui.move(by: 1)
        #expect(ui.activeIndex == 0)
        #expect(!ui.hasRows)
    }

    @Test func pickingTheActiveRowCallsTheHandlerOnce() {
        let ui = PanelUIState()
        var picked: [String] = []
        ui.rowIDs = ["a", "b"]
        ui.pick = { picked.append($0) }
        ui.move(by: 1)
        #expect(ui.pickActive())
        #expect(picked == ["b"])
    }

    @Test func pickingWithoutRowsIsRefusedSoTheKeyKeepsItsMeaning() {
        let ui = PanelUIState()
        ui.pick = { _ in Issue.record("picked") }
        #expect(!ui.pickActive())
    }

    @Test func escapeClosesTheListAndDropsTheHandler() {
        let ui = PanelUIState()
        #expect(!ui.escape())
        ui.open(.repositories)
        ui.pick = { _ in }
        #expect(ui.escape())
        #expect(ui.openList == nil && ui.pick == nil)
    }

    @Test func aMentionThatEscapeClosedStaysClosedUntilTheTextChanges() {
        let ui = PanelUIState()
        let found = mention("Fix @ex")
        ui.updateMention(found)
        #expect(ui.openList == .mention(found))
        #expect(ui.escape())
        ui.updateMention(found)
        #expect(ui.openList == nil)
        ui.textEdited()
        ui.updateMention(found)
        #expect(ui.openList == .mention(found))
    }

    @Test func aMentionEndsWhenTheCaretLeavesIt() {
        let ui = PanelUIState()
        ui.updateMention(mention("Fix @ex"))
        ui.updateMention(nil)
        #expect(ui.openList == nil)
    }

    @Test func tabWalksTheAvailableControlsInReadingOrderAndBack() {
        let ui = PanelUIState()
        ui.availableFocus = [.text, .mode, .repository, .start]
        ui.focus = .text
        var seen: [PanelFocus] = []
        for _ in 0..<4 {
            ui.moveFocus(backwards: false)
            seen.append(ui.focus!)
        }
        #expect(seen == [.mode, .repository, .start, .text])
        ui.moveFocus(backwards: true)
        #expect(ui.focus == .start)
    }

    @Test func aListOpenedFromAControlSendsTheKeyboardToTheTextAndBackWhenItCloses() {
        let ui = PanelUIState()
        ui.focus = .model
        ui.open(.accountAndModel, from: .model)
        #expect(ui.focus == .text)
        ui.close()
        #expect(ui.focus == .model)
    }

    @Test func aListOpenedWithoutAControlGivesTheKeyboardToTheText() {
        let ui = PanelUIState()
        ui.open(.repositories)
        ui.focus = .repository
        ui.close()
        #expect(ui.focus == .text)
    }

    @Test func theControlIsForgottenOnceTheListClosed() {
        let ui = PanelUIState()
        ui.open(.repositories, from: .repository)
        ui.close()
        ui.open(.repositories)
        ui.close()
        #expect(ui.focus == .text)
    }

    @Test func togglingFromAControlOpensAndClosesTheList() {
        let ui = PanelUIState()
        ui.toggle(.accountAndModel, from: .model)
        #expect(ui.openList == .accountAndModel)
        ui.toggle(.accountAndModel, from: .model)
        #expect(ui.openList == nil && ui.focus == .model)
    }

    @Test func theWorkListKeepsItsFilterFocusedAndWorksLikeTheOthers() {
        let ui = PanelUIState()
        let window = NSWindow(
            contentRect: NSRect(x: 0, y: 0, width: 300, height: 100), styleMask: [.titled], backing: .buffered,
            defer: false)
        let textView = NSTextView(frame: NSRect(x: 0, y: 0, width: 300, height: 50))
        let filter = NSTextField(frame: NSRect(x: 0, y: 60, width: 300, height: 20))
        window.contentView?.addSubview(textView)
        window.contentView?.addSubview(filter)
        ui.textView = textView
        ui.open(.work, from: .branch)
        window.makeFirstResponder(filter)
        ui.claimKeyboardForText()
        #expect(window.firstResponder !== textView)
        var picked: [String] = []
        ui.rowIDs = ["a", "b"]
        ui.pick = { picked.append($0) }
        ui.move(by: 1)
        #expect(ui.pickActive() && picked == ["b"])
        #expect(ui.escape() && ui.openList == nil && ui.focus == .branch)
    }

    @Test func filesAndImagesOfAPasteboardGoToTheirHooks() {
        let ui = PanelUIState()
        var urls: [URL] = []
        var images: [Data] = []
        ui.onAddFiles = { urls += $0 }
        ui.onAddImage = { images.append($0) }
        let board = NSPasteboard(name: NSPasteboard.Name("quick-ui-\(UUID().uuidString)"))
        board.clearContents()
        board.setString("words", forType: .string)
        #expect(!ui.addContent(of: board))
        board.clearContents()
        board.writeObjects([URL(fileURLWithPath: "/tmp/a.txt") as NSURL])
        #expect(ui.addContent(of: board) && urls == [URL(fileURLWithPath: "/tmp/a.txt")] && images.isEmpty)
        board.clearContents()
        board.setData(Data([1, 2, 3]), forType: .png)
        #expect(ui.addContent(of: board) && images == [Data([1, 2, 3])])
    }

    @Test func theTextTakesTheKeyboardBackFromTheFilterWhenTheRepositoryListCloses() {
        let ui = PanelUIState()
        let window = NSWindow(
            contentRect: NSRect(x: 0, y: 0, width: 300, height: 100), styleMask: [.titled], backing: .buffered,
            defer: false)
        let textView = NSTextView(frame: NSRect(x: 0, y: 0, width: 300, height: 50))
        let filter = NSTextField(frame: NSRect(x: 0, y: 60, width: 300, height: 20))
        window.contentView?.addSubview(textView)
        window.contentView?.addSubview(filter)
        ui.textView = textView
        ui.open(.repositories)
        window.makeFirstResponder(filter)
        ui.claimKeyboardForText()
        #expect(window.firstResponder !== textView)
        ui.close()
        #expect(window.firstResponder === textView)
    }
}
